<?php
declare(strict_types=1);

namespace Centro;

/**
 * Un «no» que tiene que leer la persona que está delante de la pantalla,
 * tal cual, con debug o sin él: «este paciente tiene una deuda pendiente»,
 * «ese DNI ya es paciente de otra profesional». No es un error interno.
 *
 * Se lanza desde dentro de un guardado y `api/index.php` la convierte en
 * un 409 con el mensaje. Como el guardado va en transacción, no queda
 * nada a medias.
 */
final class AvisoAlUsuario extends \RuntimeException
{
}
