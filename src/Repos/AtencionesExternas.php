<?php
declare(strict_types=1);

namespace Centro\Repos;

use Centro\Auth;
use Centro\AvisoAlUsuario;
use Centro\Database;
use Centro\Repositorio;

/**
 * Colección 'atencionesExternas': lo que una profesional atiende en OTRO
 * consultorio (db/44).
 *
 * Existe para que su agenda no se cruce: una hora en Creciendo Juntos es
 * una hora en que no se le puede dar un paciente aquí. No son pacientes
 * del centro, y lo que le pagan allá no es plata del centro: por eso van
 * aparte y no en `personas` ni en `pagos`.
 *
 * Quién ve qué:
 *   · la dueña ve sus filas enteras (paciente, pago, observación);
 *   · la cuenta de administración ve además el NOMBRE del paciente: Luis
 *     lo pidió el 20/12/2026 para llevar el control de su equipo. No le
 *     llegan el DNI, el pago, la dirección ni la observación: son datos
 *     de otro centro y no hacen falta para eso;
 *   · recepción (ve el centro, no administra) solo la hora ocupada y el
 *     consultorio, para no agendar encima;
 *   · las demás profesionales no las reciben: no es su agenda.
 */
final class AtencionesExternas extends Repositorio
{
    private const ESTADOS = ['Programada', 'Atendida', 'Cancelada'];
    private const MODALIDADES = ['Presencial', 'Virtual', 'Domicilio'];

    /**
     * Lo de otros consultorios se anota para que la agenda no se cruce y le
     * dé tiempo de llegar: entre dos lugares físicos distintos se dejan
     * estos minutos. Lo virtual no pide traslado (se conecta desde donde
     * esté). El panel usa el mismo número (MINUTOS_DE_TRASLADO en index.html).
     */
    public const MINUTOS_DE_TRASLADO = 30;
    private const FISICAS = ['Presencial', 'Domicilio', 'Colegio'];

    /**
     * Si lo que ese profesional atiende afuera impide una cita de MAGUSA en
     * [inicio, inicio + duración) con esa modalidad, el texto de por qué.
     */
    public static function impideCita(int $profId, string $inicio, int $duracion, string $modalidad): ?string
    {
        $m = self::MINUTOS_DE_TRASLADO;
        $filas = Database::todos(
            "SELECT DATE_FORMAT(inicio, '%H:%i') AS h, DATE_FORMAT(fin, '%H:%i') AS f,
                    consultorio, modalidad,
                    (inicio < (? + INTERVAL ? MINUTE) AND fin > ?) AS pisa
               FROM atenciones_externas
              WHERE profesional_id = ? AND eliminado_en IS NULL AND estado <> 'Cancelada'
                AND inicio < (? + INTERVAL ? MINUTE) AND fin > (? - INTERVAL ? MINUTE)
              ORDER BY inicio",
            [$inicio, $duracion, $inicio, $profId, $inicio, $duracion + $m, $inicio, $m]
        );
        foreach ($filas as $x) {
            if ((int) $x['pisa'] === 1) {
                return sprintf('ese día atiende en %s de %s a %s', $x['consultorio'], $x['h'], $x['f']);
            }
            if (in_array($modalidad, self::FISICAS, true)
                && in_array((string) ($x['modalidad'] ?? 'Presencial'), self::FISICAS, true)) {
                return sprintf('ese día atiende en %s de %s a %s y no le da tiempo de llegar '
                    . '(se dejan %d minutos de traslado entre un consultorio y otro)',
                    $x['consultorio'], $x['h'], $x['f'], $m);
            }
        }
        return null;
    }

    public function clave(): string
    {
        return 'atencionesExternas';
    }

    public function leer(): array
    {
        $yo     = Auth::personaId();
        $veTodo = Auth::veTodoElCentro();
        if ($yo === null && !$veTodo) {
            return [];
        }

        // Sin cuentas con clave no hay a quién limitar (ver veTodoElCentro).
        $administra = $veTodo && (Auth::usuarioId() === null || Auth::puede('usuarios.editar'));

        $salida = [];
        foreach (Database::todos(
            'SELECT e.*, p.uid AS profesional_uid
               FROM atenciones_externas e
               JOIN personas p ON p.id = e.profesional_id
              WHERE e.eliminado_en IS NULL
              ORDER BY e.inicio'
        ) as $f) {
            $inicio = (string) $f['inicio'];
            $base = [
                'id'             => (string) $f['uid'],
                'professionalId' => (string) $f['profesional_uid'],
                'consultorio'    => (string) $f['consultorio'],
                'date'           => substr($inicio, 0, 10),
                'time'           => substr($inicio, 11, 5),
                'duracion'       => (int) $f['duracion_min'],
                'modality'       => (string) ($f['modalidad'] ?? 'Presencial'),
                'status'         => (string) $f['estado'],
            ];

            if ($yo !== null && (int) $f['profesional_id'] === $yo) {
                $salida[] = $base + [
                    'documento'   => (string) ($f['documento'] ?? ''),
                    'nombre'      => (string) $f['nombre'],
                    'lugar'       => (string) ($f['lugar'] ?? ''),
                    'montoPagado' => $f['monto_pagado'] === null ? null : (float) $f['monto_pagado'],
                    'fechaPago'   => (string) ($f['fecha_pago'] ?? ''),
                    'observacion' => (string) ($f['observacion'] ?? ''),
                ];
            } elseif ($veTodo) {
                // El pago, el DNI y lo demás son de ella y no salen de aquí.
                $salida[] = $base + ['ajena' => true]
                    + ($administra ? ['nombre' => (string) $f['nombre']] : []);
            }
        }
        return $salida;
    }

    public function guardar(mixed $valor): void
    {
        // Solo una profesional con ficha tiene agenda en otro consultorio.
        // Quien no la tiene (la cuenta de administración) no escribe aquí:
        // lo que recibió son horas ocupadas de otras, no algo suyo.
        $yo = Auth::personaId();
        if ($yo === null || !is_array($valor)) {
            return;
        }

        $uids = [];
        $bajaPedida = false;
        foreach ($valor as $item) {
            if (!is_array($item) || !empty($item['ajena'])) {
                continue;
            }
            // Borrar la última: la lista llegaría vacía, y una lista vacía
            // se frena por si fue un error de lectura. Así se distingue
            // «no pude leer» de «quiero quitar esta».
            if (!empty($item['_baja'])) {
                $bajaPedida = true;
                continue;
            }
            $nombre = self::nz($item['nombre'] ?? null);
            $fecha  = self::fecha($item['date'] ?? null);
            $hora   = self::hora($item['time'] ?? null);
            $consul = self::nz($item['consultorio'] ?? null);
            if ($nombre === null || $fecha === null || $hora === null || $consul === null) {
                continue;
            }

            $uid = self::txt($item['id'] ?? '') ?: self::nuevoUid();
            $previa = Database::uno(
                'SELECT profesional_id, inicio, duracion_min, estado, modalidad
                   FROM atenciones_externas WHERE uid = ?', [$uid]
            );
            // Lo de otra profesional ni se crea ni se cambia.
            if ($previa !== null && (int) $previa['profesional_id'] !== $yo) {
                continue;
            }

            $hora     = substr($hora, 0, 5);
            $inicio   = $fecha . ' ' . $hora . ':00';
            $duracion = max(10, min(480, self::ent($item['duracion'] ?? 60) ?: 60));
            $estado   = self::enum($item['status'] ?? null, self::ESTADOS, 'Programada');
            $modalidadNueva = self::enum($item['modality'] ?? null, self::MODALIDADES, 'Presencial');

            // El cruce se mira solo en lo nuevo o lo que cambió de hora.
            // El panel reenvía la lista entera en cada guardado: si se
            // comprobara todo, una cita vieja que quedó encimada bloquearía
            // para siempre cualquier otro cambio.
            $cambioDeHora = $previa === null
                || (string) $previa['inicio'] !== $inicio
                || (int) $previa['duracion_min'] !== $duracion
                || ($previa['estado'] === 'Cancelada' && $estado !== 'Cancelada')
                || (string) ($previa['modalidad'] ?? '') !== $modalidadNueva;
            if ($cambioDeHora && $estado !== 'Cancelada') {
                $this->sinCruce($yo, $uid, $inicio, $duracion, $fecha, $hora, $modalidadNueva, $consul);
            }

            $monto = self::nz($item['montoPagado'] ?? null);
            $uids[] = $uid;
            Database::query(
                'INSERT INTO atenciones_externas
                    (uid, profesional_id, consultorio, documento, nombre, inicio,
                     duracion_min, modalidad, lugar, estado, monto_pagado, fecha_pago,
                     observacion, eliminado_en)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NULL)
                 ON DUPLICATE KEY UPDATE
                    consultorio=VALUES(consultorio), documento=VALUES(documento),
                    nombre=VALUES(nombre), inicio=VALUES(inicio),
                    duracion_min=VALUES(duracion_min), modalidad=VALUES(modalidad),
                    lugar=VALUES(lugar), estado=VALUES(estado),
                    monto_pagado=VALUES(monto_pagado), fecha_pago=VALUES(fecha_pago),
                    observacion=VALUES(observacion), eliminado_en=NULL',
                [
                    $uid, $yo, mb_substr($consul, 0, 150),
                    self::nz($item['documento'] ?? null),
                    mb_substr($nombre, 0, 200), $inicio, $duracion,
                    $modalidadNueva,
                    self::nz(mb_substr((string) ($item['lugar'] ?? ''), 0, 500)),
                    $estado,
                    $monto === null ? null : max(0, round((float) $monto, 2)),
                    $monto === null ? null : self::fecha($item['fechaPago'] ?? null),
                    self::nz(mb_substr((string) ($item['observacion'] ?? ''), 0, 500)),
                ]
            );
        }

        // Se da de baja solo entre lo suyo: lo de las demás nunca se le
        // mandó, y que falte en su lista no quiere decir que se borró.
        if (!$bajaPedida) self::noVaciarTodo('atenciones de otros consultorios', $uids, (int) Database::valor(
            'SELECT COUNT(*) FROM atenciones_externas WHERE eliminado_en IS NULL AND profesional_id = ?',
            [$yo]
        ));
        $sql = 'UPDATE atenciones_externas SET eliminado_en = NOW()
                 WHERE eliminado_en IS NULL AND profesional_id = ?';
        $par = [$yo];
        if ($uids !== []) {
            $sql .= ' AND uid NOT IN (' . implode(',', array_fill(0, count($uids), '?')) . ')';
            $par = array_merge($par, $uids);
        }
        Database::query($sql, $par);
        $this->subirVersion();
    }

    /**
     * Una persona no está en dos sitios a la vez. Se compara con sus
     * citas del centro y con sus otras atenciones de afuera. El candado
     * va aquí y no solo en la pantalla: si no, bastaría llamar a la API.
     */
    private function sinCruce(int $yo, string $uid, string $inicio, int $duracion,
                              string $fecha, string $hora,
                              string $modalidad = 'Presencial', string $consultorio = ''): void
    {
        // Entre lugares físicos distintos hace falta tiempo para llegar: no
        // basta con que las horas no se pisen.
        $m = in_array($modalidad, self::FISICAS, true) ? self::MINUTOS_DE_TRASLADO : 0;
        if ($m > 0) {
            $cerca = Database::uno(
                "SELECT DATE_FORMAT(inicio, '%H:%i') AS h FROM citas
                  WHERE profesional_id = ? AND eliminado_en IS NULL
                    AND estado NOT IN ('Cancelada','Reprogramada')
                    AND modalidad IN ('Presencial','Domicilio','Colegio')
                    AND inicio < (? + INTERVAL ? MINUTE) AND fin > (? - INTERVAL ? MINUTE)
                    AND NOT (inicio < (? + INTERVAL ? MINUTE) AND fin > ?)
                  LIMIT 1",
                [$yo, $inicio, $duracion + $m, $inicio, $m, $inicio, $duracion, $inicio]
            );
            if ($cerca !== null) {
                throw new AvisoAlUsuario(sprintf(
                    'No se guardó: el %s tiene cita en MAGUSA a las %s y no da tiempo de llegar '
                    . '(se dejan %d minutos de traslado entre un consultorio y otro). Elija otra hora.',
                    self::fechaLegible($fecha), $cerca['h'], $m
                ));
            }
            $otraCerca = Database::uno(
                "SELECT DATE_FORMAT(inicio, '%H:%i') AS h, consultorio FROM atenciones_externas
                  WHERE profesional_id = ? AND eliminado_en IS NULL AND estado <> 'Cancelada'
                    AND uid <> ? AND consultorio <> ? AND modalidad IN ('Presencial','Domicilio')
                    AND inicio < (? + INTERVAL ? MINUTE) AND fin > (? - INTERVAL ? MINUTE)
                    AND NOT (inicio < (? + INTERVAL ? MINUTE) AND fin > ?)
                  LIMIT 1",
                [$yo, $uid, $consultorio, $inicio, $duracion + $m, $inicio, $m, $inicio, $duracion, $inicio]
            );
            if ($otraCerca !== null) {
                throw new AvisoAlUsuario(sprintf(
                    'No se guardó: el %s tiene atención en %s a las %s y no da tiempo de llegar '
                    . '(se dejan %d minutos de traslado entre un consultorio y otro).',
                    self::fechaLegible($fecha), $otraCerca['consultorio'], $otraCerca['h'], $m
                ));
            }
        }
        $choca = Database::uno(
            "SELECT DATE_FORMAT(inicio, '%H:%i') AS h FROM citas
              WHERE profesional_id = ? AND eliminado_en IS NULL
                AND estado NOT IN ('Cancelada','Reprogramada')
                AND inicio < (? + INTERVAL ? MINUTE) AND fin > ?
              LIMIT 1",
            [$yo, $inicio, $duracion, $inicio]
        );
        if ($choca !== null) {
            throw new AvisoAlUsuario(sprintf(
                'No se guardó: el %s a las %s ya tiene una cita en MAGUSA a las %s. '
                . 'Elija otra hora o mueva primero la cita del centro.',
                self::fechaLegible($fecha), $hora, $choca['h']
            ));
        }
        $otra = Database::uno(
            "SELECT DATE_FORMAT(inicio, '%H:%i') AS h, consultorio FROM atenciones_externas
              WHERE profesional_id = ? AND eliminado_en IS NULL AND estado <> 'Cancelada'
                AND uid <> ? AND inicio < (? + INTERVAL ? MINUTE) AND fin > ?
              LIMIT 1",
            [$yo, $uid, $inicio, $duracion, $inicio]
        );
        if ($otra !== null) {
            throw new AvisoAlUsuario(sprintf(
                'No se guardó: el %s a las %s ya tiene otra atención en %s a las %s.',
                self::fechaLegible($fecha), $hora, $otra['consultorio'], $otra['h']
            ));
        }
    }

    private static function fechaLegible(string $iso): string
    {
        [$a, $m, $d] = explode('-', $iso);
        return sprintf('%s/%s/%s', $d, $m, $a);
    }
}
