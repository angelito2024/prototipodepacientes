<?php
declare(strict_types=1);

namespace Centro\Repos;

use Centro\Auth;
use Centro\Database;
use Centro\Repositorio;

/** Colección 'expenses'. */
final class Gastos extends Repositorio
{
    public function clave(): string
    {
        return 'expenses';
    }

    public function leer(): array
    {
        $pagos = $this->pagosPorGasto();
        $salida = [];
        foreach (Database::todos(
            'SELECT g.uid, g.nombre, g.monto, g.fecha_pago, g.es_recurrente, g.liquidacion_uid,
                    g.dia_vencimiento,
                    c.nombre AS categoria
               FROM gastos g
               LEFT JOIN categorias_gasto c ON c.id = g.categoria_id
              WHERE g.anulado_en IS NULL
              ORDER BY g.fecha_pago, g.id'
        ) as $f) {
            $salida[] = [
                'id'          => (string) $f['uid'],
                'name'        => (string) $f['nombre'],
                'amount'      => (float) $f['monto'],
                'category'    => (string) ($f['categoria'] ?? 'Otro'),
                'paymentDate' => (string) $f['fecha_pago'],
                'recurring'   => (int) $f['es_recurrente'] === 1,
                // De qué pago a profesional salió este gasto. Sin esto,
                // deshacer el pago dejaba el gasto suelto para siempre.
                'liquidacionId' => (string) ($f['liquidacion_uid'] ?? ''),
                // El día del mes en que toca pagarlo. Solo tiene sentido
                // en los fijos: un gasto suelto se paga una vez y ya.
                'dueDay'      => $f['dia_vencimiento'] === null
                                    ? null
                                    : (int) $f['dia_vencimiento'],
                'pagos'       => $pagos[(string) $f['uid']] ?? [],
            ];
        }
        return $salida;
    }

    public function guardar(mixed $valor): void
    {
        if (!is_array($valor)) {
            return;
        }
        $categorias = $this->categorias();
        $usuarioId  = Auth::usuarioId();
        $uids = [];

        foreach ($valor as $item) {
            if (!is_array($item) || self::nz($item['name'] ?? null) === null) {
                continue;
            }
            $monto = self::num($item['amount'] ?? 0);
            if ($monto <= 0) {          // chk_gasto_monto
                continue;
            }
            $uid = self::txt($item['id'] ?? '') ?: self::nuevoUid();
            $uids[] = $uid;

            $fecha = self::fecha($item['paymentDate'] ?? null) ?? date('Y-m-d');
            $cat   = self::txt($item['category'] ?? 'Otro');

            Database::query(
                'INSERT INTO gastos
                    (uid, nombre, categoria_id, monto, fecha_pago, periodo,
                     es_recurrente, registrado_por, liquidacion_uid,
                     dia_vencimiento, anulado_en)
                 VALUES (?,?,?,?,?,?,?,?,?,?,NULL)
                 ON DUPLICATE KEY UPDATE
                    nombre=VALUES(nombre), categoria_id=VALUES(categoria_id),
                    monto=VALUES(monto), fecha_pago=VALUES(fecha_pago),
                    periodo=VALUES(periodo), es_recurrente=VALUES(es_recurrente),
                    liquidacion_uid=VALUES(liquidacion_uid),
                    dia_vencimiento=VALUES(dia_vencimiento),
                    anulado_en=NULL',
                [
                    $uid,
                    self::txt($item['name']),
                    $categorias[$cat] ?? $this->crearCategoria($cat),
                    $monto,
                    $fecha,
                    substr($fecha, 0, 7),
                    self::bool($item['recurring'] ?? false),
                    $usuarioId,
                    self::nz($item['liquidacionId'] ?? null),
                    self::diaDelMes($item['dueDay'] ?? null),
                ]
            );
        }

        // El mismo freno que Citas, Talleres y Personas: si llega la lista
        // vacía y en la base hay gastos vivos, eso no es «los borré todos»,
        // es que el panel no pudo leer. Anularlos dejaría el margen de
        // todos los meses en falso y nadie lo notaría hasta cuadrar caja.
        $vivos = (int) Database::valor('SELECT COUNT(*) FROM gastos WHERE anulado_en IS NULL');
        self::noVaciarTodo('gastos', $uids, $vivos);

        $sql = 'UPDATE gastos SET anulado_en = NOW() WHERE anulado_en IS NULL';
        $par = [];
        if ($uids !== []) {
            $sql .= ' AND (uid IS NULL OR uid NOT IN (' . implode(',', array_fill(0, count($uids), '?')) . '))';
            $par = $uids;
        }
        Database::query($sql, $par);
        $this->subirVersion();
    }

    /**
     * Lo pagado de cada gasto, mes por mes.
     *
     * De una sola consulta y no una por gasto: son pocas filas y
     * consultar dentro del bucle multiplica los viajes a la base sin
     * ganar nada.
     *
     * @return array<string,list<array>>
     */
    private function pagosPorGasto(): array
    {
        $mapa = [];
        foreach (Database::todos(
            'SELECT gasto_uid, periodo, fecha_pago, monto, nota
               FROM gasto_pagos ORDER BY periodo'
        ) as $p) {
            $mapa[(string) $p['gasto_uid']][] = [
                'periodo' => (string) $p['periodo'],
                'fecha'   => (string) $p['fecha_pago'],
                'monto'   => (float) $p['monto'],
                'nota'    => (string) ($p['nota'] ?? ''),
            ];
        }
        return $mapa;
    }

    /**
     * Deja constancia de que un gasto fijo se pagó en un mes.
     *
     * La clave única (gasto_uid, periodo) impide pagar dos veces el
     * mismo mes; esto lo traduce a un mensaje que una persona pueda
     * leer, en vez de dejar salir el error de MySQL.
     *
     * @return array{ok:bool,error?:string}
     */
    public static function pagarMes(
        string $gastoUid, string $periodo, string $fecha, float $monto, string $nota = ''
    ): array {
        if (!preg_match('/^\d{4}-\d{2}$/', $periodo)) {
            return ['ok' => false, 'error' => 'El mes no es válido.'];
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
            return ['ok' => false, 'error' => 'La fecha del pago no es válida.'];
        }
        if ($monto <= 0) {
            return ['ok' => false, 'error' => 'El monto tiene que ser mayor que cero.'];
        }
        $vivo = Database::valor(
            'SELECT uid FROM gastos WHERE uid = ? AND anulado_en IS NULL', [$gastoUid]
        );
        if ($vivo === null) {
            return ['ok' => false, 'error' => 'Ese gasto ya no existe.'];
        }
        $ya = Database::valor(
            'SELECT fecha_pago FROM gasto_pagos WHERE gasto_uid = ? AND periodo = ?',
            [$gastoUid, $periodo]
        );
        if ($ya !== null) {
            return ['ok' => false,
                    'error' => 'Ese mes ya figura pagado el ' . $ya . '.'];
        }
        Database::query(
            'INSERT INTO gasto_pagos (gasto_uid, periodo, fecha_pago, monto, nota, registrado_por)
             VALUES (?,?,?,?,?,?)',
            [$gastoUid, $periodo, $fecha, $monto, $nota !== '' ? $nota : null, Auth::usuarioId()]
        );
        return ['ok' => true];
    }

    /** Se registró por error: se borra ese mes y vuelve a quedar pendiente. */
    public static function deshacerMes(string $gastoUid, string $periodo): array
    {
        $hay = Database::valor(
            'SELECT id FROM gasto_pagos WHERE gasto_uid = ? AND periodo = ?',
            [$gastoUid, $periodo]
        );
        if ($hay === null) {
            return ['ok' => false, 'error' => 'Ese mes no figura pagado.'];
        }
        Database::query(
            'DELETE FROM gasto_pagos WHERE gasto_uid = ? AND periodo = ?',
            [$gastoUid, $periodo]
        );
        return ['ok' => true];
    }

    /** El día del mes, o nada. Fuera de 1..31 no es un día. */
    private static function diaDelMes($v): ?int
    {
        if ($v === null || $v === '') { return null; }
        $n = (int) $v;
        return ($n >= 1 && $n <= 31) ? $n : null;
    }

    private function categorias(): array
    {
        $mapa = [];
        foreach (Database::todos('SELECT id, nombre FROM categorias_gasto') as $c) {
            $mapa[(string) $c['nombre']] = (int) $c['id'];
        }
        return $mapa;
    }

    /** Categoría nueva escrita por el usuario: se agrega al catálogo. */
    private function crearCategoria(string $nombre): ?int
    {
        if ($nombre === '') {
            return null;
        }
        Database::query(
            'INSERT INTO categorias_gasto (nombre) VALUES (?)
             ON DUPLICATE KEY UPDATE activo = 1',
            [mb_substr($nombre, 0, 80)]
        );
        $id = Database::valor('SELECT id FROM categorias_gasto WHERE nombre = ?', [mb_substr($nombre, 0, 80)]);
        return $id === null ? null : (int) $id;
    }
}
