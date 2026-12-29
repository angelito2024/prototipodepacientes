<?php

declare(strict_types=1);

namespace Centro\Repos;

use Centro\Auth;
use Centro\Correlativos;
use Centro\Database;

/**
 * La profesional sugiere el plan, administración lo activa.
 *
 * Después de la primera consulta la que sabe qué necesita el paciente es
 * la psicóloga; el precio, la forma de pago y el cobro son de
 * administración. Este repositorio guarda la sugerencia —qué, cuántas
 * sesiones, con qué frecuencia, sin precio— con un código que se dicta
 * por teléfono (PQ-2026-00001), y deja que administración la busque por
 * ese código o por el DNI del paciente.
 *
 * Activar NO crea aquí el paquete: el panel lo abre por el camino de
 * siempre (el mismo formulario de «Nuevo paquete») y recién entonces
 * marca la sugerencia como activada. Dos caminos para crear un paquete
 * terminan siempre separándose, y el que menos se usa es el que se rompe.
 */
final class Planes
{
    /** Compartido: usa el paquete de otro paciente (la mamá que consume del
     *  paquete del hijo). Necesita la migración 54. */
    private const TIPOS = ['Paquete', 'Sesiones', 'Compartido'];

    /** ¿Ya está cargada la migración 54 (precio y titular)? Subir el código
     *  antes que la migración no debe dejar la bandeja vacía. */
    private static function conInicio(): bool
    {
        static $si = null;
        return $si ??= (int) Database::valor(
            "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'planes_sugeridos' AND column_name = 'consulta_aparte'"
        ) > 0;
    }

    private static function conPrecio(): bool
    {
        static $si = null;
        return $si ??= (int) Database::valor(
            "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'planes_sugeridos' AND column_name = 'titular_id'"
        ) > 0;
    }

    /**
     * ¿Esta sesión activa planes, o solo los sugiere?
     *
     * Sin acceso con clave —el panel abierto, como lo usa Luis hoy— sí:
     * no hay administración a quien mandarle nada. Mismo criterio que
     * `Bajas::puedeEjecutar()`.
     */
    public static function puedeActivar(): bool
    {
        if (Auth::usuarioId() === null) {
            return true;
        }
        return Auth::puede('planes.activar');
    }

    /** ¿Este paciente es de quien pregunta? Lo mismo que Historia::puedoVerla. */
    private static function esMiPaciente(int $pacienteId): bool
    {
        if (Auth::veTodoElCentro()) {
            return true;
        }
        $mia = Auth::personaId();
        if ($mia === null) {
            return false;
        }
        return (int) (Database::valor(
            'SELECT COUNT(*) FROM pacientes WHERE persona_id = ? AND profesional_id = ?',
            [$pacienteId, $mia]
        ) ?? 0) > 0;
    }

    /**
     * Los planes que esta sesión puede ver.
     *
     * Quien activa ve los de todo el centro; la profesional, los de sus
     * pacientes y los que sugirió ella. Lo resuelto se trae solo de los
     * últimos 90 días: la bandeja es para trabajar, no un archivo.
     *
     * @return list<array<string,mixed>>
     */
    public static function listar(): array
    {
        $todos = self::puedeActivar() || Auth::veTodoElCentro();
        $mia   = Auth::personaId() ?? -1;

        $extra = self::conPrecio()
            ? 'ps.precio, tt.uid AS titularId, tt.nombre_completo AS titularNombre,'
            : 'NULL AS precio, NULL AS titularId, NULL AS titularNombre,';
        $extra .= self::conInicio() ? ' ps.inicio, ps.consulta_aparte AS consultaAparte,' : ' NULL AS inicio, NULL AS consultaAparte,';
        $joinT = self::conPrecio() ? 'LEFT JOIN personas tt ON tt.id = ps.titular_id' : '';
        $filas = Database::todos(
            "SELECT ps.uid, ps.codigo, ps.tipo, ps.sesiones, {$extra} ps.concepto, ps.frecuencia,
                    ps.nota, ps.cita_uid AS citaUid, ps.estado,
                    ps.sugerido_en AS sugeridoEn, ps.resuelto_en AS resueltoEn,
                    ps.nota_respuesta AS notaRespuesta,
                    pp.uid AS pacienteId, pp.nombre_completo AS pacienteNombre,
                    pp.documento AS documento, pp.telefono AS telefono,
                    pr.uid AS profesionalId, pr.nombre_completo AS profesionalNombre,
                    u.nombre_completo AS sugeridoPor,
                    ur.nombre_completo AS resueltoPor
               FROM planes_sugeridos ps
               JOIN personas pp      ON pp.id = ps.paciente_id
               LEFT JOIN pacientes pa ON pa.persona_id = ps.paciente_id
               LEFT JOIN personas pr ON pr.id = ps.profesional_id
               LEFT JOIN usuarios u  ON u.id = ps.sugerido_por
               LEFT JOIN usuarios ur ON ur.id = ps.resuelto_por
               {$joinT}
              WHERE (ps.estado = 'Pendiente' OR ps.resuelto_en >= NOW() - INTERVAL 90 DAY)
                AND (? = 1 OR ps.profesional_id = ? OR pa.profesional_id = ?)
              ORDER BY ps.estado <> 'Pendiente', ps.sugerido_en DESC",
            [$todos ? 1 : 0, $mia, $mia]
        );
        return array_map(static function (array $f): array {
            $f['sesiones'] = $f['sesiones'] === null ? null : (int) $f['sesiones'];
            $f['precio']   = $f['precio'] === null ? null : (float) $f['precio'];
            $f['consultaAparte'] = $f['consultaAparte'] === null ? null : (int) $f['consultaAparte'] === 1;
            return $f;
        }, $filas);
    }

    /**
     * La profesional sugiere (o corrige) el plan de un paciente.
     *
     * Hay un solo plan pendiente por paciente —lo exige la base—, así que
     * si ya existe uno, sugerir otra vez lo corrige en vez de fallar: es lo
     * que pasa cuando la psicóloga cambia de idea después de la segunda
     * sesión, y obligarla a buscar la sugerencia vieja para borrarla
     * primero solo produciría dos llamadas a administración.
     *
     * @return array{ok:bool, error?:string, uid?:string, codigo?:string, corregido?:bool}
     */
    public static function sugerir(array $c): array
    {
        $pacUid   = trim((string) ($c['pacienteId'] ?? ''));
        $tipo     = (string) ($c['tipo'] ?? 'Paquete');
        $concepto = trim((string) ($c['concepto'] ?? ''));
        $sesiones = (int) ($c['sesiones'] ?? 0);
        $frec     = trim((string) ($c['frecuencia'] ?? ''));
        $nota     = trim((string) ($c['nota'] ?? ''));
        $citaUid  = trim((string) ($c['citaUid'] ?? ''));
        $precio   = round((float) ($c['precio'] ?? 0), 2);
        $titUid   = trim((string) ($c['titularId'] ?? ''));
        // Desde cuándo cuenta el paquete y si la consulta se pagó aparte.
        $inicio   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($c['inicio'] ?? '')) ? (string) $c['inicio'] : null;
        $aparte   = array_key_exists('consultaAparte', $c) && $c['consultaAparte'] !== null ? (!empty($c['consultaAparte']) ? 1 : 0) : null;

        if (!in_array($tipo, self::TIPOS, true)) {
            return ['ok' => false, 'error' => 'Elige si es un paquete o sesiones sueltas.'];
        }
        if ($concepto === '') {
            return ['ok' => false, 'error' => 'Escribe de qué es el plan (por ejemplo: Terapia, Evaluación).'];
        }
        if ($tipo === 'Compartido' && !self::conPrecio()) {
            return ['ok' => false, 'error' => 'Falta actualizar la base de datos para los paquetes compartidos. Avísale a administración.'];
        }
        if ($precio < 0 || $precio > 100000) {
            return ['ok' => false, 'error' => 'El precio no es válido.'];
        }
        if ($tipo === 'Paquete' && ($sesiones < 1 || $sesiones > 200)) {
            return ['ok' => false, 'error' => 'Pon cuántas sesiones tendría el paquete.'];
        }
        if ($sesiones < 0 || $sesiones > 200) {
            return ['ok' => false, 'error' => 'El número de sesiones no es válido.'];
        }

        $pac = Database::uno(
            'SELECT p.id, pa.profesional_id
               FROM personas p JOIN pacientes pa ON pa.persona_id = p.id
              WHERE p.uid = ? AND p.eliminado_en IS NULL',
            [$pacUid]
        );
        if ($pac === null) {
            return ['ok' => false, 'error' => 'No encuentro a ese paciente.'];
        }
        $pacId = (int) $pac['id'];
        if (!self::esMiPaciente($pacId)) {
            return ['ok' => false, 'error' => 'Solo puedes sugerir el plan de tus pacientes.'];
        }
        // Compartido: el dueño del paquete tiene que ser otro paciente suyo
        // y tener un paquete en curso; si no, no hay bolsa de dónde descontar.
        $titId = null;
        if ($tipo === 'Compartido') {
            $tit = Database::uno(
                "SELECT p.id FROM personas p JOIN pacientes pa ON pa.persona_id = p.id
                  WHERE p.uid = ? AND p.eliminado_en IS NULL", [$titUid]);
            if ($tit === null || (int) $tit['id'] === $pacId) {
                return ['ok' => false, 'error' => 'Elige de qué paciente es el paquete que va a usar.'];
            }
            $titId = (int) $tit['id'];
            if (!self::esMiPaciente($titId)) {
                return ['ok' => false, 'error' => 'Ese paquete es de un paciente que no atiendes tú. Pídeselo a administración.'];
            }
            if (Database::valor("SELECT 1 FROM paciente_paquetes WHERE paciente_id = ? AND estado = 'Activo' AND sesiones_totales > 0 AND titular_id IS NULL", [$titId]) === null) {
                return ['ok' => false, 'error' => 'Ese paciente no tiene un paquete en curso del cual descontar.'];
            }
            $sesiones = 0;
            $precio = 0.0;
        }
        // A nombre de quién queda: de la profesional que lo sugiere; si
        // lo carga administración, del profesional del paciente.
        $profId = Auth::personaId() ?? ($pac['profesional_id'] === null ? null : (int) $pac['profesional_id']);

        $datos = [
            $tipo, $sesiones > 0 ? $sesiones : null, mb_substr($concepto, 0, 150),
            $frec === '' ? null : mb_substr($frec, 0, 60),
            $nota === '' ? null : $nota,
        ];

        $ya = Database::uno(
            "SELECT uid, codigo FROM planes_sugeridos WHERE paciente_id = ? AND estado = 'Pendiente'",
            [$pacId]
        );
        if ($ya !== null) {
            Database::query(
                'UPDATE planes_sugeridos
                    SET tipo = ?, sesiones = ?, concepto = ?, frecuencia = ?, nota = ?,
                        profesional_id = ?, sugerido_por = ?, sugerido_en = NOW()
                  WHERE uid = ?',
                [...$datos, $profId, Auth::usuarioId(), $ya['uid']]
            );
            self::guardarPrecio((string) $ya['uid'], $precio, $titId, $inicio, $aparte);
            Auth::auditar('PLAN_CORREGIDO', Auth::usuarioId(), ['codigo' => $ya['codigo']], 'planes_sugeridos');
            return ['ok' => true, 'uid' => (string) $ya['uid'], 'codigo' => (string) $ya['codigo'], 'corregido' => true];
        }

        $uid = bin2hex(random_bytes(16));
        $anio = date('Y');
        // El número y la fila van en la misma transacción: si el INSERT
        // falla, el contador vuelve atrás con él y la serie no queda con
        // un hueco que haya que explicar.
        $codigo = Database::transaccion(static function () use ($uid, $anio, $pacId, $profId, $datos, $citaUid): string {
            $codigo = Correlativos::formateado('plan', 'PQ', $anio);
            Database::query(
                'INSERT INTO planes_sugeridos
                        (uid, codigo, paciente_id, profesional_id, tipo, sesiones, concepto,
                         frecuencia, nota, cita_uid, sugerido_por)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$uid, $codigo, $pacId, $profId, ...$datos, $citaUid === '' ? null : $citaUid, Auth::usuarioId()]
            );
            return $codigo;
        });
        self::guardarPrecio($uid, $precio, $titId, $inicio, $aparte);
        Auth::auditar('PLAN_SUGERIDO', Auth::usuarioId(), ['codigo' => $codigo], 'planes_sugeridos');
        return ['ok' => true, 'uid' => $uid, 'codigo' => (string) $codigo, 'corregido' => false];
    }

    /** El precio propuesto y el dueño del paquete, aparte del INSERT para que
     *  el código funcione aunque la migración 54 todavía no esté cargada. */
    private static function guardarPrecio(string $uid, float $precio, ?int $titId, ?string $inicio = null, ?int $aparte = null): void
    {
        if (!self::conPrecio()) {
            return;
        }
        Database::query(
            'UPDATE planes_sugeridos SET precio = ?, titular_id = ? WHERE uid = ?',
            [$precio > 0 ? $precio : null, $titId, $uid]
        );
        if (self::conInicio()) {
            Database::query(
                'UPDATE planes_sugeridos SET inicio = ?, consulta_aparte = ? WHERE uid = ?',
                [$inicio, $aparte, $uid]
            );
        }
    }

    /**
     * Administración lo activa o lo descarta. La profesional puede
     * retirar (descartar) solo una sugerencia suya que siga pendiente.
     *
     * @return array{ok:bool, error?:string, estado?:string}
     */
    public static function resolver(string $uid, string $estado, string $nota): array
    {
        if (!in_array($estado, ['Activado', 'Descartado'], true)) {
            return ['ok' => false, 'error' => 'No entiendo qué hacer con ese plan.'];
        }
        $p = Database::uno(
            "SELECT paciente_id, profesional_id, codigo FROM planes_sugeridos
              WHERE uid = ? AND estado = 'Pendiente'",
            [$uid]
        );
        if ($p === null) {
            return ['ok' => false, 'error' => 'Ese plan ya fue resuelto.'];
        }
        if (!self::puedeActivar()) {
            $esSuya = Auth::personaId() !== null && (int) ($p['profesional_id'] ?? -1) === Auth::personaId();
            if ($estado === 'Activado' || !$esSuya) {
                return ['ok' => false, 'error' => 'Los planes los activa administración.'];
            }
        }
        Database::query(
            "UPDATE planes_sugeridos
                SET estado = ?, resuelto_por = ?, resuelto_en = NOW(), nota_respuesta = ?
              WHERE uid = ? AND estado = 'Pendiente'",
            [$estado, Auth::usuarioId(), trim($nota) === '' ? null : mb_substr(trim($nota), 0, 500), $uid]
        );
        Auth::auditar($estado === 'Activado' ? 'PLAN_ACTIVADO' : 'PLAN_DESCARTADO', Auth::usuarioId(),
            ['codigo' => $p['codigo']], 'planes_sugeridos');
        return ['ok' => true, 'estado' => $estado];
    }
}
