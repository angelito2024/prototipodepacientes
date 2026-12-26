<?php
declare(strict_types=1);

namespace Centro\Repos;

use Centro\Auth;
use Centro\Database;
use Centro\Repositorio;
use RuntimeException;

/**
 * Colección 'usuarios': quién entra al sistema y con qué rol.
 *
 * Hasta ahora había una sola cuenta y todo el equipo trabajaba con ella.
 * Dos consecuencias: los roles no servían de nada —no había a quién
 * asignárselos— y el registro de auditoría decía siempre lo mismo, así que
 * no permitía saber quién hizo qué.
 *
 * Reglas que se sostienen desde aquí:
 *
 *  · la contraseña nunca sale de la base, ni siquiera con hash;
 *  · nadie puede desactivarse ni quitarse el rol a sí mismo, porque el
 *    sistema se quedaría sin quién lo administre;
 *  · tiene que quedar siempre al menos un administrador activo;
 *  · las cuentas no se borran, se desactivan: borrarlas dejaría la
 *    auditoría apuntando a alguien que ya no existe.
 */
final class Usuarios extends Repositorio
{
    private const CLAVE_MINIMA = 8;

    public function clave(): string
    {
        return 'usuarios';
    }

    public function leer(): array
    {
        // En la base personal no hay `personas`: ahí las cuentas no cuelgan
        // de ninguna ficha, y la columna sale vacía en vez de reventar.
        $conFichas = Database::hayTabla('personas');
        $persona = $conFichas
            ? 'per.uid AS persona_uid, per.nombre_completo AS persona, per.telefono AS persona_tel, per.documento AS persona_doc,'
            : 'NULL AS persona_uid, NULL AS persona, NULL AS persona_tel, NULL AS persona_doc,';
        $joinPersona = $conFichas
            ? 'LEFT JOIN personas per     ON per.id = u.persona_id'
            : '';
        $filas = Database::todos(
            "SELECT u.id, u.usuario, u.nombre_completo, u.email, u.activo,
                    u.ultimo_acceso, u.intentos_fallidos, u.bloqueado_hasta,
                    u.debe_cambiar_clave, u.clave_cambiada_en,
                    {$persona}
                    GROUP_CONCAT(r.clave ORDER BY r.clave) AS roles,
                    (SELECT COUNT(*) FROM usuario_permisos up
                      WHERE up.usuario_id = u.id AND up.concedido = 1) AS n_agregados,
                    (SELECT COUNT(*) FROM usuario_permisos up
                      WHERE up.usuario_id = u.id AND up.concedido = 0) AS n_quitados
               FROM usuarios u
          LEFT JOIN usuario_roles ur ON ur.usuario_id = u.id
          LEFT JOIN roles r          ON r.id = ur.rol_id
          {$joinPersona}
           GROUP BY u.id
           ORDER BY u.activo DESC, u.usuario"
        );
        $yo = Auth::usuarioId();
        return array_map(static function (array $f) use ($yo): array {
            return [
                'id'        => (int) $f['id'],
                'usuario'   => $f['usuario'],
                'nombre'    => $f['nombre_completo'],
                'email'     => $f['email'],
                'activo'    => (int) $f['activo'] === 1,
                'roles'     => $f['roles'] === null ? [] : explode(',', (string) $f['roles']),
                'ultimoAcceso' => $f['ultimo_acceso'],
                'bloqueadoHasta' => $f['bloqueado_hasta'],
                'soyYo'     => (int) $f['id'] === $yo,
                // De quién es la cuenta, y si todavía tiene la clave que
                // le dieron. Lo segundo es lo que hace que "cámbiala" deje
                // de ser una recomendación que nadie comprueba.
                'personaId' => $f['persona_uid'],
                'persona'   => (string) ($f['persona'] ?? ''),
                'personaTelefono' => (string) ($f['persona_tel'] ?? ''),
                'personaDni'      => (string) ($f['persona_doc'] ?? ''),
                'debeCambiarClave' => (int) $f['debe_cambiar_clave'] === 1,
                'claveCambiadaEn'  => $f['clave_cambiada_en'],
                // Ajustes hechos a ella sobre lo que trae su perfil (db/41).
                'permisosAgregados' => (int) $f['n_agregados'],
                'permisosQuitados'  => (int) $f['n_quitados'],
                // La contraseña no viaja nunca, ni siquiera su hash.
            ];
        }, $filas);
    }

    /** Los roles disponibles, para armar el desplegable. */
    /** Los permisos que no se le pueden quitar al administrador.
     *  Sin ellos, el sistema se queda sin quien dé de alta a nadie. */
    public const DEL_ADMIN = ['usuarios.editar', 'config.editar'];

    public static function roles(): array
    {
        $permisos = [];
        foreach (Database::todos(
            'SELECT r.clave AS rol, p.clave AS permiso
               FROM rol_permisos rp
               JOIN roles r    ON r.id = rp.rol_id
               JOIN permisos p ON p.id = rp.permiso_id'
        ) as $x) {
            $permisos[$x['rol']][] = $x['permiso'];
        }
        $usuarios = [];
        foreach (Database::todos(
            'SELECT r.clave AS rol, COUNT(ur.usuario_id) AS n
               FROM roles r
          LEFT JOIN usuario_roles ur ON ur.rol_id = r.id
           GROUP BY r.clave'
        ) as $x) {
            $usuarios[$x['rol']] = (int) $x['n'];
        }

        return array_map(static function (array $r) use ($permisos, $usuarios): array {
            return [
                'clave'       => $r['clave'],
                'nombre'      => $r['nombre'],
                'descripcion' => $r['descripcion'],
                'permisos'    => $permisos[$r['clave']] ?? [],
                'usuarios'    => $usuarios[$r['clave']] ?? 0,
                // El administrador se puede renombrar, pero no quedarse sin
                // sus permisos ni desaparecer.
                'protegido'   => $r['clave'] === 'admin',
            ];
        }, Database::todos('SELECT clave, nombre, descripcion FROM roles ORDER BY id'));
    }

    /** El catálogo entero, agrupado por módulo, para pintar las casillas. */
    public static function permisos(): array
    {
        return Database::todos(
            'SELECT clave, modulo FROM permisos ORDER BY modulo, clave'
        );
    }

    /**
     * Crea o actualiza un perfil con sus permisos.
     *
     * @param string $clave     el identificador; si existe, se actualiza
     * @param list<string> $permisos  las claves de permiso que tendrá
     */
    public static function guardarPerfil(
        string $clave, string $nombre, string $descripcion, array $permisos
    ): void {
        $clave = strtolower(trim($clave));
        if ($clave === '' || !preg_match('/^[a-z][a-z0-9_]{1,39}$/', $clave)) {
            throw new \RuntimeException(
                'El identificador del perfil solo admite letras, números y guion bajo, '
              . 'y empieza con letra. Por ejemplo: caja, seguimiento, recepcion_tarde.'
            );
        }
        if (trim($nombre) === '') {
            throw new \RuntimeException('Ponle un nombre al perfil.');
        }

        // Al administrador no se le pueden quitar las llaves de la casa.
        if ($clave === 'admin') {
            $permisos = array_values(array_unique(
                array_merge($permisos, self::DEL_ADMIN)
            ));
        }

        Database::query(
            'INSERT INTO roles (clave, nombre, descripcion) VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE nombre = VALUES(nombre),
                                     descripcion = VALUES(descripcion)',
            [$clave, trim($nombre), trim($descripcion) ?: null]
        );
        $rolId = (int) Database::valor('SELECT id FROM roles WHERE clave = ?', [$clave]);

        // Se reemplaza el juego entero: así quitar un permiso es tan simple
        // como desmarcar la casilla y guardar.
        Database::query('DELETE FROM rol_permisos WHERE rol_id = ?', [$rolId]);
        foreach (array_unique($permisos) as $p) {
            $pid = Database::valor('SELECT id FROM permisos WHERE clave = ?', [$p]);
            if ($pid !== null) {
                Database::query(
                    'INSERT IGNORE INTO rol_permisos (rol_id, permiso_id) VALUES (?,?)',
                    [$rolId, (int) $pid]
                );
            }
        }
    }

    public static function borrarPerfil(string $clave): void
    {
        $clave = strtolower(trim($clave));
        if ($clave === 'admin') {
            throw new \RuntimeException(
                'El perfil de administrador no se puede borrar: es el único que '
              . 'puede dar de alta a los demás.'
            );
        }
        $rolId = Database::valor('SELECT id FROM roles WHERE clave = ?', [$clave]);
        if ($rolId === null) {
            throw new \RuntimeException('Ese perfil ya no existe.');
        }
        $cuantos = (int) Database::valor(
            'SELECT COUNT(*) FROM usuario_roles WHERE rol_id = ?', [(int) $rolId]
        );
        if ($cuantos > 0) {
            throw new \RuntimeException(
                "No se puede borrar: hay $cuantos persona(s) con este perfil. "
              . 'Cámbiales el perfil primero, o quedarían sin poder entrar a nada.'
            );
        }
        Database::query('DELETE FROM rol_permisos WHERE rol_id = ?', [(int) $rolId]);
        Database::query('DELETE FROM roles WHERE id = ?', [(int) $rolId]);
    }

    /** Desde el panel solo se cambia el estado y el rol, nunca la clave. */
    public function guardar(mixed $valor): void
    {
        if (!is_array($valor)) {
            return;
        }
        foreach ($valor as $u) {
            if (!is_array($u) || empty($u['id'])) {
                continue;
            }
            self::actualizar((int) $u['id'], $u);
        }
        $this->subirVersion();
    }

    // ------------------------------------------------------------------

    public static function crear(array $datos): int
    {
        $usuario = strtolower(trim((string) ($datos['usuario'] ?? '')));
        $nombre  = trim((string) ($datos['nombre'] ?? ''));
        $clave   = (string) ($datos['clave'] ?? '');
        $rol     = (string) ($datos['rol'] ?? '');

        if (!preg_match('/^[a-z0-9._-]{3,40}$/', $usuario)) {
            throw new RuntimeException(
                'El nombre de usuario debe tener entre 3 y 40 caracteres: letras, '
                . 'números, punto, guion o guion bajo. Sin espacios ni tildes.'
            );
        }
        if ($nombre === '') {
            throw new RuntimeException('Escribe el nombre completo de la persona.');
        }
        if (mb_strlen($clave) < self::CLAVE_MINIMA) {
            throw new RuntimeException(
                'La contraseña debe tener al menos ' . self::CLAVE_MINIMA . ' caracteres.'
            );
        }
        if (Database::valor('SELECT 1 FROM usuarios WHERE usuario = ?', [$usuario]) !== null) {
            throw new RuntimeException("Ya existe un usuario «{$usuario}».");
        }
        $rolId = Database::valor('SELECT id FROM roles WHERE clave = ?', [$rol]);
        if ($rolId === null) {
            throw new RuntimeException('Elige un rol para esta persona.');
        }

        // A qué persona del centro pertenece la cuenta. Sin esto las
        // cuentas flotan sueltas y no se puede saber si la de «rosa.diaz»
        // es la de la profesional Rosa o la de otra Rosa.
        $personaId = null;
        if (!empty($datos['personaId'])) {
            $personaId = Database::valor(
                'SELECT id FROM personas WHERE uid = ? AND eliminado_en IS NULL',
                [(string) $datos['personaId']]
            );
            if ($personaId === null) {
                throw new RuntimeException('Esa persona ya no está en el sistema.');
            }
            $otra = Database::valor(
                'SELECT usuario FROM usuarios WHERE persona_id = ?', [(int) $personaId]
            );
            if ($otra !== null) {
                throw new RuntimeException(
                    "Esa persona ya tiene una cuenta: «{$otra}». Si no la usa, "
                  . 'restablécele la clave en vez de crearle otra.'
                );
            }
        }

        // Cuando la clave la eligió otro —el DNI, por ejemplo— hay que
        // cambiarla al entrar. Ver db/23.
        $debeCambiar = array_key_exists('debeCambiar', $datos)
            ? ($datos['debeCambiar'] ? 1 : 0)
            : 0;

        Database::query(
            'INSERT INTO usuarios (usuario, password_hash, nombre_completo, email,
                                   persona_id, debe_cambiar_clave, clave_cambiada_en, activo)
             VALUES (?,?,?,?,?,?,?,1)',
            [$usuario, password_hash($clave, PASSWORD_DEFAULT), $nombre,
             self::nz($datos['email'] ?? null),
             $personaId === null ? null : (int) $personaId,
             $debeCambiar,
             $debeCambiar === 1 ? null : date('Y-m-d H:i:s')]
        );
        $id = (int) Database::valor('SELECT id FROM usuarios WHERE usuario = ?', [$usuario]);
        Database::query('INSERT INTO usuario_roles (usuario_id, rol_id) VALUES (?,?)', [$id, (int) $rolId]);

        Auth::auditar('CREAR_USUARIO', Auth::usuarioId(),
            ['usuario' => $usuario, 'rol' => $rol], 'usuarios');
        return $id;
    }

    /**
     * El acceso de alguien que ya está en el sistema: un profesional, un
     * practicante, quien sea que tenga ficha.
     *
     * La clave inicial es su DNI. Eso solo es aceptable porque nace
     * marcada para cambiar: mientras no la cambie, la sesión no sirve
     * para nada más (ver db/23 y Auth::debeCambiarClave).
     *
     * @return array{id:int, usuario:string, clave:string, nombre:string}
     */
    public static function crearAcceso(string $personaUid, string $rol): array
    {
        $p = Database::uno(
            'SELECT id, nombre_completo, documento, email
               FROM personas WHERE uid = ? AND eliminado_en IS NULL',
            [$personaUid]
        );
        if ($p === null) {
            throw new RuntimeException('Esa persona ya no está en el sistema.');
        }
        $dni = preg_replace('/\D/', '', (string) ($p['documento'] ?? '')) ?? '';
        if (strlen($dni) < self::CLAVE_MINIMA) {
            throw new RuntimeException(
                'Para darle acceso hace falta su DNI, que es la clave con la que '
              . 'va a entrar la primera vez. Anótalo primero en su ficha.'
            );
        }

        // El usuario ES su DNI. Luis lo entrega hablando —"entras con tu
        // DNI y tu DNI"— y eso se recuerda; un "rosa.diaz" hay que
        // dictarlo letra por letra y alguien lo anota mal. Si el DNI ya
        // estuviera tomado (no debería: es único por persona), se cae al
        // nombre para no dejar a nadie sin cuenta.
        $usuario = Database::valor('SELECT 1 FROM usuarios WHERE usuario = ?', [$dni]) === null
            ? $dni
            : self::usuarioLibre((string) $p['nombre_completo']);

        $id = self::crear([
            'usuario'     => $usuario,
            'nombre'      => (string) $p['nombre_completo'],
            'email'       => $p['email'],
            'rol'         => $rol,
            'clave'       => $dni,
            'personaId'   => $personaUid,
            'debeCambiar' => true,
        ]);

        return [
            'id'      => $id,
            'usuario' => (string) Database::valor('SELECT usuario FROM usuarios WHERE id = ?', [$id]),
            'clave'   => $dni,
            'nombre'  => (string) $p['nombre_completo'],
        ];
    }

    /**
     * Acceso para alguien del centro que no es profesional ni practicante:
     * recepción, caja, administración. Se busca su ficha por DNI —puede
     * existir ya, por ejemplo como apoderado— y si no hay, se crea una
     * ficha mínima con lo que se sabe. La cuenta sigue la regla de todas:
     * usuario y clave son su DNI, y al entrar la tiene que cambiar.
     */
    public static function accesoPersonaNueva(array $d): array
    {
        $dni = preg_replace('/\D/', '', (string) ($d['dni'] ?? '')) ?? '';
        $nombre = trim(preg_replace('/\s+/', ' ', (string) ($d['nombre'] ?? '')) ?? '');
        $tel = trim((string) ($d['telefono'] ?? ''));
        $mail = trim((string) ($d['email'] ?? ''));
        $rol = (string) ($d['rol'] ?? '');
        if (strlen($dni) !== 8) {
            throw new RuntimeException('El DNI tiene que tener 8 dígitos: es su usuario y su primera clave.');
        }
        if ($nombre === '') {
            throw new RuntimeException('Escribe su nombre completo (o búscalo con su DNI).');
        }
        if ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Ese correo no parece válido.');
        }
        $uid = Database::valor(
            'SELECT uid FROM personas WHERE documento = ? AND eliminado_en IS NULL ORDER BY id LIMIT 1',
            [$dni]
        );
        if ($uid === null) {
            $uid = \Centro\Repositorio::nuevoUid();
            Database::query(
                "INSERT INTO personas (uid, tipo_documento, documento, nombres, telefono, email)
                 VALUES (?, 'DNI', ?, ?, ?, ?)",
                [$uid, $dni, $nombre, $tel !== '' ? $tel : null, $mail !== '' ? $mail : null]
            );
        } else {
            // Ya estaba: solo se completa lo que le faltaba, nunca se pisa.
            Database::query(
                'UPDATE personas SET telefono = COALESCE(NULLIF(telefono, \'\'), ?),
                                     email    = COALESCE(NULLIF(email, \'\'), ?)
                  WHERE uid = ?',
                [$tel !== '' ? $tel : null, $mail !== '' ? $mail : null, $uid]
            );
        }
        $r = self::crearAcceso((string) $uid, $rol);
        $r['personaId'] = (string) $uid;
        return $r;
    }
    /**
     * «Olvidé mi contraseña». No hay correo ni SMS con que comprobar que
     * quien pide es la dueña de la cuenta, y dejar que alguien reinicie
     * una clave sabiendo solo un DNI —que está en el carné y en la ficha—
     * sería regalar la cuenta. Así que el pedido no reinicia nada: queda
     * anotado y le llega a administración, que la conoce y se la reinicia.
     * La respuesta es siempre la misma, exista o no el usuario, para que
     * esta puerta no sirva para averiguar quién tiene cuenta.
     */
    public static function pedirReinicio(string $usuario): array
    {
        $usuario = strtolower(trim($usuario));
        $ip = \Centro\Http::ipBinaria();
        $recientes = (int) Database::valor(
            "SELECT COUNT(*) FROM auditoria
              WHERE accion = 'PEDIDO_CLAVE' AND ip <=> ? AND creado_en > NOW() - INTERVAL 15 MINUTE",
            [$ip]
        );
        if ($recientes < 5 && $usuario !== '' && strlen($usuario) <= 60) {
            $id = Database::valor(
                'SELECT id FROM usuarios WHERE usuario = ? AND activo = 1', [$usuario]
            );
            Database::query(
                "INSERT INTO auditoria (tabla, registro_id, accion, usuario_id, datos_despues, ip, user_agent)
                 VALUES ('usuarios', ?, 'PEDIDO_CLAVE', NULL, ?, ?, ?)",
                [$id, json_encode(['usuario' => $usuario], JSON_UNESCAPED_UNICODE),
                 $ip, \Centro\Http::userAgent()]
            );
        }
        $tel = Database::hayTabla('centro_config')
            ? (string) (Database::valor('SELECT telefono FROM centro_config ORDER BY id LIMIT 1') ?? '')
            : '';
        return ['telefonoCentro' => $tel];
    }

    /** Los pedidos de los últimos 7 días que nadie resolvió todavía. */
    public static function pedidosDeReinicio(): array
    {
        if (!Database::hayTabla('personas')) {
            return [];
        }
        $filas = Database::todos(
            "SELECT a.registro_id AS id, MAX(a.creado_en) AS cuando, MIN(a.creado_en) AS primero, COUNT(*) AS veces,
                    u.usuario, u.nombre_completo, per.uid AS persona_uid, per.telefono
               FROM auditoria a
               JOIN usuarios u ON u.id = a.registro_id AND u.activo = 1
          LEFT JOIN personas per ON per.id = u.persona_id
              WHERE a.accion = 'PEDIDO_CLAVE' AND a.registro_id IS NOT NULL
                AND a.creado_en > NOW() - INTERVAL 7 DAY
           GROUP BY a.registro_id, u.usuario, u.nombre_completo, per.uid, per.telefono
           ORDER BY cuando DESC"
        );
        $out = [];
        foreach ($filas as $f) {
            // Resuelto: se le reinició la clave, o entró bien, después del primer pedido.
            $resuelto = Database::valor(
                "SELECT 1 FROM auditoria
                  WHERE creado_en >= ?
                    AND ((accion = 'RESTABLECER_CLAVE' AND JSON_UNQUOTE(JSON_EXTRACT(datos_despues, '$.usuario')) = ?)
                      OR (accion = 'LOGIN' AND usuario_id = ?
                          AND JSON_UNQUOTE(JSON_EXTRACT(datos_despues, '$.resultado')) <> 'fallido'))
                  LIMIT 1",
                [$f['primero'], $f['usuario'], (int) $f['id']]
            );
            if ($resuelto !== null) {
                continue;
            }
            $out[] = [
                'id'        => (int) $f['id'],
                'usuario'   => $f['usuario'],
                'nombre'    => $f['nombre_completo'],
                'personaId' => $f['persona_uid'],
                'telefono'  => (string) ($f['telefono'] ?? ''),
                'cuando'    => $f['cuando'],
                'veces'     => (int) $f['veces'],
            ];
        }
        return $out;
    }
    /**
     * Un nombre de usuario a partir del nombre de la persona:
     * «Rosa Díaz Quispe» -> «rosa.diaz». Si ya está tomado, prueba
     * «rosa.diaz2», «rosa.diaz3»…
     */
    public static function usuarioLibre(string $nombreCompleto): string
    {
        $limpio = strtolower(strtr(
            trim($nombreCompleto),
            ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n',
             'Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','Ü'=>'u','Ñ'=>'n']
        ));
        $partes = array_values(array_filter(preg_split('/\s+/', $limpio) ?: []));
        $base   = implode('.', array_slice($partes, 0, 2));
        $base   = preg_replace('/[^a-z0-9._-]/', '', $base) ?? '';
        $base   = trim($base, '.-_');
        if (strlen($base) < 3) {
            $base = 'usuario';
        }
        $base = substr($base, 0, 36);

        $candidato = $base;
        $n = 1;
        while (Database::valor('SELECT 1 FROM usuarios WHERE usuario = ?', [$candidato]) !== null) {
            $n++;
            $candidato = $base . $n;
        }
        return $candidato;
    }

    public static function actualizar(int $id, array $datos): void
    {
        $yo = Auth::usuarioId();
        $fila = Database::uno('SELECT usuario, activo FROM usuarios WHERE id = ?', [$id]);
        if ($fila === null) {
            throw new RuntimeException('Ese usuario ya no existe.');
        }

        if (array_key_exists('activo', $datos)) {
            $activo = $datos['activo'] ? 1 : 0;
            if ($activo === 0) {
                if ($id === $yo) {
                    throw new RuntimeException(
                        'No puedes desactivar tu propia cuenta: te quedarías fuera del sistema.'
                    );
                }
                self::exigirOtroAdministrador($id);
            }
            Database::query('UPDATE usuarios SET activo = ? WHERE id = ?', [$activo, $id]);
            // Desactivar sin desbloquear deja a alguien fuera dos veces.
            if ($activo === 1) {
                Database::query(
                    'UPDATE usuarios SET intentos_fallidos = 0, bloqueado_hasta = NULL WHERE id = ?',
                    [$id]
                );
            }
        }

        if (!empty($datos['nombre'])) {
            Database::query('UPDATE usuarios SET nombre_completo = ? WHERE id = ?',
                [trim((string) $datos['nombre']), $id]);
        }
        if (array_key_exists('email', $datos)) {
            Database::query('UPDATE usuarios SET email = ? WHERE id = ?',
                [self::nz($datos['email']), $id]);
        }

        // El panel manda la ficha entera del usuario, y ahí el rol viaja
        // como lista ('roles'), igual que lo devuelve leer(). Al escribirlo
        // se aceptaba solo 'rol' en singular, así que cambiar el rol desde
        // la pantalla no cambiaba nada: el aviso decía que sí y la persona
        // seguía con los permisos de antes. Se aceptan las dos formas.
        // Los perfiles se SUMAN (cuando la de caja sale de vacaciones, a
        // admisión se le agrega caja y ve las dos cosas): el panel manda la
        // lista entera en 'roles'. Antes se guardaba solo el primero, así que
        // marcar dos perfiles dejaba uno sin avisar. 'rol' en singular se
        // sigue aceptando para pantallas viejas.
        $pedidos = [];
        if (!empty($datos['roles']) && is_array($datos['roles'])) {
            $pedidos = array_values(array_unique(array_filter(array_map('strval', $datos['roles']))));
        } elseif (($datos['rol'] ?? '') !== '') {
            $pedidos = [(string) $datos['rol']];
        }

        if ($pedidos) {
            $ids = [];
            foreach ($pedidos as $clave) {
                $rolId = Database::valor('SELECT id FROM roles WHERE clave = ?', [$clave]);
                if ($rolId === null) {
                    throw new RuntimeException('Ese perfil no existe: ' . $clave . '.');
                }
                $ids[$clave] = (int) $rolId;
            }
            $actuales = array_column(Database::todos(
                'SELECT r.clave FROM usuario_roles ur JOIN roles r ON r.id = ur.rol_id WHERE ur.usuario_id = ?', [$id]
            ), 'clave');
            sort($actuales); $comparar = array_keys($ids); sort($comparar);
            if ($actuales !== $comparar) {
                if ($id === $yo && !isset($ids['admin'])) {
                    throw new RuntimeException(
                        'No puedes quitarte a ti mismo el perfil de administrador. '
                        . 'Pídeselo a otro administrador.'
                    );
                }
                if (!isset($ids['admin'])) {
                    self::exigirOtroAdministrador($id);
                }
                Database::query('DELETE FROM usuario_roles WHERE usuario_id = ?', [$id]);
                foreach ($ids as $rolId) {
                    Database::query('INSERT INTO usuario_roles (usuario_id, rol_id) VALUES (?,?)', [$id, $rolId]);
                }
            }
        }
        Auth::auditar('EDITAR_USUARIO', $yo,
            ['usuario' => $fila['usuario'], 'cambios' => array_keys($datos)], 'usuarios');
    }


    /**
     * Cuántas veces entró cada cuenta, cuándo fue la última, y qué hizo.
     *
     * Sale de `auditoria` (LOGIN, HISTORIA_ABIERTA, GUARDADO) y de la
     * historia clínica (notas escritas y firmadas por esa persona). Los
     * PERMISO_DENEGADO no se cuentan: los produce el propio panel al pedir
     * secciones que ese perfil no ve, y mostrarlos como «intentos» haría
     * parecer sospechoso a alguien que no hizo nada.
     *
     * @return array<int, array<string, mixed>>  por id de usuario
     */
    public static function actividad(): array
    {
        $r = [];
        $de = static function (int $id) use (&$r): array {
            return $r[$id] ?? ['entradas' => 0, 'entradasMes' => 0, 'ultimaEntrada' => null,
                'ultimoMovimiento' => null, 'historiasAbiertas' => 0, 'pacientesVistos' => 0,
                'guardados' => [], 'notas' => 0, 'notasFirmadas' => 0, 'fallidosMes' => 0];
        };
        foreach (Database::todos(
            "SELECT usuario_id, COUNT(*) n, SUM(creado_en >= NOW() - INTERVAL 30 DAY) mes, MAX(creado_en) ultima
               FROM auditoria
              WHERE accion = 'LOGIN' AND usuario_id IS NOT NULL
                AND JSON_UNQUOTE(JSON_EXTRACT(datos_despues, '$.resultado')) = 'ok'
              GROUP BY usuario_id") as $f) {
            $x = $de((int) $f['usuario_id']);
            $x['entradas'] = (int) $f['n']; $x['entradasMes'] = (int) $f['mes']; $x['ultimaEntrada'] = $f['ultima'];
            $r[(int) $f['usuario_id']] = $x;
        }
        foreach (Database::todos(
            "SELECT usuario_id, MAX(creado_en) ultimo FROM auditoria
              WHERE usuario_id IS NOT NULL AND accion <> 'PERMISO_DENEGADO' GROUP BY usuario_id") as $f) {
            $x = $de((int) $f['usuario_id']); $x['ultimoMovimiento'] = $f['ultimo']; $r[(int) $f['usuario_id']] = $x;
        }
        foreach (Database::todos(
            "SELECT usuario_id, COUNT(*) n,
                    COUNT(DISTINCT JSON_UNQUOTE(JSON_EXTRACT(datos_despues, '$.paciente'))) p
               FROM auditoria WHERE accion = 'HISTORIA_ABIERTA' AND usuario_id IS NOT NULL
              GROUP BY usuario_id") as $f) {
            $x = $de((int) $f['usuario_id']);
            $x['historiasAbiertas'] = (int) $f['n']; $x['pacientesVistos'] = (int) $f['p'];
            $r[(int) $f['usuario_id']] = $x;
        }
        foreach (Database::todos(
            "SELECT usuario_id, JSON_UNQUOTE(JSON_EXTRACT(datos_despues, '$.coleccion')) c, COUNT(*) n
               FROM auditoria WHERE accion = 'GUARDADO' AND usuario_id IS NOT NULL
              GROUP BY usuario_id, c") as $f) {
            $x = $de((int) $f['usuario_id']); $x['guardados'][(string) $f['c']] = (int) $f['n'];
            $r[(int) $f['usuario_id']] = $x;
        }
        foreach (Database::todos(
            "SELECT u.id, COUNT(e.id) n, SUM(e.firmado_en IS NOT NULL) f
               FROM usuarios u JOIN hc_evoluciones e ON e.profesional_id = u.persona_id
              GROUP BY u.id") as $f) {
            $x = $de((int) $f['id']); $x['notas'] = (int) $f['n']; $x['notasFirmadas'] = (int) $f['f'];
            $r[(int) $f['id']] = $x;
        }
        foreach (Database::todos(
            "SELECT u.id, COUNT(*) n FROM auditoria a
               JOIN usuarios u ON u.usuario = JSON_UNQUOTE(JSON_EXTRACT(a.datos_despues, '$.usuario'))
              WHERE a.accion = 'LOGIN' AND a.usuario_id IS NULL AND a.creado_en >= NOW() - INTERVAL 30 DAY
              GROUP BY u.id") as $f) {
            $x = $de((int) $f['id']); $x['fallidosMes'] = (int) $f['n']; $r[(int) $f['id']] = $x;
        }
        return $r;
    }

    /** Lo último que hizo una cuenta, de lo más nuevo a lo más viejo. */
    public static function movimientos(int $id, int $cuantos = 30): array
    {
        return array_map(static fn(array $f): array => [
            'accion' => $f['accion'],
            'cuando' => $f['creado_en'],
            'datos'  => $f['datos_despues'] ? json_decode((string) $f['datos_despues'], true) : null,
        ], Database::todos(
            "SELECT accion, creado_en, datos_despues FROM auditoria
              WHERE usuario_id = ? AND accion <> 'PERMISO_DENEGADO'
              ORDER BY creado_en DESC, id DESC LIMIT " . max(1, min(100, $cuantos)), [$id]));
    }

    /** Le pone una contraseña nueva a alguien que olvidó la suya. */
    public static function restablecerClave(int $id, string $claveNueva): string
    {
        if (mb_strlen($claveNueva) < self::CLAVE_MINIMA) {
            throw new RuntimeException(
                'La contraseña debe tener al menos ' . self::CLAVE_MINIMA . ' caracteres.'
            );
        }
        $usuario = Database::valor('SELECT usuario FROM usuarios WHERE id = ?', [$id]);
        if ($usuario === null) {
            throw new RuntimeException('Ese usuario ya no existe.');
        }
        // La eligió otro, así que vuelve a quedar prestada: al entrar
        // tiene que poner la suya. Así la clave que Luis conoce solo sirve
        // para una entrada, la de recuperar la cuenta.
        Database::query(
            'UPDATE usuarios
                SET password_hash = ?, intentos_fallidos = 0, bloqueado_hasta = NULL,
                    debe_cambiar_clave = 1, clave_cambiada_en = NULL
              WHERE id = ?',
            [password_hash($claveNueva, PASSWORD_DEFAULT), $id]
        );
        Auth::auditar('RESTABLECER_CLAVE', Auth::usuarioId(),
            ['usuario' => $usuario], 'usuarios');
        return (string) $usuario;
    }

    /**
     * Lo que puede hacer una persona, separado por de dónde viene: lo que
     * trae su perfil, lo que se le agregó a ella y lo que se le quitó.
     * La pantalla necesita las tres cosas para decir «por su perfil» o
     * «agregado a mano», y para poder volver al perfil con un clic.
     *
     * @return array{deSusPerfiles:list<string>, agregados:list<string>, quitados:list<string>}
     */
    public static function permisosDe(int $id): array
    {
        if (Database::valor('SELECT 1 FROM usuarios WHERE id = ?', [$id]) === null) {
            throw new RuntimeException('Ese usuario ya no existe.');
        }
        $deRol = array_column(Database::todos(
            'SELECT DISTINCT p.clave
               FROM usuario_roles ur
               JOIN rol_permisos rp ON rp.rol_id = ur.rol_id
               JOIN permisos p ON p.id = rp.permiso_id
              WHERE ur.usuario_id = ?
              ORDER BY p.clave',
            [$id]
        ), 'clave');
        $agregados = $quitados = [];
        foreach (Database::todos(
            'SELECT p.clave, up.concedido
               FROM usuario_permisos up JOIN permisos p ON p.id = up.permiso_id
              WHERE up.usuario_id = ?',
            [$id]
        ) as $a) {
            if ((int) $a['concedido'] === 1) {
                $agregados[] = (string) $a['clave'];
            } else {
                $quitados[] = (string) $a['clave'];
            }
        }
        return ['deSusPerfiles' => $deRol, 'agregados' => $agregados, 'quitados' => $quitados];
    }

    /**
     * Guarda los permisos que esa persona debe tener al final, tal como
     * quedaron marcados en la pantalla. De ahí se deduce qué es ajuste:
     * lo que su perfil ya da no se anota como «agregado», y lo que su
     * perfil no da no se anota como «quitado». Así, si mañana cambia el
     * perfil, los ajustes de cada una siguen teniendo sentido.
     *
     * @param list<string> $quiere  las claves de permiso que debe tener
     */
    public static function guardarPermisosDe(int $id, array $quiere): array
    {
        if ($id === Auth::usuarioId()) {
            throw new RuntimeException(
                'Son tus propios permisos: no te los puedes cambiar tú. '
              . 'Si hace falta, que lo haga otro administrador.'
            );
        }
        $deRol    = self::permisosDe($id)['deSusPerfiles'];
        $catalogo = array_column(Database::todos('SELECT id, clave FROM permisos'), 'id', 'clave');
        $quiere   = array_values(array_unique(array_filter(
            array_map('strval', $quiere), static fn($c) => isset($catalogo[$c])
        )));

        // Al administrador no se le quitan las llaves del sistema: sería
        // cerrar la puerta con la llave adentro. Si no debe administrar,
        // lo que corresponde es cambiarle el perfil.
        $esAdmin = Database::valor(
            "SELECT 1 FROM usuario_roles ur JOIN roles r ON r.id = ur.rol_id
              WHERE ur.usuario_id = ? AND r.clave = 'admin'", [$id]
        ) !== null;
        if ($esAdmin) {
            foreach (self::DEL_ADMIN as $c) {
                if (!in_array($c, $quiere, true)) {
                    throw new RuntimeException(
                        "Es administrador: no se le puede quitar «{$c}». "
                      . 'Si no debe administrar, cámbiale el perfil.'
                    );
                }
            }
        }

        $agregar = array_values(array_diff($quiere, $deRol));
        $quitar  = array_values(array_diff($deRol, $quiere));

        Database::transaccion(static function () use ($id, $agregar, $quitar, $catalogo): void {
            Database::query('DELETE FROM usuario_permisos WHERE usuario_id = ?', [$id]);
            foreach ([[1, $agregar], [0, $quitar]] as [$valor, $lista]) {
                foreach ($lista as $c) {
                    Database::query(
                        'INSERT INTO usuario_permisos (usuario_id, permiso_id, concedido, puesto_por)
                         VALUES (?, ?, ?, ?)',
                        [$id, (int) $catalogo[$c], $valor, Auth::usuarioId()]
                    );
                }
            }
        });

        Auth::auditar('PERMISOS_DE_USUARIO', Auth::usuarioId(),
            ['usuario_id' => $id, 'agregados' => $agregar, 'quitados' => $quitar], 'usuarios');
        (new self())->subirVersion();
        return self::permisosDe($id);
    }

    /**
     * Impide dejar al sistema sin administrador activo. Sin esta
     * comprobación, bastaría un clic para que nadie pudiera volver a
     * crear usuarios ni cambiar la configuración.
     */
    private static function exigirOtroAdministrador(int $excepto): void
    {
        $otros = (int) Database::valor(
            "SELECT COUNT(*) FROM usuarios u
               JOIN usuario_roles ur ON ur.usuario_id = u.id
               JOIN roles r ON r.id = ur.rol_id
              WHERE r.clave = 'admin' AND u.activo = 1 AND u.id <> ?",
            [$excepto]
        );
        if ($otros === 0) {
            throw new RuntimeException(
                'Es el único administrador activo. Si lo quitas, nadie podría '
                . 'volver a administrar el sistema. Nombra antes a otro.'
            );
        }
    }
}
