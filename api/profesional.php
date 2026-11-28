<?php
declare(strict_types=1);

/**
 * La puerta por la que una profesional completa su propia ficha.
 *
 *   GET  ?accion=abrir&t=<clave>    -> su ficha como está hoy, si el enlace sirve
 *   POST ?accion=guardar&t=<clave>  -> guarda lo que corrigió y cierra el enlace
 *
 * Se entra sin sesión: la clave del enlace hace de llave. Quien la tenga
 * ve SOLO la ficha de esa profesional —nada de pacientes, agenda ni del
 * resto del equipo— y no puede tocar su nombre, su DNI, lo que se le paga
 * ni su acceso al sistema.
 */

require __DIR__ . '/../src/autoload.php';

use Centro\Database;
use Centro\Http;
use Centro\Repos\EnlacesProfesional;

$accion = (string) ($_GET['accion'] ?? 'abrir');
$token  = (string) ($_GET['t'] ?? '');

try {
    $e = EnlacesProfesional::porToken($token);
    if ($e === null) {
        // El mismo mensaje para clave mal formada y para clave inexistente.
        Http::error('Este enlace no es válido. Pídele al centro uno nuevo.', 404);
    }
    $id     = (int) $e['id'];
    $motivo = EnlacesProfesional::motivoParaNoAbrir($e);

    switch ($accion) {
        case 'abrir':
            EnlacesProfesional::anotarApertura($id);
            if ($motivo !== null) {
                Http::json(['ok' => false, 'cerrada' => true, 'error' => $motivo], 200);
            }
            Http::ok([
                'centro'  => (string) (Database::valor(
                    'SELECT COALESCE(NULLIF(nombre_comercial, ""), razon_social)
                       FROM centro_config WHERE id = 1'
                ) ?? 'Centro Psicológico'),
                'mensaje' => (string) ($e['mensaje'] ?? ''),
                'expira'  => $e['expira_en'],
                'ficha'   => EnlacesProfesional::ficha((int) $e['persona_id']),
            ]);

        case 'guardar':
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            if ($motivo !== null) {
                Http::error($motivo, 409);
            }
            try {
                $r = EnlacesProfesional::guardar($id, Http::cuerpo());
            } catch (RuntimeException $ex) {
                Http::error($ex->getMessage(), 400);
            }
            Http::ok(['nombre' => $r['nombre']]);

        default:
            Http::error('Acción desconocida.', 400);
    }
} catch (Throwable $ex) {
    error_log('profesional.php: ' . $ex->getMessage());
    Http::error('No se pudo completar la operación. Avísale al centro.', 500);
}
