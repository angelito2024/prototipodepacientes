<?php
declare(strict_types=1);

namespace Centro\Repos;

use Centro\Auth;
use Centro\Correlativos;
use Centro\Database;
use Centro\Repositorio;

/**
 * Colección 'payments'.
 *
 * El panel mezcla en una sola lista los pagos de pacientes y los de
 * colegios. El alquiler de consultorio, que también es un ingreso, vive en
 * otra colección (roomUsage). Aquí ambos van a `pagos` y `usos_consultorio`
 * respectivamente, con la categoría explícita.
 */
final class Pagos extends Repositorio
{
    /** paymentType del panel -> ENUM tipo_pago. */
    private const TIPOS = [
        'sesion_completa'  => 'Sesión completa',
        'adelanto_sesion'  => 'Adelanto de sesión',
        'paquete_completo' => 'Paquete completo',
        'adelanto_paquete' => 'Adelanto de paquete',
        'saldo_paquete'    => 'Saldo pendiente',
        'colegio'          => 'Colegio',
        'sesion'           => 'Sesión completa',
        'paquete'          => 'Paquete completo',
        'otro'             => 'Otro',
    ];

    public function clave(): string
    {
        return 'payments';
    }

    /**
     * Si la base ya tiene las columnas del comprobante (db/53). Sin esto,
     * subir el programa antes que la migración dejaba la lectura rota y el
     * panel con «Pagos (0)»: justo lo que pasó con las citas el 30/10.
     */
    private static function conComprobante(): bool
    {
        static $si = null;
        return $si ??= (int) Database::valor(
            "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'pagos' AND column_name = 'comprobante_numero'"
        ) === 1;
    }

    public function leer(): array
    {
        $inverso = array_flip(self::TIPOS);
        $salida = [];
        $comp = self::conComprobante()
            ? 'pg.comprobante_tipo, pg.comprobante_numero, ar.uuid, ar.nombre_original, ar.mime, ar.tamano_bytes, ar.es_enlace, ar.url_externa,'
            : 'NULL AS comprobante_tipo, NULL AS comprobante_numero, NULL AS uuid,';
        // La psicóloga que cobra a sus pacientes recibe solo los pagos de
        // ellos: el corte va en el WHERE, como en Pacientes.
        [$soloMios, $parMios] = Auth::soloMisPacientes('pg.paciente_id');
        $joinComp = self::conComprobante()
            ? 'LEFT JOIN archivos ar ON ar.id = pg.comprobante_archivo_id AND ar.eliminado_en IS NULL'
            : '';
        foreach (Database::todos(
            "SELECT pg.uid, pg.fecha, pg.hora, pg.monto, pg.concepto, pg.tipo_pago,
                    pg.numero_recibo, {$comp}
                    mp.nombre AS metodo, pac.uid AS paciente_uid, cit.uid AS cita_uid
               FROM pagos pg
               {$joinComp}
               LEFT JOIN personas pac    ON pac.id = pg.paciente_id
               LEFT JOIN metodos_pago mp ON mp.id = pg.metodo_pago_id
               LEFT JOIN citas cit       ON cit.id = pg.cita_id
              WHERE pg.anulado_en IS NULL{$soloMios}
              ORDER BY pg.fecha, pg.id",
            $parMios
        ) as $f) {
            $salida[] = [
                'id'          => (string) $f['uid'],
                'patientId'   => (string) ($f['paciente_uid'] ?? ''),
                'date'        => (string) $f['fecha'],
                'time'        => substr((string) ($f['hora'] ?? ''), 0, 5),
                'amount'      => (float) $f['monto'],
                'concept'     => (string) ($f['concepto'] ?? ''),
                'method'      => (string) ($f['metodo'] ?? 'Efectivo'),
                'paymentType' => $inverso[(string) $f['tipo_pago']] ?? 'otro',
                // Si el cobro se hizo desde una cita, queda atado a ella: así
                // la agenda sabe qué sesión está pagada y cuál no.
                'citaId'      => self::nz($f['cita_uid'] ?? null),
                // El numero del comprobante. Los pagos anteriores a la
                // migracion 40 no tenian ninguno; de ahi en adelante lo pone
                // el servidor al guardarlos.
                'numeroRecibo' => self::nz($f['numero_recibo'] ?? null),
                // El papel que se le entregó: el recibo de este sistema o la
                // boleta/factura de SUNAT (db/53). Sin nada, «pendiente».
                'comprobante'       => $f['uuid'] !== null ? \Centro\Archivos::aJson($f) : null,
                'comprobanteTipo'   => self::nz($f['comprobante_tipo'] ?? null),
                'comprobanteNumero' => self::nz($f['comprobante_numero'] ?? null),
            ];
        }
        return $salida;
    }

    public function guardar(mixed $valor): void
    {
        if (!is_array($valor)) {
            return;
        }
        $pacientes = self::mapaPersonas('pacientes');
        // uid de la cita -> su id, para atar el cobro a la sesión que lo generó.
        $citas = [];
        foreach (Database::todos('SELECT id, uid FROM citas WHERE uid IS NOT NULL') as $c) {
            $citas[(string) $c['uid']] = (int) $c['id'];
        }
        $metodos   = $this->metodos();
        $paquetes  = $this->paquetesActivos();
        $usuarioId = Auth::usuarioId();
        $uids = [];
        // Quien ve solo lo suyo guarda solo lo suyo: su lista trae los pagos
        // de SUS pacientes, y si la baja mirara todo, su primer cobro anularía
        // los pagos del resto del centro.
        $veTodo = Auth::veTodoElCentro();

        foreach ($valor as $item) {
            if (!is_array($item)) {
                continue;
            }
            $pacUid = self::txt($item['patientId'] ?? '');
            $monto  = self::num($item['amount'] ?? 0);
            $fecha  = self::fecha($item['date'] ?? null);

            // chk_pago_monto exige monto > 0; chk_pago_destino exige paciente
            // para las categorías Paciente y Colegio.
            if ($monto <= 0 || $fecha === null || !isset($pacientes[$pacUid])) {
                continue;
            }

            $uid = self::txt($item['id'] ?? '') ?: self::nuevoUid();
            $pacienteId = $pacientes[$pacUid];
            if (!$veTodo) {
                $deQuien = Database::valor('SELECT paciente_id FROM pagos WHERE uid = ?', [$uid]);
                if (!Auth::atiendeA($pacienteId)
                    || ($deQuien !== null && !Auth::atiendeA((int) $deQuien))) {
                    continue;   // no es paciente suyo: no se toca
                }
            }
            $uids[] = $uid;
            $tipoPanel  = self::txt($item['paymentType'] ?? 'otro');

            Database::query(
                'INSERT INTO pagos
                    (uid, categoria, paciente_id, paquete_id, tipo_pago, monto,
                     metodo_pago_id, concepto, fecha, hora, cita_id, registrado_por, anulado_en)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NULL)
                 ON DUPLICATE KEY UPDATE
                    categoria=VALUES(categoria), paciente_id=VALUES(paciente_id),
                    paquete_id=VALUES(paquete_id), tipo_pago=VALUES(tipo_pago),
                    monto=VALUES(monto), metodo_pago_id=VALUES(metodo_pago_id),
                    concepto=VALUES(concepto), fecha=VALUES(fecha), hora=VALUES(hora),
                    cita_id=VALUES(cita_id),
                    anulado_en=NULL',
                [
                    $uid,
                    $tipoPanel === 'colegio' ? 'Colegio' : 'Paciente',
                    $pacienteId,
                    $paquetes[$pacienteId] ?? null,
                    self::TIPOS[$tipoPanel] ?? 'Otro',
                    $monto,
                    $metodos[self::txt($item['method'] ?? '')] ?? null,
                    self::nz($item['concept'] ?? null),
                    $fecha,
                    self::hora($item['time'] ?? null),
                    $citas[self::txt($item['citaId'] ?? '')] ?? null,
                    $usuarioId,
                ]
            );
            // El comprobante va aparte del INSERT: un panel viejo que no
            // manda estos campos no tiene por qué borrar lo que ya se subió.
            if (self::conComprobante()
                && (array_key_exists('comprobante', $item) || array_key_exists('comprobanteTipo', $item))) {
                $archivoId = \Centro\Archivos::resolver($item['comprobante'] ?? null, $usuarioId);
                $tipoC = mb_substr(self::txt($item['comprobanteTipo'] ?? ''), 0, 30);
                $numC  = mb_substr(self::txt($item['comprobanteNumero'] ?? ''), 0, 40);
                Database::query(
                    'UPDATE pagos SET comprobante_archivo_id = ?, comprobante_tipo = ?, comprobante_numero = ?
                      WHERE uid = ?',
                    [$archivoId, $tipoC !== '' ? $tipoC : null, $numC !== '' ? $numC : null, $uid]
                );
            }

            /* El numero del comprobante lo pone el SERVIDOR, y despues de que
               el pago exista.

               No lo puede calcular el panel: manda la coleccion entera en
               cada guardado, asi que «el ultimo + 1» daria el mismo numero en
               dos pantallas abiertas — y eso es exactamente lo que viene con
               caja y admision trabajando a la vez.

               Se pide DESPUES del INSERT a proposito: si se pidiera antes y
               el INSERT fallara, el numero quedaria gastado y la serie con un
               hueco que despues hay que explicar.

               Y se mira primero si ya tiene: un pago que se vuelve a mandar
               en la siguiente conciliacion —cosa que pasa en cada guardado—
               no debe estrenar un numero nuevo, o el mismo pago cambiaria de
               comprobante cada vez que alguien toca la pantalla.

               El anio es el del PAGO, no el de hoy: un recibo es de cuando se
               entrego la plata. */
            $yaTiene = Database::valor(
                'SELECT numero_recibo FROM pagos WHERE uid = ?', [$uid]
            );
            if ($yaTiene === null || $yaTiene === '') {
                try {
                    $anio = substr($fecha, 0, 4);
                    Database::query(
                        'UPDATE pagos SET numero_recibo = ?
                          WHERE uid = ? AND (numero_recibo IS NULL OR numero_recibo = \'\')',
                        [Correlativos::formateado('recibo', 'R', $anio), $uid]
                    );
                } catch (\Throwable) {
                    // Si no se puede numerar, el pago queda igual. Perder el
                    // pago por no poder ponerle folio seria mucho peor que un
                    // recibo sin numero.
                }
            }
        }

        // El mismo freno que las demás: sin él, una lectura fallida anulaba
        // todos los pagos de una vez.
        [$soloMios, $parMios] = Auth::soloMisPacientes('paciente_id');
        self::noVaciarTodo('pagos', $uids, (int) Database::valor(
            "SELECT COUNT(*) FROM pagos WHERE anulado_en IS NULL AND categoria IN ('Paciente','Colegio'){$soloMios}", $parMios));

        // Un pago eliminado en el panel se ANULA: queda el rastro contable de
        // que existió y de cuándo se dio de baja.
        $sql = 'UPDATE pagos SET anulado_en = NOW(), anulado_por = ?
                 WHERE anulado_en IS NULL AND categoria IN (\'Paciente\',\'Colegio\')' . $soloMios;
        $par = [$usuarioId, ...$parMios];
        if ($uids !== []) {
            $sql .= ' AND (uid IS NULL OR uid NOT IN (' . implode(',', array_fill(0, count($uids), '?')) . '))';
            $par = [...$par, ...$uids];
        }
        Database::query($sql, $par);
        $this->subirVersion();
    }

    private function metodos(): array
    {
        $mapa = [];
        foreach (Database::todos('SELECT id, nombre FROM metodos_pago') as $m) {
            $mapa[(string) $m['nombre']] = (int) $m['id'];
        }
        return $mapa;
    }

    private function paquetesActivos(): array
    {
        $mapa = [];
        foreach (Database::todos(
            "SELECT paciente_id, id FROM paciente_paquetes WHERE estado = 'Activo'"
        ) as $f) {
            $mapa[(int) $f['paciente_id']] = (int) $f['id'];
        }
        return $mapa;
    }
}
