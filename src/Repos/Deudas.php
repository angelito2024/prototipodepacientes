<?php
declare(strict_types=1);

namespace Centro\Repos;

use Centro\Auth;
use Centro\Database;
use RuntimeException;

/**
 * Quién debe, y el código para atenderlo igual. Ver db/42.
 *
 * La deuda NO se calcula acá: la calcula `patientBalance()` en el panel de
 * quien ve los pagos, que es la única cuenta que el centro da por buena.
 * Este repositorio guarda ese resultado y se lo muestra a la profesional,
 * que no ve los pagos y no tendría con qué calcularlo.
 */
final class Deudas
{
    private const INTENTOS = 5;          // por usuario, cada 15 minutos

    /**
     * Reemplaza la foto entera. El que publica ve a todos los pacientes,
     * así que lo que no viene en la lista ya no debe nada.
     *
     * @param list<array{id:string, deuda:float|int|string, saldo:float|int|string}> $lista
     */
    public static function publicar(array $lista, ?array $citasPagadas = null): int
    {
        /* La psicóloga que cobra a sus pacientes también publica, pero solo lo
           de ELLOS: tiene todos sus pagos, así que su cuenta es tan buena como
           la de administración para esos pacientes. Sin esto, al cobrarle el
           saldo el servidor seguiría con la deuda vieja y le pediría código
           para atender a alguien que ya pagó. Lo de los demás no se toca. */
        $todo = Auth::veTodoElCentro();
        if (!$todo && !Auth::puede('pagos.propios')) {
            throw new RuntimeException('Solo quien ve todo el centro puede publicar las deudas.');
        }
        $mios = null;
        if (!$todo) {
            $mios = array_flip(array_map('intval', array_column(Database::todos(
                'SELECT persona_id FROM pacientes WHERE profesional_id = ?', [Auth::personaId() ?? -1]), 'persona_id')));
        }
        $mapa = \Centro\Repositorio::mapaPersonas('pacientes');
        $n = 0;
        Database::transaccion(static function () use ($lista, $mapa, &$n, $citasPagadas, $mios): void {
            $soloMios = $mios === null ? '' : ' AND paciente_id IN (SELECT persona_id FROM pacientes WHERE profesional_id = ' . (int) (Auth::personaId() ?? -1) . ')';
            // Qué citas están pagadas (db/47): solo sí o no, para que la
            // profesional las vea en verde o en rojo. Null = un panel viejo
            // que no lo manda; entonces no se toca lo publicado.
            if ($citasPagadas !== null) {
                Database::query($mios === null ? 'DELETE FROM cita_pagada'
                    : 'DELETE FROM cita_pagada WHERE cita_id IN (SELECT id FROM citas WHERE 1=1' . $soloMios . ')');
                $uids = array_values(array_unique(array_filter(array_map('strval', $citasPagadas))));
                foreach (array_chunk($uids, 200) as $tanda) {
                    $marcas = implode(',', array_fill(0, count($tanda), '?'));
                    Database::query(
                        "INSERT IGNORE INTO cita_pagada (cita_id)
                         SELECT id FROM citas WHERE uid IN ($marcas) AND eliminado_en IS NULL$soloMios",
                        $tanda
                    );
                }
            }
            Database::query($mios === null ? 'DELETE FROM paciente_deuda'
                : 'DELETE FROM paciente_deuda WHERE persona_id IN (SELECT persona_id FROM pacientes WHERE profesional_id = ?)',
                $mios === null ? [] : [Auth::personaId() ?? -1]);
            foreach ($lista as $f) {
                $pid = $mapa[(string) ($f['id'] ?? '')] ?? null;
                $deuda = round((float) ($f['deuda'] ?? 0), 2);
                $saldo = round((float) ($f['saldo'] ?? 0), 2);
                if ($pid === null || ($deuda <= 0 && $saldo <= 0) || ($mios !== null && !isset($mios[$pid]))) {
                    continue;
                }
                Database::query(
                    'INSERT INTO paciente_deuda (persona_id, deuda, saldo, calculado_por)
                     VALUES (?, ?, ?, ?)',
                    [$pid, max(0, $deuda), max(0, $saldo), Auth::usuarioId()]
                );
                $n++;
            }
        });
        return $n;
    }

    /**
     * La deuda de los pacientes que esta persona puede ver. A la
     * profesional le llegan solo los suyos, y solo la DEUDA: el saldo del
     * paquete es dinero del centro y no le hace falta para atender.
     */
    public static function visibles(): array
    {
        $veTodo = Auth::veTodoElCentro();
        $filas = Database::todos(
            'SELECT p.uid, d.deuda, d.saldo, d.calculado_en
               FROM paciente_deuda d
               JOIN personas p   ON p.id = d.persona_id
               JOIN pacientes pa ON pa.persona_id = d.persona_id
              WHERE p.eliminado_en IS NULL AND (? = 1 OR pa.profesional_id = ?)',
            [$veTodo ? 1 : 0, Auth::personaId() ?? -1]
        );
        $out = [];
        foreach ($filas as $f) {
            $out[(string) $f['uid']] = ['deuda' => (float) $f['deuda'],
                'calculadoEn' => (string) $f['calculado_en']]
                + ($veTodo ? ['saldo' => (float) $f['saldo']] : []);
        }
        // Las citas pagadas que esta persona puede ver: la profesional, las
        // suyas. Solo el uid: verde o rojo, nunca el monto.
        $pagadas = array_map(static fn(array $f): string => (string) $f['uid'], Database::todos(
            'SELECT c.uid FROM cita_pagada cp JOIN citas c ON c.id = cp.cita_id
              WHERE c.eliminado_en IS NULL AND (? = 1 OR c.profesional_id = ?)',
            [$veTodo ? 1 : 0, Auth::personaId() ?? -1]
        ));
        return [
            'deudas'       => $out,
            'citasPagadas' => $pagadas,
            'calculadoEn'  => Database::valor('SELECT MAX(calculado_en) FROM paciente_deuda'),
        ];
    }

    /** Administración genera el código. Vale hoy, una vez, para ese paciente. */
    public static function autorizar(string $pacienteUid, string $motivo): array
    {
        $p = Database::uno(
            'SELECT p.id, p.nombre_completo, d.deuda
               FROM personas p JOIN pacientes pa ON pa.persona_id = p.id
               LEFT JOIN paciente_deuda d ON d.persona_id = p.id
              WHERE p.uid = ? AND p.eliminado_en IS NULL',
            [$pacienteUid]
        );
        if ($p === null) {
            throw new RuntimeException('Ese paciente ya no está en el sistema.');
        }
        $codigo = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Database::query(
            'INSERT INTO autorizacion_atencion (paciente_id, codigo_hash, deuda, motivo, creado_por, expira_en)
             VALUES (?, ?, ?, ?, ?, CONCAT(CURDATE(), " 23:59:59"))',
            [(int) $p['id'], self::hash((int) $p['id'], $codigo), $p['deuda'],
             mb_substr(trim($motivo), 0, 255) ?: null, Auth::usuarioId()]
        );
        Auth::auditar('AUTORIZAR_ATENCION_CON_DEUDA', Auth::usuarioId(),
            ['paciente' => $pacienteUid, 'deuda' => $p['deuda']], 'citas');
        return ['codigo' => $codigo, 'paciente' => (string) $p['nombre_completo']];
    }

    /** La profesional escribe el código; si sirve, queda atado a esa cita. */
    public static function usar(string $pacienteUid, string $codigo, string $citaUid): void
    {
        $yo = Auth::usuarioId();
        $fallidos = (int) Database::valor(
            "SELECT COUNT(*) FROM auditoria
              WHERE accion = 'CODIGO_ATENCION_FALLIDO' AND usuario_id <=> ?
                AND creado_en >= NOW() - INTERVAL 15 MINUTE",
            [$yo]
        );
        if ($fallidos >= self::INTENTOS) {
            throw new RuntimeException('Demasiados códigos equivocados. Espera 15 minutos y vuelve a intentarlo.');
        }
        $pid = Database::valor('SELECT id FROM personas WHERE uid = ?', [$pacienteUid]);
        $codigo = preg_replace('/\D/', '', $codigo) ?? '';
        $fila = $pid === null ? null : Database::uno(
            'SELECT id FROM autorizacion_atencion
              WHERE paciente_id = ? AND codigo_hash = ? AND usado_en IS NULL AND expira_en >= NOW()
              LIMIT 1',
            [(int) $pid, self::hash((int) $pid, $codigo)]
        );
        if ($fila === null) {
            Auth::auditar('CODIGO_ATENCION_FALLIDO', $yo, ['paciente' => $pacienteUid], 'citas');
            throw new RuntimeException(
                'Ese código no sirve: está mal escrito, ya se usó, es de otro paciente o venció. '
              . 'Pídele uno nuevo a administración.'
            );
        }
        Database::query(
            'UPDATE autorizacion_atencion SET usado_en = NOW(), usado_por = ?, cita_uid = ? WHERE id = ?',
            [$yo, $citaUid, (int) $fila['id']]
        );
        Auth::auditar('ATENCION_CON_DEUDA_AUTORIZADA', $yo,
            ['paciente' => $pacienteUid, 'cita' => $citaUid], 'citas');
    }

    /** Sal con el paciente: el mismo código de seis cifras no sirve para otro. */
    private static function hash(int $pacienteId, string $codigo): string
    {
        return hash('sha256', $pacienteId . ':' . $codigo);
    }
}
