<?php
declare(strict_types=1);
/**
 * La copia de la base de la WEB, para que la baje cada noche la
 * computadora del centro.
 *
 *   GET  ?accion=base                 -> la base entera en SQL comprimido (.sql.gz)
 *   GET  ?accion=adjuntos             -> lista de adjuntos clínicos: ruta, tamaño, sha256
 *   GET  ?accion=adjunto&ruta=AAAA/MM/x -> uno de esos archivos
 *   POST ?accion=informar             <- {cuando, mb, archivos, fuera} lo que salió bien
 *
 * Por qué hace falta: el respaldo de cada noche corre en la PC del centro
 * y copia la base LOCAL. Desde que las psicólogas trabajan en la web, lo
 * que escriben allá —pacientes, citas, historias clínicas— no lo copiaba
 * nadie: si el hosting perdía la base, no había de dónde sacarla.
 *
 * No usa la sesión del panel: lo llama un script sin nadie delante. La
 * llave es una clave larga que solo tienen la PC (respaldo/clave_web.txt,
 * fuera de git) y la base de la web, y de ella la base guarda solo el
 * hash (integraciones.respaldo_web_clave). Sin esa clave no sale nada,
 * porque lo que sale son historias clínicas completas.
 *
 * Se escribe sin nada de PHP 8 a propósito: el hosting ya cambió de
 * versión una vez sin avisar.
 */

require __DIR__ . '/../src/autoload.php';

use Centro\Database;

header('Cache-Control: no-store');

function responder(int $codigo, array $datos): void
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

/* --- La llave -------------------------------------------------------- */

$clave = (string) ($_SERVER['HTTP_X_RESPALDO_CLAVE'] ?? '');
$guardada = '';
try {
    $guardada = (string) Database::valor(
        "SELECT valor FROM integraciones WHERE clave = 'respaldo_web_clave'"
    );
} catch (\Throwable $e) {
    responder(503, ['ok' => false, 'error' => 'La base no responde.']);
}
if ($guardada === '') {
    responder(403, ['ok' => false, 'error' => 'El respaldo de la web todavía no está activado en esta base.']);
}
if (strlen($clave) < 32 || !hash_equals($guardada, hash('sha256', $clave))) {
    // Un poco de espera: probar claves una por una sale caro.
    sleep(2);
    responder(403, ['ok' => false, 'error' => 'Clave de respaldo incorrecta.']);
}

@set_time_limit(0);
$accion = (string) ($_GET['accion'] ?? '');

/* --- La carpeta de adjuntos ----------------------------------------- */

function carpetaDeAdjuntos(): string
{
    $cfg = Database::config();
    $dir = (string) ($cfg['storage'] ?? (__DIR__ . '/../storage'));
    $real = realpath($dir);
    return $real === false ? '' : rtrim(str_replace('\\', '/', $real), '/');
}

/** Todo lo de storage menos materiales (packs de otros autores, se reimportan). */
function listaDeAdjuntos(string $raiz): array
{
    $lista = [];
    if ($raiz === '' || !is_dir($raiz)) {
        return $lista;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
        if (!$f->isFile()) {
            continue;
        }
        $rel = ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen($raiz)), '/');
        if (strpos($rel, 'materiales/') === 0 || $rel === '.htaccess') {
            continue;
        }
        $lista[] = ['ruta' => $rel, 'bytes' => $f->getSize(), 'mtime' => $f->getMTime()];
    }
    return $lista;
}

switch ($accion) {

case 'adjuntos':
    // Sin sha256: calcularlo de todo en cada pedido sería leer el disco
    // entero cada noche. Tamaño y fecha alcanzan para saber qué cambió.
    responder(200, ['ok' => true, 'archivos' => listaDeAdjuntos(carpetaDeAdjuntos())]);

case 'adjunto':
    $raiz = carpetaDeAdjuntos();
    $rel  = str_replace('\\', '/', (string) ($_GET['ruta'] ?? ''));
    $real = $raiz === '' ? false : realpath($raiz . '/' . $rel);
    $real = $real === false ? '' : str_replace('\\', '/', $real);
    // Solo lo que está dentro de storage y fuera de materiales: la ruta la
    // pide un script, pero que nadie pueda pedir ../config/config.php.
    if ($real === '' || strpos($real, $raiz . '/') !== 0 || !is_file($real)
        || strpos(substr($real, strlen($raiz) + 1), 'materiales/') === 0) {
        responder(404, ['ok' => false, 'error' => 'No existe ese adjunto.']);
    }
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($real));
    readfile($real);
    exit;

case 'informar':
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        responder(405, ['ok' => false, 'error' => 'Método no permitido.']);
    }
    // Lo escribe la PC cuando la copia ya quedó guardada y cifrada: es lo
    // que mira el aviso de copias del panel de la web.
    $c = json_decode((string) file_get_contents('php://input'), true);
    $c = is_array($c) ? $c : [];
    $parte = [
        'c' => substr((string) ($c['cuando'] ?? date('Y-m-d H:i')), 0, 16),
        'm' => round((float) ($c['mb'] ?? 0), 2),
        'n' => (int) ($c['cuantas'] ?? 0),
        'f' => !empty($c['fuera']) ? 1 : 0,
        'a' => (int) ($c['adjuntos'] ?? 0),
        'am' => round((float) ($c['adjuntosMb'] ?? 0), 2),
        'p' => substr((string) ($c['problema'] ?? ''), 0, 160),
    ];
    Database::query(
        "INSERT INTO integraciones (clave, valor, descripcion)
         VALUES ('respaldo_web_estado', ?, 'Última copia de la base de la web bajada por la PC del centro')
         ON DUPLICATE KEY UPDATE valor = VALUES(valor)",
        [json_encode($parte, JSON_UNESCAPED_UNICODE)]
    );
    responder(200, ['ok' => true]);

case 'base':
    break;

default:
    responder(400, ['ok' => false, 'error' => 'Acción desconocida.']);
}

/* =====================================================================
   La base entera, en SQL que se restaura con phpMyAdmin o con mysql.

   El hosting no deja correr mysqldump, así que se arma acá: estructura
   con SHOW CREATE, datos fila por fila sin cargarlos todos en memoria,
   y después vistas, disparadores y procedimientos.

   Dos cosas que muerden:
   - Las columnas GENERADAS (personas.nombre_completo y otras) no se
     pueden insertar: la base las calcula sola. Si entran al INSERT, la
     restauración se cae en la primera fila.
   - Se escribe a un archivo temporal y recién después se manda: si algo
     falla a la mitad, la PC recibe un error y no un respaldo cortado que
     parezca bueno. Por eso también termina con una línea «Fin del
     respaldo», que la PC comprueba antes de darlo por válido.
   ===================================================================== */

$pdo = Database::pdo();
$pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

$tmpDir = sys_get_temp_dir();
if (!is_writable($tmpDir)) {
    $tmpDir = carpetaDeAdjuntos();
}
$tmp = tempnam($tmpDir, 'resp');
$gz  = gzopen($tmp, 'wb6');
if ($gz === false) {
    responder(500, ['ok' => false, 'error' => 'No se pudo preparar el archivo del respaldo.']);
}
$w = static function (string $s) use ($gz): void { gzwrite($gz, $s); };

$sinDefiner = static function (string $sql): string {
    $sql = preg_replace('/DEFINER\s*=\s*`[^`]*`@`[^`]*`\s*/i', '', $sql);
    return preg_replace('/SQL SECURITY DEFINER\s*/i', '', (string) $sql);
};

try {
    $base = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $w("-- Respaldo de la base de la web «{$base}»\n-- Hecho el " . date('Y-m-d H:i:s') . "\n"
     . "-- Contiene historias clínicas y datos de pacientes: no compartir.\n\n"
     . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET UNIQUE_CHECKS = 0;\n"
     . "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+00:00';\n\n");
    $pdo->exec("SET time_zone = '+00:00'");

    $tablas = [];
    $vistas = [];
    foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $f) {
        if (strtoupper((string) $f[1]) === 'VIEW') {
            $vistas[] = (string) $f[0];
        } else {
            $tablas[] = (string) $f[0];
        }
    }

    $filasTotal = 0;
    foreach ($tablas as $t) {
        $crear = $pdo->query('SHOW CREATE TABLE `' . $t . '`')->fetch(PDO::FETCH_NUM);
        $w("-- ----- {$t}\nDROP TABLE IF EXISTS `{$t}`;\n" . $crear[1] . ";\n");

        $cols = [];
        $binarias = [];
        foreach ($pdo->query('SHOW COLUMNS FROM `' . $t . '`')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (preg_match('/(VIRTUAL|STORED|PERSISTENT) GENERATED|^(VIRTUAL|PERSISTENT|STORED)$/i', trim((string) $c['Extra']))) {
                continue;
            }
            $cols[] = (string) $c['Field'];
            if (preg_match('/blob|binary/i', (string) $c['Type'])) {
                $binarias[(string) $c['Field']] = true;
            }
        }
        if (!$cols) {
            continue;
        }
        $lista = '`' . implode('`,`', $cols) . '`';
        $st = $pdo->query('SELECT ' . $lista . ' FROM `' . $t . '`');
        $lote = [];
        while ($fila = $st->fetch(PDO::FETCH_ASSOC)) {
            $v = [];
            foreach ($cols as $c) {
                $x = $fila[$c];
                if ($x === null) {
                    $v[] = 'NULL';
                } elseif (isset($binarias[$c])) {
                    $v[] = $x === '' ? "''" : '0x' . bin2hex((string) $x);
                } else {
                    $v[] = "'" . strtr((string) $x, ["\\" => "\\\\", "'" => "\\'", "\0" => "\\0",
                                                    "\n" => "\\n", "\r" => "\\r", "\x1a" => "\\Z"]) . "'";
                }
            }
            $lote[] = '(' . implode(',', $v) . ')';
            $filasTotal++;
            if (count($lote) >= 200) {
                $w("INSERT INTO `{$t}` ({$lista}) VALUES\n" . implode(",\n", $lote) . ";\n");
                $lote = [];
            }
        }
        $st->closeCursor();
        if ($lote) {
            $w("INSERT INTO `{$t}` ({$lista}) VALUES\n" . implode(",\n", $lote) . ";\n");
        }
        $w("\n");
    }

    // Las vistas que usan otras vistas van después de ellas.
    $defs = [];
    foreach ($vistas as $v) {
        $r = $pdo->query('SHOW CREATE VIEW `' . $v . '`')->fetch(PDO::FETCH_NUM);
        $defs[$v] = $sinDefiner((string) $r[1]);
    }
    $hechas = [];
    $orden = [];
    while (count($orden) < count($defs)) {
        $avanzo = false;
        foreach ($defs as $v => $sql) {
            if (isset($hechas[$v])) {
                continue;
            }
            $listo = true;
            foreach ($defs as $otra => $_) {
                if ($otra !== $v && !isset($hechas[$otra]) && strpos($sql, '`' . $otra . '`') !== false) {
                    $listo = false;
                    break;
                }
            }
            if ($listo) {
                $hechas[$v] = true;
                $orden[] = $v;
                $avanzo = true;
            }
        }
        if (!$avanzo) {   // dependencia circular: se ponen como estén
            foreach ($defs as $v => $_) {
                if (!isset($hechas[$v])) { $hechas[$v] = true; $orden[] = $v; }
            }
        }
    }
    foreach ($orden as $v) {
        $w("DROP VIEW IF EXISTS `{$v}`;\n" . $defs[$v] . ";\n\n");
    }

    // Disparadores (el que impide editar una nota firmada, entre otros).
    $disparadores = $pdo->query('SHOW TRIGGERS')->fetchAll(PDO::FETCH_ASSOC);
    if ($disparadores) {
        $w("DELIMITER ;;\n");
        foreach ($disparadores as $d) {
            $r = $pdo->query('SHOW CREATE TRIGGER `' . $d['Trigger'] . '`')->fetch(PDO::FETCH_ASSOC);
            $sql = (string) ($r['SQL Original Statement'] ?? '');
            if ($sql !== '') {
                $w("DROP TRIGGER IF EXISTS `{$d['Trigger']}`;;\n" . $sinDefiner($sql) . ";;\n");
            }
        }
        $w("DELIMITER ;\n\n");
    }

    // Procedimientos y funciones. Si el usuario del hosting no puede
    // leerlos, se anota y se sigue: la base sin ellos sigue siendo la base.
    foreach (['PROCEDURE', 'FUNCTION'] as $tipo) {
        try {
            $rs = $pdo->query("SHOW {$tipo} STATUS WHERE Db = DATABASE()")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rs as $p) {
                $r = $pdo->query("SHOW CREATE {$tipo} `" . $p['Name'] . '`')->fetch(PDO::FETCH_ASSOC);
                $sql = (string) ($r['Create Procedure'] ?? $r['Create Function'] ?? '');
                if ($sql === '') {
                    $w("-- {$tipo} {$p['Name']}: sin permiso para leerlo\n");
                    continue;
                }
                $w("DELIMITER ;;\nDROP {$tipo} IF EXISTS `{$p['Name']}`;;\n" . $sinDefiner($sql) . ";;\nDELIMITER ;\n\n");
            }
        } catch (\Throwable $e) {
            $w("-- No se pudieron leer los {$tipo}: " . $e->getMessage() . "\n");
        }
    }

    $w("SET FOREIGN_KEY_CHECKS = 1;\nSET UNIQUE_CHECKS = 1;\n"
     . '-- Fin del respaldo: ' . count($tablas) . ' tablas, ' . $filasTotal . " filas.\n");
    gzclose($gz);
} catch (\Throwable $e) {
    gzclose($gz);
    @unlink($tmp);
    responder(500, ['ok' => false, 'error' => 'El respaldo falló a la mitad: ' . $e->getMessage()]);
}

header('Content-Type: application/gzip');
header('Content-Length: ' . filesize($tmp));
header('Content-Disposition: attachment; filename="web_' . date('Y-m-d_Hi') . '.sql.gz"');
readfile($tmp);
@unlink($tmp);
exit;
