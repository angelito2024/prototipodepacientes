<?php
declare(strict_types=1);

namespace Centro;

/**
 * Autenticación por sesión contra la tabla `usuarios`.
 *
 * Reemplaza el authConfig del prototipo, que guardaba UN usuario y UNA
 * contraseña en texto plano dentro del propio almacenamiento y los
 * comparaba en JavaScript — es decir, cualquiera que abriera la consola
 * del navegador podía leerlos.
 */
final class Auth
{
    private const DURACION = 8 * 3600;          // 8 horas
    private const MAX_INTENTOS = 5;
    private const BLOQUEO_MINUTOS = 15;

    public static function iniciarSesionPhp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        // Por consola (migrar.php) no hay sesión: no hay usuario que
        // autenticar y session_start() solo produciría avisos.
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }
        // `secure` se decide solo, mirando por donde llego el pedido.
        //
        // Estaba comentado con una nota que decia "activar cuando el sitio
        // use HTTPS", y eso solo funciona si alguien se acuerda el dia que
        // el panel sale a internet. Si no se acuerda, la cookie de sesion
        // viaja en claro y cualquiera en la misma red se la queda: con esa
        // cookie se entra al panel sin saber la contrasena, y de ahi a las
        // historias clinicas.
        //
        // Puesto a mano habria que recordar lo contrario tambien: con
        // `secure` fijo en true, en Laragon (que es HTTP) el navegador
        // descarta la cookie y no se puede ni entrar.
        //
        // Se mira tambien X-Forwarded-Proto porque en un hosting el
        // candado suele terminar en el balanceador y a PHP el pedido le
        // llega por HTTP: ahi $_SERVER['HTTPS'] viene vacio y la cookie
        // quedaria sin proteger justo donde hace falta.
        $porHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => $porHttps,
        ]);
        // Un pedido de lectura no cambia la sesión, así que se lee y se
        // suelta en el acto. PHP guarda la sesión en un archivo con candado:
        // mientras un pedido la tiene abierta, los demás del mismo usuario
        // esperan en fila. Al entrar el panel pide ~30 secciones juntas, y en
        // el hosting eso las ponía una detrás de otra: 15 a 20 segundos.
        $soloLeer = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
            && !in_array((string) ($_GET['accion'] ?? ''), ['login', 'logout'], true);
        if ($soloLeer) {
            if (self::$sesionLeida) {
                return;
            }
            session_start(['read_and_close' => true]);
            self::$sesionLeida = true;
            return;
        }
        session_start();
    }

    private static bool $sesionLeida = false;

    /** @return array{ok:bool, error?:string, usuario?:array} */
    public static function login(string $usuario, string $clave): array
    {
        self::iniciarSesionPhp();

        $fila = Database::uno(
            'SELECT id, usuario, password_hash, nombre_completo, activo,
                    intentos_fallidos, bloqueado_hasta
               FROM usuarios WHERE usuario = ? LIMIT 1',
            [$usuario]
        );

        // Se compara igual contra un hash falso aunque el usuario no exista,
        // para que el tiempo de respuesta no delate qué usuarios son válidos.
        $hash = $fila['password_hash'] ?? '$2y$12$invalidoinvalidoinvalidoinvalidoinvalidoinvalidoinvalidoinv';
        $coincide = password_verify($clave, $hash);

        if ($fila === null) {
            return ['ok' => false, 'error' => 'Usuario o contraseña incorrectos.'];
        }
        if ((int) $fila['activo'] !== 1) {
            return ['ok' => false, 'error' => 'Este usuario está inhabilitado.'];
        }
        if ($fila['bloqueado_hasta'] !== null && strtotime((string) $fila['bloqueado_hasta']) > time()) {
            return [
                'ok' => false,
                'error' => 'Demasiados intentos fallidos. Vuelve a intentarlo en unos minutos.',
            ];
        }

        if (!$coincide) {
            $intentos = (int) $fila['intentos_fallidos'] + 1;
            $bloqueo  = $intentos >= self::MAX_INTENTOS
                ? date('Y-m-d H:i:s', time() + self::BLOQUEO_MINUTOS * 60)
                : null;
            Database::query(
                'UPDATE usuarios SET intentos_fallidos = ?, bloqueado_hasta = ? WHERE id = ?',
                [$intentos, $bloqueo, $fila['id']]
            );
            self::auditar('LOGIN', null, ['usuario' => $usuario, 'resultado' => 'fallido']);
            return ['ok' => false, 'error' => 'Usuario o contraseña incorrectos.'];
        }

        // Rehash si el algoritmo por defecto cambió (o subió el coste).
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            Database::query(
                'UPDATE usuarios SET password_hash = ? WHERE id = ?',
                [password_hash($clave, PASSWORD_DEFAULT), $fila['id']]
            );
        }

        Database::query(
            'UPDATE usuarios
                SET intentos_fallidos = 0, bloqueado_hasta = NULL, ultimo_acceso = NOW()
              WHERE id = ?',
            [$fila['id']]
        );

        session_regenerate_id(true);          // evita fijación de sesión
        $_SESSION['usuario_id'] = (int) $fila['id'];
        $_SESSION['expira']     = time() + self::DURACION;

        Database::query(
            'INSERT INTO sesiones (id, usuario_id, ip, user_agent, expira_en)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE expira_en = VALUES(expira_en)',
            [
                hash('sha256', session_id()),
                $fila['id'],
                Http::ipBinaria(),
                Http::userAgent(),
                date('Y-m-d H:i:s', $_SESSION['expira']),
            ]
        );

        self::auditar('LOGIN', (int) $fila['id'], ['usuario' => $usuario, 'resultado' => 'ok']);

        return ['ok' => true, 'usuario' => self::perfil((int) $fila['id'])];
    }

    /**
     * Cambia el usuario y/o la clave de quien tiene la sesión abierta.
     *
     * Pide la clave actual aunque ya esté dentro: si alguien deja la pantalla
     * abierta y se levanta, no puede llegar otro y cambiarle la contraseña.
     * El usuario nuevo no puede chocar con otro que ya exista.
     */
    public static function cambiarCredenciales(
        string $claveActual, string $usuarioNuevo, string $claveNueva
    ): array {
        $id = self::usuarioId();
        if ($id === null) {
            return ['ok' => false, 'error' => 'Sesión no iniciada o expirada.'];
        }
        $fila = Database::uno('SELECT usuario, password_hash FROM usuarios WHERE id = ?', [$id]);
        if ($fila === null) {
            return ['ok' => false, 'error' => 'No se encontró el usuario.'];
        }
        if (!password_verify($claveActual, (string) $fila['password_hash'])) {
            self::auditar('CAMBIO_CLAVE', $id, ['resultado' => 'clave actual incorrecta']);
            return ['ok' => false, 'error' => 'La clave actual no es correcta.'];
        }

        $usuarioNuevo = trim($usuarioNuevo);
        if ($usuarioNuevo === '') {
            $usuarioNuevo = (string) $fila['usuario'];
        }
        if (!preg_match('/^[A-Za-z0-9._@-]{3,60}$/', $usuarioNuevo)) {
            return ['ok' => false, 'error' => 'El usuario debe tener entre 3 y 60 caracteres, sin espacios.'];
        }
        $ocupado = Database::valor(
            'SELECT COUNT(*) FROM usuarios WHERE usuario = ? AND id <> ?',
            [$usuarioNuevo, $id]
        );
        if ((int) $ocupado > 0) {
            return ['ok' => false, 'error' => 'Ese usuario ya está tomado.'];
        }

        if ($claveNueva === '') {
            // Solo cambia el nombre de usuario.
            Database::query('UPDATE usuarios SET usuario = ? WHERE id = ?', [$usuarioNuevo, $id]);
            self::auditar('CAMBIO_CLAVE', $id, ['resultado' => 'ok', 'cambio' => 'usuario']);
            return ['ok' => true, 'usuario' => $usuarioNuevo];
        }
        if (mb_strlen($claveNueva) < 8) {
            return ['ok' => false, 'error' => 'La clave nueva debe tener al menos 8 caracteres.'];
        }

        // La clave que le dieron no vale como clave nueva: si se pudiera
        // "cambiar" el DNI por el mismo DNI, la obligación de cambiarla no
        // serviría de nada.
        if (password_verify($claveNueva, (string) $fila['password_hash'])) {
            return ['ok' => false, 'error' => 'La clave nueva tiene que ser distinta de la actual.'];
        }

        Database::query(
            'UPDATE usuarios SET usuario = ?, password_hash = ?, intentos_fallidos = 0,
                                 bloqueado_hasta = NULL,
                                 debe_cambiar_clave = 0, clave_cambiada_en = NOW()
              WHERE id = ?',
            [$usuarioNuevo, password_hash($claveNueva, PASSWORD_DEFAULT), $id]
        );
        self::auditar('CAMBIO_CLAVE', $id, ['resultado' => 'ok', 'cambio' => 'usuario y clave']);
        return ['ok' => true, 'usuario' => $usuarioNuevo];
    }

    public static function logout(): void
    {
        self::iniciarSesionPhp();
        $id = self::usuarioId();
        Database::query('DELETE FROM sesiones WHERE id = ?', [hash('sha256', session_id())]);
        if ($id !== null) {
            self::auditar('LOGOUT', $id, []);
        }
        $_SESSION = [];
        session_destroy();
    }

    public static function usuarioId(): ?int
    {
        self::iniciarSesionPhp();
        if (!isset($_SESSION['usuario_id'], $_SESSION['expira'])) {
            return null;
        }
        if ($_SESSION['expira'] < time()) {
            $_SESSION = [];
            return null;
        }
        return (int) $_SESSION['usuario_id'];
    }

    /**
     * La persona detrás de la sesión, cuando la cuenta está pegada a una
     * ficha (todo profesional y todo practicante lo está: la cuenta se
     * crea desde su ficha con el botón 🔑).
     *
     * Devuelve null si no hay sesión o si la cuenta no cuelga de nadie
     * —el administrador de arranque, por ejemplo—. Quien pregunta debe
     * tratar ese null como «no es profesional», nunca como «es todos».
     */
    public static function personaId(): ?int
    {
        $id = self::usuarioId();
        if ($id === null) {
            return null;
        }
        $p = Database::valor('SELECT persona_id FROM usuarios WHERE id = ?', [$id]);
        return $p === null ? null : (int) $p;
    }

    /**
     * ¿Esta sesión ve el centro entero, o solo lo suyo?
     *
     * Sin acceso con clave —el panel abierto, como lo usa Luis hoy— la
     * respuesta es que sí: no hay a quién limitar, y limitar a nadie
     * dejaría la pantalla en blanco.
     */
    public static function veTodoElCentro(): bool
    {
        if (self::usuarioId() === null) {
            return true;
        }
        return self::puede('ver.todo');
    }

    /**
     * El pedazo de WHERE que deja solo los pacientes de quien pregunta.
     *
     * Quien no ve el centro entero recibe lo de SUS pacientes, los que
     * tiene asignados en la ficha, y nada de los demás. Al pasarle uno
     * (renuncia de un colega, cambio de psicóloga) se cambia esa
     * asignación y con ella le llega todo lo suyo, sin tocar nada más.
     *
     * Toda colección que hable de pacientes tiene que usarlo al leer Y al
     * guardar. Faltaba en las pruebas psicológicas: cualquier psicóloga
     * recibía los resultados de los pacientes de las otras.
     *
     * @return array{0:string,1:list<int>}
     */
    public static function soloMisPacientes(string $columna): array
    {
        return self::veTodoElCentro() ? ['', []]
            : [" AND $columna IN (SELECT persona_id FROM pacientes WHERE profesional_id = ?)", [self::personaId() ?? -1]];
    }

    /** ¿Es paciente suyo? */
    public static function atiendeA(int $pacienteId): bool
    {
        return self::veTodoElCentro() || Database::valor(
            'SELECT 1 FROM pacientes WHERE persona_id = ? AND profesional_id = ?',
            [$pacienteId, self::personaId() ?? -1]
        ) !== null;
    }

    /** ¿Está activado el acceso con clave? (hay al menos un usuario activo) */
    public static function habilitado(): bool
    {
        return (int) Database::valor('SELECT COUNT(*) FROM usuarios WHERE activo = 1') > 0;
    }

    /**
     * A nombre de quién se guarda lo que es privado de una persona (hoy,
     * las cuentas personales).
     *
     * Con el acceso con clave activado es el usuario de la sesión. Sin él,
     * el panel no pregunta quién eres pero las cuentas personales igual
     * necesitan un dueño: se usa la cuenta de administrador. Sin esto, la
     * pestaña aceptaría los datos y no los guardaría en ningún sitio.
     */
    public static function duenioDeLoPersonal(): ?int
    {
        $id = self::usuarioId();
        if ($id !== null) {
            return $id;
        }
        $loginRequerido = (int) (Database::valor(
            'SELECT login_requerido FROM centro_config WHERE id = 1'
        ) ?? 0) === 1;
        if ($loginRequerido) {
            return null;      // hay pantalla de acceso: sin sesión, nadie
        }
        $admin = Database::valor(
            "SELECT u.id FROM usuarios u
               JOIN usuario_roles ur ON ur.usuario_id = u.id
               JOIN roles r          ON r.id = ur.rol_id
              WHERE u.activo = 1 AND r.clave = 'admin'
              ORDER BY u.id LIMIT 1"
        );
        return $admin === null ? null : (int) $admin;
    }

    /** Corta la ejecución con 401 si no hay sesión válida. */
    public static function exigir(): int
    {
        $id = self::usuarioId();
        if ($id === null) {
            Http::error('Sesión no iniciada o expirada.', 401);
        }
        return $id;
    }

    /**
     * ¿Entró con una clave que le puso otro y todavía no la cambió?
     *
     * Mientras esto sea cierto, la sesión no sirve para nada más que
     * cambiarla: lo hace cumplir `api/index.php`. La comprobación va
     * contra la base y no contra la sesión, para que quitarle la marca
     * tenga efecto inmediato y no al día siguiente.
     */
    public static function debeCambiarClave(): bool
    {
        $id = self::usuarioId();
        if ($id === null) {
            return false;
        }
        return (int) Database::valor(
            'SELECT debe_cambiar_clave FROM usuarios WHERE id = ?', [$id]
        ) === 1;
    }

    public static function perfil(int $usuarioId): array
    {
        $u = Database::uno(
            'SELECT id, usuario, nombre_completo, persona_id, debe_cambiar_clave
               FROM usuarios WHERE id = ?',
            [$usuarioId]
        ) ?? [];
        $u['debeCambiarClave'] = (int) ($u['debe_cambiar_clave'] ?? 0) === 1;
        // Con qué ficha de profesional se corresponde (su `id` en el panel es
        // el uid de la persona). Sin esto el panel no sabía cuál de las
        // fichas era la suya, y no podía mostrarle solo SU colegiatura.
        $u['persona_uid'] = isset($u['persona_id'])
            ? (string) (Database::valor('SELECT uid FROM personas WHERE id = ?', [(int) $u['persona_id']]) ?? '')
            : '';
        $u['roles'] = array_column(Database::todos(
            'SELECT r.clave FROM usuario_roles ur JOIN roles r ON r.id = ur.rol_id WHERE ur.usuario_id = ?',
            [$usuarioId]
        ), 'clave');
        // Lo que de verdad puede: lo de sus perfiles, más lo que se le
        // agregó a ella, menos lo que se le quitó a ella (db/41).
        $u['permisos'] = array_column(Database::todos(
            'SELECT p.clave
               FROM permisos p
              WHERE (   EXISTS (SELECT 1 FROM usuario_roles ur
                                  JOIN rol_permisos rp ON rp.rol_id = ur.rol_id
                                 WHERE ur.usuario_id = ? AND rp.permiso_id = p.id)
                     OR EXISTS (SELECT 1 FROM usuario_permisos up
                                 WHERE up.usuario_id = ? AND up.permiso_id = p.id
                                   AND up.concedido = 1))
                AND NOT EXISTS (SELECT 1 FROM usuario_permisos up
                                 WHERE up.usuario_id = ? AND up.permiso_id = p.id
                                   AND up.concedido = 0)',
            [$usuarioId, $usuarioId, $usuarioId]
        ), 'clave');
        // Las secciones que este perfil no puede leer. El panel no las pide:
        // antes pedía todas y el servidor rechazaba una decena en cada entrada
        // —más de 200 rechazos por semana anotados a nombre de una psicóloga
        // que no había hecho nada—, y cada pedido inútil retrasaba la carga.
        $tiene = array_flip($u['permisos']);
        $u['noPuedeLeer'] = array_values(array_filter(
            \Centro\Colecciones::ORDEN,
            static function (string $clave) use ($tiene): bool {
                if (\Centro\Colecciones::esDeCadaUsuario($clave)) {
                    return false;
                }
                $p = \Centro\Colecciones::permiso($clave, false);
                if ($p === null) {
                    return false;
                }
                // «a|b»: con uno de los dos ya la puede leer.
                foreach (explode('|', $p) as $x) {
                    if (isset($tiene[$x])) {
                        return false;
                    }
                }
                return true;
            }
        ));
        return $u;
    }

    public static function puede(string $permiso): bool
    {
        $id = self::usuarioId();
        if ($id === null) {
            return false;
        }
        static $cache = [];
        $cache[$id] ??= self::perfil($id)['permisos'];
        // «a|b»: basta con uno de los dos.
        foreach (explode('|', $permiso) as $p) {
            if (in_array($p, $cache[$id], true)) {
                return true;
            }
        }
        return false;
    }

    public static function auditar(string $accion, ?int $usuarioId, array $datos, string $tabla = 'usuarios'): void
    {
        try {
            Database::query(
                'INSERT INTO auditoria (tabla, registro_id, accion, usuario_id, datos_despues, ip, user_agent)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    $tabla,
                    $usuarioId,
                    $accion,
                    $usuarioId,
                    json_encode($datos, JSON_UNESCAPED_UNICODE),
                    Http::ipBinaria(),
                    Http::userAgent(),
                ]
            );
        } catch (\Throwable) {
            // La auditoría nunca debe tumbar la operación principal.
        }
    }
}
