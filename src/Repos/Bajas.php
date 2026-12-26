<?php

declare(strict_types=1);

namespace Centro\Repos;

use Centro\Auth;
use Centro\Database;

/**
 * Eliminar se pide, y el administrador resuelve.
 *
 * El botón Eliminar borraba y ahí terminaba la historia. Con una sola
 * persona en el panel eso da igual; con una psicóloga y una
 * recepcionista deja de dar igual, y no por desconfianza: una cita
 * borrada por error no avisa de nada, y la que se da cuenta es la
 * paciente que llega y no está agendada.
 *
 * Quien no tiene `bajas.ejecutar` pide la baja: la fila se marca
 * eliminada —le desaparece de su pantalla, porque si siguiera viéndola
 * pensaría que no se hizo y volvería a apretar— y queda una solicitud
 * en la bandeja del administrador, que es quien va a llamarlo para
 * preguntarle qué pasó. Él confirma o la devuelve.
 *
 * Nada se pierde en el camino: la baja es lógica y devolver es quitarle
 * la fecha de borrado. Un borrado físico haría de cada error un daño
 * definitivo y volvería esta bandeja un trámite inútil.
 */
final class Bajas
{
    /**
     * Las colecciones de las que se puede pedir baja: su tabla y la
     * columna con que esa tabla da de baja.
     *
     * La lista es blanca a propósito. El nombre de la tabla llega desde
     * el panel, y con una lista negra —o sin lista— bastaría con mandar
     * otro nombre para que el UPDATE cayera donde no debe. Acá el panel
     * elige de entre estas y nada más, y tanto la tabla como la columna
     * salen de este arreglo y nunca del pedido.
     *
     * La columna NO se llama igual en todas, y suponerlo costó una
     * vuelta: las citas y los talleres se dan de baja con
     * `eliminado_en`, mientras que los pagos y los gastos se **anulan**
     * (`anulado_en`), que en Finanzas es la palabra correcta — un pago
     * anulado sigue siendo un hecho que ocurrió y se registró mal.
     *
     * `patients` queda fuera a propósito. Un paciente no tiene columna
     * de baja propia: cuelga de `personas`, y esa misma fila puede ser
     * además el apoderado de otro paciente o la ficha de un
     * profesional. Darlo de baja desde acá arrastraría su historia
     * clínica y de paso a quien no se quiso tocar, y eso no es algo que
     * deba poder pedirse con un botón.
     *
     * @var array<string, array{tabla:string, columna:string}>
     */
    private const TABLAS = [
        'appointments' => ['tabla' => 'citas',    'columna' => 'eliminado_en'],
        'payments'     => ['tabla' => 'pagos',    'columna' => 'anulado_en'],
        'expenses'     => ['tabla' => 'gastos',   'columna' => 'anulado_en'],
        'talleres'     => ['tabla' => 'talleres', 'columna' => 'eliminado_en'],
    ];

    /**
     * ¿Esta sesión borra directo, o tiene que pedirlo?
     *
     * Sin acceso con clave —el panel abierto, como lo usa Luis hoy— la
     * respuesta es que sí borra directo: no hay administrador a quien
     * pedirle nada, y mandar la solicitud a una bandeja que nadie va a
     * mirar sería esconder el dato sin que nadie lo decida. Es el mismo
     * criterio de `Auth::veTodoElCentro()`.
     */
    public static function puedeEjecutar(): bool
    {
        if (Auth::usuarioId() === null) {
            return true;
        }
        return Auth::puede('bajas.ejecutar');
    }

    /**
     * Pide la baja de una fila: la marca eliminada y deja la solicitud.
     *
     * Las dos cosas van en una transacción. Si se marcara eliminada y
     * fallara la solicitud, la fila desaparecería de todas las pantallas
     * sin que nadie supiera que hay que revisarla: un dato escondido sin
     * dueño, que es peor que un borrado a la vista.
     *
     * @return array{ok:bool, error?:string, uid?:string}
     */
    public static function pedir(string $coleccion, string $filaUid, string $rotulo, string $motivo): array
    {
        $donde = self::TABLAS[$coleccion] ?? null;
        if ($donde === null) {
            return ['ok' => false, 'error' => 'No se puede pedir la baja de eso.'];
        }
        $tabla = $donde['tabla'];
        $col   = $donde['columna'];
        $filaUid = trim($filaUid);
        $rotulo  = trim($rotulo);
        if ($filaUid === '' || $rotulo === '') {
            return ['ok' => false, 'error' => 'Falta decir qué se quiere dar de baja.'];
        }

        // Las citas de otras le llegan como hora ocupada, con su
        // identificador: sin esto podría sacar de la agenda una ajena.
        if (!Auth::veTodoElCentro()) {
            $suya = match ($coleccion) {
                'appointments' => Auth::puede('citas.editar') && Database::valor(
                    'SELECT 1 FROM citas WHERE uid = ? AND profesional_id = ?', [$filaUid, Auth::personaId() ?? -1]) !== null,
                'payments'     => Auth::puede('pagos.registrar|pagos.propios') && Database::valor(
                    'SELECT 1 FROM pagos pg JOIN pacientes pa ON pa.persona_id = pg.paciente_id
                      WHERE pg.uid = ? AND pa.profesional_id = ?', [$filaUid, Auth::personaId() ?? -1]) !== null,
                'talleres'     => Auth::puede('talleres.editar'),
                default        => Auth::puede('config.editar'),
            };
            if (!$suya) {
                return ['ok' => false, 'error' => 'Eso no es tuyo: si hay que darlo de baja, avísale a administración.'];
            }
        }

        // Sin motivo no se pide. El administrador va a llamar al
        // profesional, y «quiere borrar algo» no es una conversación:
        // tiene que poder leer por qué antes de marcar el número.
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 4) {
            return ['ok' => false, 'error' => 'Escribe por qué se da de baja: el administrador lo va a leer antes de llamarte.'];
        }

        $vive = Database::valor(
            "SELECT uid FROM `$tabla` WHERE uid = ? AND `$col` IS NULL",
            [$filaUid]
        );
        if ($vive === null) {
            return ['ok' => false, 'error' => 'Eso ya no está o ya fue dado de baja.'];
        }

        $uid = bin2hex(random_bytes(16));
        try {
            Database::transaccion(static function () use ($tabla, $col, $filaUid, $uid, $coleccion, $rotulo, $motivo): void {
                Database::query(
                    "UPDATE `$tabla` SET `$col` = NOW() WHERE uid = ? AND `$col` IS NULL",
                    [$filaUid]
                );
                Database::query(
                    'INSERT INTO solicitudes_baja (uid, coleccion, fila_uid, rotulo, motivo, pedida_por)
                          VALUES (?, ?, ?, ?, ?, ?)',
                    [$uid, $coleccion, $filaUid, mb_substr($rotulo, 0, 255), $motivo, Auth::usuarioId()]
                );
            });
        } catch (\Throwable $e) {
            // 1062 es el candado de duplicados: ya hay una pendiente de
            // lo mismo. No es un error del sistema, es que alguien ya lo
            // pidió, y eso se dice con esas palabras.
            if (str_contains($e->getMessage(), '1062')) {
                return ['ok' => false, 'error' => 'Ya hay una solicitud pendiente de eso, esperando al administrador.'];
            }
            return ['ok' => false, 'error' => 'No se pudo registrar la solicitud.'];
        }

        Auth::auditar('BAJA_PEDIDA', Auth::usuarioId(), [
            'coleccion' => $coleccion, 'fila' => $filaUid, 'rotulo' => $rotulo,
        ], 'solicitudes_baja');

        return ['ok' => true, 'uid' => $uid];
    }

    /**
     * La bandeja del administrador.
     *
     * Trae el **teléfono** de quien la pidió, no solo su nombre: esta
     * bandeja se resuelve llamando al profesional, y tener que buscar su
     * número en otra pestaña es justo lo que hace que no se use.
     *
     * @return list<array<string,mixed>>
     */
    public static function pendientes(): array
    {
        if (!Auth::puede('bajas.ejecutar') && Auth::usuarioId() !== null) {
            return [];
        }
        $filas = Database::todos(
            "SELECT s.uid, s.coleccion, s.fila_uid AS filaUid, s.rotulo, s.motivo,
                    s.pedida_en AS pedidaEn,
                    u.nombre_completo AS quien,
                    p.telefono AS telefono
               FROM solicitudes_baja s
               LEFT JOIN usuarios u ON u.id = s.pedida_por
               LEFT JOIN personas p ON p.id = u.persona_id
              WHERE s.estado = 'pendiente'
              ORDER BY s.pedida_en"
        );
        return array_map(static function (array $f): array {
            $f['quien'] = $f['quien'] ?? 'alguien que ya no tiene cuenta';
            return $f;
        }, $filas);
    }

    /**
     * El administrador resuelve: confirma la baja o devuelve la fila.
     *
     * Confirmar no hace nada en la tabla de origen —ya está marcada
     * eliminada desde que se pidió—: solo cierra la solicitud. Devolver
     * le quita la fecha de borrado y la fila vuelve a aparecer donde
     * estaba.
     *
     * @return array{ok:bool, error?:string, hecho?:string}
     */
    public static function resolver(string $uid, bool $confirmar, string $nota): array
    {
        if (!self::puedeEjecutar()) {
            return ['ok' => false, 'error' => 'Esto lo resuelve el administrador.'];
        }

        $s = Database::uno(
            "SELECT coleccion, fila_uid, rotulo FROM solicitudes_baja
              WHERE uid = ? AND estado = 'pendiente'",
            [$uid]
        );
        if ($s === null) {
            return ['ok' => false, 'error' => 'Esa solicitud ya fue resuelta.'];
        }
        $donde = self::TABLAS[$s['coleccion']] ?? null;
        if ($donde === null) {
            return ['ok' => false, 'error' => 'No reconozco de qué es esa solicitud.'];
        }
        $tabla = $donde['tabla'];
        $col   = $donde['columna'];

        $estado = $confirmar ? 'ejecutada' : 'devuelta';
        Database::transaccion(static function () use ($confirmar, $tabla, $col, $s, $estado, $nota, $uid): void {
            if (!$confirmar) {
                Database::query(
                    "UPDATE `$tabla` SET `$col` = NULL WHERE uid = ?",
                    [$s['fila_uid']]
                );
            }
            Database::query(
                'UPDATE solicitudes_baja
                    SET estado = ?, resuelta_por = ?, resuelta_en = NOW(), nota_respuesta = ?
                  WHERE uid = ?',
                [$estado, Auth::usuarioId(), trim($nota) === '' ? null : trim($nota), $uid]
            );
        });

        Auth::auditar($confirmar ? 'BAJA_CONFIRMADA' : 'BAJA_DEVUELTA', Auth::usuarioId(), [
            'coleccion' => $s['coleccion'], 'fila' => $s['fila_uid'], 'rotulo' => $s['rotulo'],
        ], 'solicitudes_baja');

        return ['ok' => true, 'hecho' => $estado];
    }
}
