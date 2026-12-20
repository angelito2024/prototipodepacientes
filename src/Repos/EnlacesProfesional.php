<?php
declare(strict_types=1);

namespace Centro\Repos;

use Centro\Auth;
use Centro\Database;
use Centro\Repositorio as R;
use RuntimeException;

/**
 * El enlace con el que una profesional completa su propia ficha: sus
 * datos de contacto, su colegiatura, a dónde se le paga y, sobre todo,
 * los días y horas en que puede atender.
 *
 * Es el mismo mecanismo del practicante (db/22): clave larga, hash en la
 * base, vence, se anota si se abrió y sirve UNA vez. La diferencia es que
 * acá la ficha ya existe: el formulario llega lleno con lo que el centro
 * tiene, y ella corrige o completa.
 *
 * Lo que NO puede tocar desde aquí, a propósito:
 *   · su nombre y su DNI, que son su identidad y con los que entra;
 *   · lo que se le paga y cómo, que es un acuerdo con el centro;
 *   · su acceso y sus permisos.
 */
final class EnlacesProfesional
{
    private const DIAS_VIGENCIA = 7;

    /** @return array{id:string, token:string, dias:int, nombre:string} */
    public static function generar(string $personaUid, int $dias, string $mensaje): array
    {
        $p = Database::uno(
            'SELECT p.id, p.nombre_completo
               FROM personas p JOIN profesionales pr ON pr.persona_id = p.id
              WHERE p.uid = ? AND p.eliminado_en IS NULL',
            [$personaUid]
        );
        if ($p === null) {
            throw new RuntimeException('Esa profesional ya no está en el sistema.');
        }
        $dias  = max(1, min(30, $dias ?: self::DIAS_VIGENCIA));
        $token = bin2hex(random_bytes(32));
        $uid   = 'pe_' . bin2hex(random_bytes(8));

        // Un enlace vivo por persona: si se manda uno nuevo, el anterior
        // deja de servir. Si no, dos enlaces abiertos en dos teléfonos
        // podrían pisarse la ficha.
        Database::query(
            'UPDATE profesional_enlace SET anulado_en = NOW()
              WHERE persona_id = ? AND usado_en IS NULL AND anulado_en IS NULL',
            [(int) $p['id']]
        );
        Database::query(
            'INSERT INTO profesional_enlace (uid, token_hash, persona_id, mensaje, expira_en, creado_por)
             VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? DAY), ?)',
            [$uid, hash('sha256', $token), (int) $p['id'],
             mb_substr(trim($mensaje), 0, 2000) ?: null, $dias, Auth::usuarioId()]
        );
        Auth::auditar('ENLACE_PROFESIONAL', Auth::usuarioId(),
            ['uid' => $uid, 'persona' => $personaUid, 'dias' => $dias], 'profesionales');

        return ['id' => $uid, 'token' => $token, 'dias' => $dias,
                'nombre' => (string) $p['nombre_completo']];
    }

    /** El estado del último enlace de cada profesional, para la pantalla. */
    public static function ultimos(): array
    {
        $filas = Database::todos(
            'SELECT p.uid AS persona, e.uid, e.creado_en, e.expira_en, e.abierto_en,
                    e.usado_en, e.anulado_en,
                    JSON_UNQUOTE(JSON_EXTRACT(e.enviado_json, \'$.comentario\')) AS comentario
               FROM profesional_enlace e
               JOIN personas p ON p.id = e.persona_id
              WHERE e.id IN (SELECT MAX(id) FROM profesional_enlace GROUP BY persona_id)'
        );
        $out = [];
        foreach ($filas as $f) {
            $out[(string) $f['persona']] = [
                'id'       => (string) $f['uid'],
                'creadoEn' => (string) $f['creado_en'],
                'expiraEn' => $f['expira_en'],
                'abiertoEn'=> $f['abierto_en'],
                'usadoEn'  => $f['usado_en'],
                // Lo que escribió en «¿algo más que debamos saber?».
                'comentario' => ($f['comentario'] ?? 'null') === 'null' ? '' : (string) $f['comentario'],
                'estado'   => $f['anulado_en'] !== null ? 'anulado'
                            : ($f['usado_en'] !== null ? 'actualizado'
                            : (strtotime((string) $f['expira_en']) < time() ? 'vencido'
                            : ($f['abierto_en'] !== null ? 'abierto' : 'enviado'))),
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------
    //  Lo que usa la profesional, sin sesión
    // ------------------------------------------------------------------

    public static function porToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        return Database::uno(
            'SELECT * FROM profesional_enlace WHERE token_hash = ?',
            [hash('sha256', $token)]
        );
    }

    public static function motivoParaNoAbrir(array $e): ?string
    {
        if ($e['anulado_en'] !== null) {
            return 'Este enlace ya no está activo. Pídele uno nuevo al centro.';
        }
        if ($e['usado_en'] !== null) {
            return 'Este enlace ya se usó: tus datos quedaron guardados. '
                 . 'Si necesitas cambiar algo más, pídele al centro un enlace nuevo.';
        }
        if ($e['expira_en'] !== null && strtotime((string) $e['expira_en']) < time()) {
            return 'Este enlace venció. Pídele al centro que te envíe uno nuevo.';
        }
        return null;
    }

    public static function anotarApertura(int $id): void
    {
        Database::query(
            'UPDATE profesional_enlace
                SET n_aperturas = n_aperturas + 1, abierto_en = COALESCE(abierto_en, NOW())
              WHERE id = ?',
            [$id]
        );
    }

    /** Lo que el centro ya tiene, para que el formulario llegue lleno. */
    public static function ficha(int $personaId): array
    {
        $f = Database::uno(
            'SELECT p.nombre_completo, p.documento, p.telefono, p.email, p.fecha_nacimiento,
                    pr.titulo, pr.especialidad, pr.colegiatura, pr.colegiatura_vence,
                    pr.colegiatura_esp, pr.colegiatura_esp_vence,
                    pr.yape, pr.plin, pr.banco, pr.cuenta, pr.cci, pr.titular_cuenta
               FROM personas p JOIN profesionales pr ON pr.persona_id = p.id
              WHERE p.id = ?',
            [$personaId]
        ) ?? [];
        $horario = [];
        foreach (Database::todos(
            'SELECT dia_semana, hora_inicio, hora_fin, activo
               FROM persona_horarios WHERE persona_id = ? AND rol = ? ORDER BY hora_inicio',
            [$personaId, 'Profesional']
        ) as $h) {
            $dia = Personas::diasInverso()[(int) $h['dia_semana']];
            $horario[$dia] ??= ['asiste' => (int) $h['activo'] === 1, 'turnos' => []];
            $horario[$dia]['turnos'][] = ['desde' => substr((string) $h['hora_inicio'], 0, 5),
                                          'hasta' => substr((string) $h['hora_fin'], 0, 5)];
        }
        $dni = (string) ($f['documento'] ?? '');
        return [
            'nombre'        => (string) ($f['nombre_completo'] ?? ''),
            // Solo los últimos tres: para que reconozca que es su ficha,
            // no para que quien reciba el enlace reenviado se lleve el DNI.
            'dniFinal'      => $dni === '' ? '' : substr($dni, -3),
            'telefono'      => (string) ($f['telefono'] ?? ''),
            'email'         => (string) ($f['email'] ?? ''),
            'nacimiento'    => (string) ($f['fecha_nacimiento'] ?? ''),
            'titulo'        => (string) ($f['titulo'] ?? ''),
            'especialidad'  => (string) ($f['especialidad'] ?? ''),
            'colegiatura'   => (string) ($f['colegiatura'] ?? ''),
            'colegiaturaVence' => (string) ($f['colegiatura_vence'] ?? ''),
            'colegiaturaEsp'   => (string) ($f['colegiatura_esp'] ?? ''),
            'colegiaturaEspVence' => (string) ($f['colegiatura_esp_vence'] ?? ''),
            'yape'          => (string) ($f['yape'] ?? ''),
            'plin'          => (string) ($f['plin'] ?? ''),
            'banco'         => (string) ($f['banco'] ?? ''),
            'cuenta'        => (string) ($f['cuenta'] ?? ''),
            'cci'           => (string) ($f['cci'] ?? ''),
            'titular'       => (string) ($f['titular_cuenta'] ?? ''),
            'horario'       => $horario,
        ];
    }

    /**
     * Guarda lo que mandó por el enlace y lo cierra. Todo o nada.
     *
     * @return array{nombre:string}
     */
    public static function guardar(int $enlaceId, array $d): array
    {
        return Database::transaccion(static function () use ($enlaceId, $d): array {
            // Se relee y se bloquea: si el enlace se abrió en dos teléfonos
            // a la vez, solo uno de los dos llega a guardar.
            $e = Database::uno(
                'SELECT * FROM profesional_enlace WHERE id = ? FOR UPDATE', [$enlaceId]
            );
            if ($e === null || self::motivoParaNoAbrir($e) !== null) {
                throw new RuntimeException('Este enlace ya no se puede usar.');
            }
            $pid = (int) $e['persona_id'];
            self::guardarFicha($pid, $d);
            Database::query(
                'UPDATE profesional_enlace SET usado_en = NOW(), enviado_json = ? WHERE id = ?',
                [json_encode($d, JSON_UNESCAPED_UNICODE), $enlaceId]
            );
            return ['nombre' => (string) Database::valor(
                'SELECT nombre_completo FROM personas WHERE id = ?', [$pid]
            )];
        });
    }

    /**
     * Lo que puede cambiar ella de su ficha, venga por el enlace o desde
     * «Mi ficha» dentro de su cuenta. Llamar dentro de una transacción.
     */
    public static function guardarFicha(int $pid, array $d): void
    {
        $email = trim((string) ($d['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Ese correo no parece válido. Revísalo.');
        }
        $horario = is_array($d['horario'] ?? null) ? $d['horario'] : [];
        $semana  = [];
        $algunDia = false;
        foreach (Personas::DIAS as $dia => $_) {
            $h = is_array($horario[$dia] ?? null) ? $horario[$dia] : [];
            $asiste = !empty($h['asiste']);
            // Sin 'turnos' llega de una página abierta desde antes.
            $conTurnos = is_array($h['turnos'] ?? null) && $h['turnos'] !== [];
            $turnos = [];
            foreach ($conTurnos ? $h['turnos'] : [$h] as $t) {
                $desde = R::hora($t['desde'] ?? null) ?? '09:00';
                $hasta = R::hora($t['hasta'] ?? null) ?? '18:00';
                if ($asiste && $hasta <= $desde) {
                    throw new RuntimeException("El {$dia} la hora de salida tiene que ser después de la de entrada.");
                }
                $turnos[] = ['start' => substr($desde, 0, 5), 'end' => substr($hasta, 0, 5)];
            }
            usort($turnos, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
            foreach ($turnos as $i => $t) {
                if ($asiste && $i > 0 && $t['start'] < $turnos[$i - 1]['end']) {
                    throw new RuntimeException("El {$dia} tiene dos turnos que se pisan. Revisa las horas.");
                }
            }
            $algunDia = $algunDia || $asiste;
            $semana[$dia] = ['active' => $asiste, 'start' => $turnos[0]['start'], 'end' => $turnos[count($turnos) - 1]['end']]
                          + ($conTurnos ? ['turnos' => $turnos] : []);
        }
        if (!$algunDia) {
            throw new RuntimeException('Marca por lo menos un día en que puedas atender.');
        }

        $antes = Database::uno('SELECT colegiatura FROM profesionales WHERE persona_id = ?', [$pid]);
        Database::query(
            'UPDATE personas SET telefono = ?, email = ?,
                    fecha_nacimiento = COALESCE(?, fecha_nacimiento)
              WHERE id = ?',
            [R::nz($d['telefono'] ?? null), $email ?: null, R::fecha($d['nacimiento'] ?? null), $pid]
        );

        $coleg = R::nz(preg_replace('/\D/', '', (string) ($d['colegiatura'] ?? '')));
        Database::query(
            // colegiatura_verificada va PRIMERO: MySQL evalúa el SET de
            // izquierda a derecha, y después de asignar `colegiatura` la
            // comparación ya vería el número nuevo. Un número nuevo no lo
            // verificó nadie todavía: lo tiene que mirar el centro.
            'UPDATE profesionales SET
                colegiatura_verificada = IF(? <=> colegiatura, colegiatura_verificada, NULL),
                titulo = ?, especialidad = ?, colegiatura = ?, colegiatura_vence = ?,
                colegiatura_esp = ?, colegiatura_esp_vence = ?,
                yape = ?, plin = ?, banco = ?, cuenta = ?, cci = ?, titular_cuenta = ?
              WHERE persona_id = ?',
            [
                $coleg,
                R::nz($d['titulo'] ?? null), R::nz($d['especialidad'] ?? null),
                $coleg, R::fecha($d['colegiaturaVence'] ?? null),
                R::nz($d['colegiaturaEsp'] ?? null), R::fecha($d['colegiaturaEspVence'] ?? null),
                R::nz($d['yape'] ?? null), R::nz($d['plin'] ?? null),
                R::nz($d['banco'] ?? null), R::nz($d['cuenta'] ?? null),
                R::nz($d['cci'] ?? null), R::nz($d['titular'] ?? null),
                $pid,
            ]
        );
        Personas::guardarHorario($pid, 'Profesional', $semana);

        // Que el panel abierto se entere y recargue la lista.
        Database::query(
            "INSERT INTO coleccion_version (clave, version) VALUES ('professionals', 1)
             ON DUPLICATE KEY UPDATE version = version + 1"
        );
        Auth::auditar('FICHA_PROFESIONAL_ACTUALIZADA', Auth::usuarioId(),
            ['persona_id' => $pid, 'colegiatura_cambio' => ($antes['colegiatura'] ?? null) !== $coleg],
            'profesionales');
    }
}
