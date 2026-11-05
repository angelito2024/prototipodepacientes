<?php
declare(strict_types=1);

namespace Centro;

/**
 * El surtidor de números que no se repiten.
 *
 * Códigos de atención (A-2026-00001), recibos de pago al profesional
 * (R-2026-00001) y, el día que hagan falta, las ventas: todos necesitan
 * lo mismo, un número por período que nadie más reciba.
 *
 * Vive aquí y no dentro de un repositorio porque lo usan varios. Estaba
 * metido en Citas, que es donde se necesitó primero; dejarlo ahí
 * obligaba a que el recibo de un pago pidiera su número a la clase de
 * las citas, que no tiene nada que ver.
 */
final class Correlativos
{
    /**
     * El siguiente número de una serie, sin que dos pedidos simultáneos
     * reciban el mismo.
     *
     * Un SELECT MAX + 1 se rompe apenas haya dos personas trabajando a la
     * vez —y eso es exactamente lo que viene con caja y admisión—. Este
     * INSERT ... ON DUPLICATE KEY UPDATE es una sola operación atómica:
     * MySQL serializa los pedidos por la clave de la fila y
     * LAST_INSERT_ID devuelve, a cada conexión, el valor que le tocó a
     * ella.
     */
    public static function siguiente(string $ambito, string $periodo): int
    {
        Database::query(
            'INSERT INTO correlativos (ambito, periodo, ultimo)
                  VALUES (?, ?, LAST_INSERT_ID(1))
             ON DUPLICATE KEY UPDATE ultimo = LAST_INSERT_ID(ultimo + 1)',
            [$ambito, $periodo]
        );
        return (int) Database::valor('SELECT LAST_INSERT_ID()');
    }

    /**
     * El número ya formateado, como se escribe en un papel.
     *
     * Una letra, el año y cinco dígitos: R-2026-00001. Se dicta por
     * teléfono sin deletrear y dos seguidos se parecen lo bastante como
     * para que se note si falta uno — que es justo lo que un
     * identificador interno como «4F2A9C» no permite.
     */
    public static function formateado(string $ambito, string $letra, string $periodo): string
    {
        return sprintf('%s-%s-%05d', $letra, $periodo, self::siguiente($ambito, $periodo));
    }
}
