<?php
declare(strict_types=1);

/**
 * Puerta del evaluado de una empresa para responder su prueba laboral.
 *
 *   GET  ?accion=abrir&t=<clave>    -> portada: de quién es el enlace y la prueba
 *   POST ?accion=enviar&t=<clave>   <- {datos, cuadros, preferencias, segundos}
 *
 * Se entra sin sesión: la clave del enlace (64 caracteres al azar) es la
 * llave. Ver src/Laborales.php.
 */

require __DIR__ . '/../src/autoload.php';

use Centro\Http;
use Centro\Laborales;
use Centro\Marca;

$accion = (string) ($_GET['accion'] ?? 'abrir');
$token  = (string) ($_GET['t'] ?? '');

try {
    $e = Laborales::porToken($token);
    if ($e === null) {
        Http::error('Este enlace no es válido. Pídele al centro uno nuevo.', 404);
    }
    $motivo = Laborales::motivoParaNoResponder($e);

    switch ($accion) {
        case 'abrir':
            if ($motivo !== null) {
                Http::json(['ok' => false, 'cerrada' => true, 'error' => $motivo,
                            'marca' => Marca::portada((int) $e['aperturas'] + 1)], 200);
            }
            Http::ok(Laborales::abrir($e));

        case 'enviar':
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            if ($motivo !== null) {
                Http::error($motivo, 409);
            }
            $bytes = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
            Laborales::enviar($e, Http::cuerpo(), $bytes);
            Http::ok();

        default:
            Http::error('Acción desconocida.', 404);
    }
} catch (\Centro\AvisoAlUsuario $x) {
    Http::error($x->getMessage(), 422);
} catch (Throwable $x) {
    error_log('[laboral] ' . $x->getMessage() . ' @ ' . $x->getFile() . ':' . $x->getLine());
    Http::error('No se pudo completar. Vuelve a intentarlo en un momento.', 500);
}
