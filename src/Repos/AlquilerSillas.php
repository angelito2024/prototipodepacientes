<?php
declare(strict_types=1);

namespace Centro\Repos;

use Centro\Archivos;
use Centro\Auth;
use Centro\Correlativos;
use Centro\Database;
use Centro\Repositorio;

/**
 * Colección 'alquilerSillas' (db/49): los pedidos de alquiler de sillas,
 * con sus pagos, y cuántas sillas tiene el centro.
 *
 * Llega y sale como un objeto, no como lista, porque junto a los pedidos
 * viaja la cantidad de sillas propias: sin ese número el panel no puede
 * decir cuántas faltan cuando se piden más de las que hay.
 *
 *   { stock: 70, precioSugerido: 2.5, pedidos: [ {…, pagos: [ … ]} ] }
 *
 * Los números de los papeles los pone el servidor, como en todo el
 * sistema: el panel manda la colección entera, y si calculara «el último
 * + 1» dos pantallas abiertas sacarían el mismo.
 *   · la proforma, AS-2026-00001, al crear el pedido;
 *   · el recibo de cada pago, de la MISMA serie R de los recibos del
 *     centro: un recibo es un recibo, venga de una sesión o de sillas, y
 *     dos series con la misma letra chocarían en el número.
 */
final class AlquilerSillas extends Repositorio
{
    private const ESTADOS  = ['Proforma', 'Confirmado', 'Entregado', 'Devuelto', 'Cancelado'];
    private const ENTREGAS = ['Llevamos', 'Recoge'];
    private const DISTRITO = 'San Juan de Lurigancho';

    public function clave(): string
    {
        return 'alquilerSillas';
    }

    public function leer(): array
    {
        $cfg = Database::uno('SELECT * FROM alquiler_sillas_config WHERE id = 1') ?? [];

        $pagos = [];
        foreach (Database::todos(
            'SELECT p.*, a.uuid, a.nombre_original, a.mime, a.tamano_bytes, a.es_enlace, a.url_externa
               FROM alquiler_sillas_pagos p
               LEFT JOIN archivos a ON a.id = p.comprobante_archivo_id AND a.eliminado_en IS NULL
              WHERE p.eliminado_en IS NULL
              ORDER BY p.fecha, p.id'
        ) as $p) {
            $pagos[(int) $p['pedido_id']][] = [
                'id'          => (string) $p['uid'],
                'fecha'       => (string) $p['fecha'],
                'monto'       => (float) $p['monto'],
                'medio'       => (string) ($p['medio'] ?? ''),
                'operacion'   => (string) ($p['operacion'] ?? ''),
                'numero'      => (string) ($p['numero_recibo'] ?? ''),
                'comprobante' => $p['uuid'] !== null ? Archivos::aJson($p) : null,
            ];
        }

        $pedidos = [];
        foreach (Database::todos(
            'SELECT * FROM alquiler_sillas WHERE eliminado_en IS NULL ORDER BY fecha_entrega, id'
        ) as $f) {
            $pedidos[] = [
                'id'                => (string) $f['uid'],
                'codigo'            => (string) ($f['codigo'] ?? ''),
                'documento'         => (string) ($f['documento'] ?? ''),
                'nombre'            => (string) $f['nombre'],
                'telefono'          => (string) ($f['telefono'] ?? ''),
                'correo'            => (string) ($f['correo'] ?? ''),
                'distrito'          => (string) $f['distrito'],
                'direccion'         => (string) ($f['direccion'] ?? ''),
                'ubicacion'         => (string) ($f['ubicacion'] ?? ''),
                'cantidad'          => (int) $f['cantidad'],
                'precioUnitario'    => (float) $f['precio_unitario'],
                'entrega'           => (string) $f['entrega'],
                'costoMovilidad'    => (float) $f['costo_movilidad'],
                'total'             => (float) $f['total'],
                'fechaEntrega'      => (string) $f['fecha_entrega'],
                'horaEntrega'       => $f['hora_entrega'] !== null ? substr((string) $f['hora_entrega'], 0, 5) : '',
                'fechaRecojo'       => (string) $f['fecha_recojo'],
                'horaRecojo'        => $f['hora_recojo'] !== null ? substr((string) $f['hora_recojo'], 0, 5) : '',
                'estado'            => (string) $f['estado'],
                'motivoCancelacion' => (string) ($f['motivo_cancelacion'] ?? ''),
                'observacion'       => (string) ($f['observacion'] ?? ''),
                'creadoEn'          => substr((string) $f['creado_en'], 0, 10),
                'pagos'             => $pagos[(int) $f['id']] ?? [],
            ];
        }

        return [
            'stock'          => (int) ($cfg['sillas_propias'] ?? 70),
            'precioSugerido' => isset($cfg['precio_sugerido']) ? (float) $cfg['precio_sugerido'] : null,
            // De dónde salen las sillas y la tarifa de la movilidad (db/50).
            'movilidad'      => [
                'origen' => (string) ($cfg['origen_texto'] ?? ''),
                'lat'    => isset($cfg['origen_lat']) ? (float) $cfg['origen_lat'] : null,
                'lng'    => isset($cfg['origen_lng']) ? (float) $cfg['origen_lng'] : null,
                'base'   => isset($cfg['movilidad_base']) ? (float) $cfg['movilidad_base'] : null,
                'porKm'  => isset($cfg['movilidad_km']) ? (float) $cfg['movilidad_km'] : null,
                'gratisKm'     => isset($cfg['movilidad_gratis_km']) ? (float) $cfg['movilidad_gratis_km'] : null,
                'gratisSillas' => isset($cfg['movilidad_gratis_sillas']) ? (int) $cfg['movilidad_gratis_sillas'] : null,
            ],
            'pedidos'        => $pedidos,
        ];
    }

    public function guardar(mixed $valor): void
    {
        if (!is_array($valor)) {
            return;
        }
        $usuario = Auth::usuarioId();

        if (array_key_exists('stock', $valor)) {
            $stock = max(0, min(10000, self::ent($valor['stock'])));
            $precio = self::num($valor['precioSugerido'] ?? 0);
            Database::query(
                'INSERT INTO alquiler_sillas_config (id, sillas_propias, precio_sugerido) VALUES (1, ?, ?)
                 ON DUPLICATE KEY UPDATE sillas_propias = VALUES(sillas_propias),
                                         precio_sugerido = VALUES(precio_sugerido)',
                [$stock, $precio > 0 ? $precio : null]
            );
        }

        // Solo cuando se manda: guardar un pedido no toca estos ajustes.
        if (is_array($valor['movilidad'] ?? null)) {
            $m = $valor['movilidad'];
            $punto = is_numeric($m['lat'] ?? null) && is_numeric($m['lng'] ?? null);
            $base = self::num($m['base'] ?? 0);
            $km = self::num($m['porKm'] ?? 0);
            $gKm = self::num($m['gratisKm'] ?? 0);
            $gSi = self::ent($m['gratisSillas'] ?? 0);
            Database::query(
                'UPDATE alquiler_sillas_config SET origen_texto = ?, origen_lat = ?, origen_lng = ?,
                        movilidad_base = ?, movilidad_km = ?,
                        movilidad_gratis_km = ?, movilidad_gratis_sillas = ? WHERE id = 1',
                [self::nz(mb_substr(self::txt($m['origen'] ?? ''), 0, 500)),
                 $punto ? (float) $m['lat'] : null, $punto ? (float) $m['lng'] : null,
                 $base > 0 ? $base : null, $km > 0 ? $km : null,
                 $gKm > 0 ? min($gKm, 999) : null, $gSi > 0 ? min($gSi, 60000) : null]
            );
        }

        $lista = is_array($valor['pedidos'] ?? null) ? $valor['pedidos'] : null;
        if ($lista === null) {
            // Solo se cambió la cantidad de sillas: los pedidos no se tocan.
            $this->subirVersion();
            return;
        }

        $uids = [];
        $bajaPedida = false;
        foreach ($lista as $item) {
            if (!is_array($item)) {
                continue;
            }
            // Borrar el último pedido manda {id, _baja}: una lista vacía la
            // frena noVaciarTodo(), y con razón.
            if (!empty($item['_baja'])) {
                $bajaPedida = true;
                continue;
            }
            $nombre = self::txt($item['nombre'] ?? '');
            $entrega = self::fecha($item['fechaEntrega'] ?? null);
            $cantidad = self::ent($item['cantidad'] ?? 0);
            if ($nombre === '' || $entrega === null || $cantidad <= 0) {
                continue;
            }
            $recojo = self::fecha($item['fechaRecojo'] ?? null) ?? $entrega;
            if ($recojo < $entrega) {
                $recojo = $entrega;
            }
            $uid = self::txt($item['id'] ?? '') ?: self::nuevoUid();
            $uids[] = $uid;
            $estado = self::enum($item['estado'] ?? null, self::ESTADOS, 'Proforma');

            Database::query(
                'INSERT INTO alquiler_sillas
                    (uid, documento, nombre, telefono, correo, distrito, direccion, ubicacion,
                     cantidad, precio_unitario, entrega, costo_movilidad,
                     fecha_entrega, hora_entrega, fecha_recojo, hora_recojo,
                     estado, motivo_cancelacion, observacion, creado_por)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                    documento=VALUES(documento), nombre=VALUES(nombre), telefono=VALUES(telefono),
                    correo=VALUES(correo), distrito=VALUES(distrito), direccion=VALUES(direccion),
                    ubicacion=VALUES(ubicacion), cantidad=VALUES(cantidad),
                    precio_unitario=VALUES(precio_unitario), entrega=VALUES(entrega),
                    costo_movilidad=VALUES(costo_movilidad), fecha_entrega=VALUES(fecha_entrega),
                    hora_entrega=VALUES(hora_entrega), fecha_recojo=VALUES(fecha_recojo),
                    hora_recojo=VALUES(hora_recojo), estado=VALUES(estado),
                    motivo_cancelacion=VALUES(motivo_cancelacion), observacion=VALUES(observacion),
                    eliminado_en=NULL',
                [
                    $uid,
                    self::nz(preg_replace('/\D/', '', (string) ($item['documento'] ?? ''))),
                    mb_substr($nombre, 0, 200),
                    self::nz(mb_substr(self::txt($item['telefono'] ?? ''), 0, 30)),
                    self::nz(mb_substr(self::txt($item['correo'] ?? ''), 0, 150)),
                    mb_substr(self::txt($item['distrito'] ?? '') ?: self::DISTRITO, 0, 100),
                    self::nz(mb_substr(self::txt($item['direccion'] ?? ''), 0, 300)),
                    self::nz(mb_substr(self::txt($item['ubicacion'] ?? ''), 0, 500)),
                    min($cantidad, 65000),
                    max(0, self::num($item['precioUnitario'] ?? 0)),
                    self::enum($item['entrega'] ?? null, self::ENTREGAS, 'Llevamos'),
                    max(0, self::num($item['costoMovilidad'] ?? 0)),
                    $entrega,
                    self::hora($item['horaEntrega'] ?? null),
                    $recojo,
                    self::hora($item['horaRecojo'] ?? null),
                    $estado,
                    $estado === 'Cancelado' ? self::nz(mb_substr(self::txt($item['motivoCancelacion'] ?? ''), 0, 300)) : null,
                    self::nz(mb_substr(self::txt($item['observacion'] ?? ''), 0, 500)),
                    $usuario,
                ]
            );
            $fila = Database::uno('SELECT id, codigo, fecha_entrega FROM alquiler_sillas WHERE uid = ?', [$uid]);
            $pedidoId = (int) $fila['id'];

            // El número de la proforma se da una vez y no cambia: es el que
            // el cliente tiene en su WhatsApp. Lleva el año del pedido.
            if ($fila['codigo'] === null) {
                $anio = substr((string) $fila['fecha_entrega'], 0, 4);
                Database::query(
                    'UPDATE alquiler_sillas SET codigo = ? WHERE id = ? AND codigo IS NULL',
                    [Correlativos::formateado('proforma_sillas', 'AS', $anio), $pedidoId]
                );
            }

            $this->guardarPagos($pedidoId, is_array($item['pagos'] ?? null) ? $item['pagos'] : [], $usuario);
        }

        if (!$bajaPedida) {
            self::noVaciarTodo('pedidos de sillas', $uids, (int) Database::valor(
                'SELECT COUNT(*) FROM alquiler_sillas WHERE eliminado_en IS NULL'
            ));
        }
        $sql = 'UPDATE alquiler_sillas SET eliminado_en = NOW() WHERE eliminado_en IS NULL';
        $par = [];
        if ($uids !== []) {
            $sql .= ' AND uid NOT IN (' . implode(',', array_fill(0, count($uids), '?')) . ')';
            $par = $uids;
        }
        Database::query($sql, $par);
        $this->subirVersion();
    }

    /** Los pagos de un pedido: se agregan, se corrigen o se anulan. */
    private function guardarPagos(int $pedidoId, array $pagos, ?int $usuario): void
    {
        $vivos = [];
        foreach ($pagos as $p) {
            if (!is_array($p)) {
                continue;
            }
            $monto = round(self::num($p['monto'] ?? 0), 2);
            $fecha = self::fecha($p['fecha'] ?? null);
            if ($monto <= 0 || $fecha === null) {
                continue;
            }
            $uid = self::txt($p['id'] ?? '') ?: self::nuevoUid();
            $vivos[] = $uid;

            $archivo = Archivos::resolver($p['comprobante'] ?? null, $usuario);
            Database::query(
                'INSERT INTO alquiler_sillas_pagos (uid, pedido_id, fecha, monto, medio, operacion, comprobante_archivo_id)
                 VALUES (?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE fecha=VALUES(fecha), monto=VALUES(monto), medio=VALUES(medio),
                    operacion=VALUES(operacion),
                    comprobante_archivo_id=VALUES(comprobante_archivo_id), eliminado_en=NULL',
                [$uid, $pedidoId, $fecha, $monto, self::nz(mb_substr(self::txt($p['medio'] ?? ''), 0, 30)),
                 self::nz(mb_substr(self::txt($p['operacion'] ?? ''), 0, 60)), $archivo]
            );
            // El recibo se numera DESPUÉS de guardar el pago (si fallara el
            // INSERT el número quedaría gastado) y solo si todavía no tiene:
            // el panel reenvía todos los pagos en cada guardado, y sin esto
            // el mismo pago estrenaría recibo cada vez. El año es el del pago.
            $tiene = Database::valor('SELECT numero_recibo FROM alquiler_sillas_pagos WHERE uid = ?', [$uid]);
            if ($tiene === null) {
                try {
                    Database::query(
                        'UPDATE alquiler_sillas_pagos SET numero_recibo = ? WHERE uid = ? AND numero_recibo IS NULL',
                        [Correlativos::formateado('recibo', 'R', substr($fecha, 0, 4)), $uid]
                    );
                } catch (\Throwable $e) {
                    // Sin número el pago sigue registrado: perderlo por no poder
                    // numerarlo sería mucho peor que un recibo sin folio.
                    error_log('[sillas] no se pudo numerar el recibo: ' . $e->getMessage());
                }
            }
        }

        $sql = 'UPDATE alquiler_sillas_pagos SET eliminado_en = NOW() WHERE pedido_id = ? AND eliminado_en IS NULL';
        $par = [$pedidoId];
        if ($vivos !== []) {
            $sql .= ' AND uid NOT IN (' . implode(',', array_fill(0, count($vivos), '?')) . ')';
            $par = array_merge($par, $vivos);
        }
        Database::query($sql, $par);
    }
}
