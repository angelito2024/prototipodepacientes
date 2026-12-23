<?php
declare(strict_types=1);

namespace Centro\Repos;

use Centro\Auth;
use Centro\AvisoAlUsuario;
use Centro\Database;
use Centro\Repositorio;

/**
 * Lo que queda de un paciente que ya se eliminó.
 *
 * Eliminar a un paciente solo le quita la ficha de las listas: sus citas y
 * sus pagos siguen, y está bien, porque a una persona real se le atendió y
 * se le cobró. Con un registro de PRUEBA es al revés: la ficha desaparece
 * y sus pagos inventados siguen sumando en Finanzas sin nombre de nadie.
 *
 * Aquí se ven, con nombre, y se dan de baja si quien administra dice que
 * eran de prueba. Nada se borra de la base: se marca, como todo lo demás.
 */
final class RestosDeBaja
{
    private const SUYAS = 'FROM citas c WHERE c.paciente_id = %s AND c.eliminado_en IS NULL
        AND NOT EXISTS (SELECT 1 FROM cita_participantes cp JOIN personas o ON o.id = cp.paciente_id
                         WHERE cp.cita_id = c.id AND o.id <> c.paciente_id AND o.eliminado_en IS NULL)';

    public static function lista(): array
    {
        return array_map(static fn(array $f): array => [
            'id'     => (string) $f['uid'],
            'nombre' => (string) $f['nombre_completo'],
            'citas'  => (int) $f['citas'],
            'pagos'  => (int) $f['pagos'],
            'monto'  => (float) $f['monto'],
        ], Database::todos(
            'SELECT * FROM (
                SELECT p.uid, p.nombre_completo, p.eliminado_en,
                       (SELECT COUNT(*) ' . sprintf(self::SUYAS, 'p.id') . ') AS citas,
                       (SELECT COUNT(*) FROM pagos g WHERE g.paciente_id = p.id AND g.anulado_en IS NULL) AS pagos,
                       (SELECT COALESCE(SUM(g.monto), 0) FROM pagos g WHERE g.paciente_id = p.id AND g.anulado_en IS NULL) AS monto
                  FROM personas p JOIN pacientes pa ON pa.persona_id = p.id
                 WHERE p.eliminado_en IS NOT NULL) t
              WHERE t.citas > 0 OR t.pagos > 0
              ORDER BY t.eliminado_en DESC'
        ));
    }

    /** Da de baja las citas y los pagos de alguien que YA está eliminado. */
    public static function borrar(string $uid): array
    {
        $p = Database::uno(
            'SELECT p.id, p.nombre_completo FROM personas p JOIN pacientes pa ON pa.persona_id = p.id
              WHERE p.uid = ? AND p.eliminado_en IS NOT NULL',
            [$uid]
        );
        if ($p === null) {
            throw new AvisoAlUsuario('Ese paciente no está eliminado: primero elimínalo de la lista.');
        }
        $id = (int) $p['id'];
        return Database::transaccion(static function () use ($id, $p): array {
            $citas = array_map('intval', array_column(
                Database::todos('SELECT c.id ' . sprintf(self::SUYAS, '?'), [$id]), 'id'));
            foreach ($citas as $c) {
                Database::query('UPDATE citas SET eliminado_en = NOW() WHERE id = ?', [$c]);
            }
            $pagos = (int) Database::valor(
                'SELECT COUNT(*) FROM pagos WHERE paciente_id = ? AND anulado_en IS NULL', [$id]);
            Database::query(
                "UPDATE pagos SET anulado_en = NOW(), anulado_por = ?, motivo_anulacion = 'Registro de prueba'
                  WHERE paciente_id = ? AND anulado_en IS NULL",
                [Auth::usuarioId(), $id]
            );
            // Lo que seguiría saliendo como pendiente de alguien que no está.
            Database::query("UPDATE prueba_aplicacion SET estado = 'anulada'
                              WHERE paciente_id = ? AND estado IN ('pendiente','en_curso')", [$id]);
            Database::query('UPDATE material_entrega SET anulada_en = NOW()
                              WHERE paciente_id = ? AND anulada_en IS NULL', [$id]);
            Database::query("UPDATE planes_sugeridos SET estado = 'Descartado', resuelto_en = NOW(), nota_respuesta = 'Registro de prueba'
                              WHERE paciente_id = ? AND estado = 'Pendiente'", [$id]);
            // Otra pantalla abierta volvería a mandar esos pagos y los
            // reviviría: con la versión nueva, el servidor se lo rechaza.
            foreach (['appointments', 'payments', 'pruebaAplicaciones', 'materialEntregas'] as $clave) {
                Database::query(
                    'INSERT INTO coleccion_version (clave, version, actualizado_por) VALUES (?, 1, ?)
                     ON DUPLICATE KEY UPDATE version = version + 1, actualizado_por = VALUES(actualizado_por)',
                    [$clave, Auth::usuarioId()]
                );
            }
            Auth::auditar('PACIENTE_DE_PRUEBA_BORRADO', Auth::usuarioId(),
                ['paciente' => $p['nombre_completo'], 'citas' => count($citas), 'pagos' => $pagos], 'personas');
            return ['citas' => count($citas), 'pagos' => $pagos];
        });
    }
}
