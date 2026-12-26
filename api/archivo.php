<?php
declare(strict_types=1);

/**
 * Descarga de un adjunto por su uuid.
 *
 * Los archivos viven fuera de la raíz web y solo se sirven a través de este
 * endpoint: así se puede exigir sesión antes de entregar un consentimiento
 * informado o el protocolo de una prueba psicológica, cosa imposible si
 * estuvieran en una carpeta pública.
 */

require __DIR__ . '/../src/autoload.php';

use Centro\Archivos;
use Centro\Auth;
use Centro\Database;
use Centro\Http;

try {
    $loginRequerido = (int) (Database::valor('SELECT login_requerido FROM centro_config WHERE id = 1') ?? 0) === 1;
    if ($loginRequerido) {
        Auth::exigir();
    }

    $uuid = (string) ($_GET['id'] ?? '');
    if (preg_match('/^[0-9a-f-]{36}$/', $uuid) !== 1) {
        Http::error('Identificador de archivo inválido.', 400);
    }

    $a = Database::uno(
        'SELECT * FROM archivos WHERE uuid = ? AND eliminado_en IS NULL',
        [$uuid]
    );
    if ($a === null) {
        Http::error('Archivo no encontrado.', 404);
    }

    // Un anexo de historia clínica lo abre solo quien puede ver esa
    // historia, aunque tenga la dirección del archivo.
    $duenos = Database::todos(
        'SELECT DISTINCT h.paciente_id FROM hc_adjuntos x JOIN historias_clinicas h ON h.id = x.historia_id
          WHERE x.archivo_id = ?', [(int) $a['id']]
    );
    if ($duenos !== [] && !Auth::veTodoElCentro()
        && (!Auth::puede('historia.ver') || array_filter($duenos, static fn($d) => Auth::atiendeA((int) $d['paciente_id'])) === [])) {
        Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(), ['archivo' => $uuid], 'archivos');
        Http::error('Ese archivo es de un paciente que no está asignado a ti.', 403);
    }

    // El comprobante de un pago es plata del centro: lo abre quien ve los pagos.
    try {
        $deUnPago = Database::valor('SELECT 1 FROM pagos WHERE comprobante_archivo_id = ? LIMIT 1', [(int) $a['id']]) !== null;
    } catch (\Throwable) {
        $deUnPago = false;   // base sin la migración 53: todavía no hay comprobantes de pago
    }
    if ($deUnPago && !Auth::puede('pagos.ver')) {
        Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(), ['archivo' => $uuid], 'archivos');
        Http::error('Ese comprobante es de un pago, y tu perfil no ve los pagos.', 403);
    }

    if ((int) $a['es_enlace'] === 1) {
        header('Location: ' . $a['url_externa'], true, 302);
        exit;
    }

    $ruta = Archivos::rutaAbsoluta($a);
    if (!is_file($ruta)) {
        Http::error('El archivo ya no está en el almacenamiento: ' . $a['ruta_relativa'], 410);
    }

    Auth::auditar('SELECT', Auth::usuarioId(), ['archivo' => $uuid], 'archivos');

    header('Content-Type: ' . ($a['mime'] ?: 'application/octet-stream'));
    header('Content-Length: ' . (string) filesize($ruta));
    header('Content-Disposition: inline; filename="'
        . str_replace('"', '', (string) $a['nombre_original']) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');
    readfile($ruta);
} catch (Throwable $e) {
    error_log('[archivo] ' . $e->getMessage());
    Http::error('No se pudo entregar el archivo.', 500);
}
