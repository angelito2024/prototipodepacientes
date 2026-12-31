<?php
declare(strict_types=1);

namespace Centro;

/**
 * Las pruebas laborales que el evaluado de una empresa responde por enlace.
 *
 * El evaluado no es paciente y no tiene cuenta: la clave del enlace hace de
 * llave, igual que en las pruebas de los pacientes. Por eso:
 *
 *  · de la clave se guarda solo su sha256;
 *  · el enlace vence, sirve una sola vez y uno nuevo anula al anterior;
 *  · la portada muestra el nombre recortado, no el completo;
 *  · lo enviado se guarda en su propia fila (laboral_enlaces), nunca dentro
 *    del documento `evaluacionesLaborales`, que el panel reescribe entero.
 */
final class Laborales
{
    public const DIAS_DE_VIGENCIA = 14;
    /** Tope de lo que puede mandar el evaluado (ocho dibujos en PNG). */
    public const TOPE_BYTES = 6_000_000;
    public const TOPE_DIBUJO = 900_000;
    /** Cuántas preguntas tiene cada prueba de opciones (laborales/pruebas.json). */
    public const GRUPOS_DISC = 28;
    public const SITUACIONES_ZAVIC = 20;

    /** Qué pruebas sabe aplicar el sistema, reconocidas por su nombre. */
    public static function tipoDePrueba(string $nombre): ?string
    {
        if (preg_match('/wartegg/i', $nombre)) {
            return 'wartegg';
        }
        // «DICS» es como figura en algunas hojas impresas: es la misma prueba.
        if (preg_match('/\b(disc|dics)\b/i', $nombre)) {
            return 'disc';
        }
        if (preg_match('/zavic/i', $nombre)) {
            return 'zavic';
        }
        return null;
    }

    /** El documento con empresas y evaluados, tal como lo guarda el panel. */
    private static function documento(): array
    {
        $json = Database::valor('SELECT contenido FROM coleccion_json WHERE clave = ?', ['evaluacionesLaborales']);
        $d = json_decode((string) ($json ?? ''), true);
        return is_array($d) ? $d : [];
    }

    /** @return array{0:?array,1:?array} el evaluado y su empresa */
    private static function evaluado(string $uid): array
    {
        $d = self::documento();
        foreach (($d['evaluados'] ?? []) as $e) {
            if (is_array($e) && (string) ($e['id'] ?? '') === $uid) {
                foreach (($d['empresas'] ?? []) as $emp) {
                    if (is_array($emp) && (string) ($emp['id'] ?? '') === (string) ($e['empresaId'] ?? '')) {
                        return [$e, $emp];
                    }
                }
                return [$e, null];
            }
        }
        return [null, null];
    }

    /** Crea el enlace de una prueba para un evaluado. Devuelve la clave. */
    public static function crearEnlace(string $uid, string $prueba, ?int $usuario): string
    {
        $uid = trim($uid);
        $prueba = trim($prueba);
        [$ev] = self::evaluado($uid);
        if ($ev === null) {
            throw new AvisoAlUsuario('No se encontró a esa persona. Guarda primero su registro y vuelve a intentarlo.');
        }
        $tipo = self::tipoDePrueba($prueba);
        if ($tipo === null) {
            throw new AvisoAlUsuario("El sistema todavía no aplica «{$prueba}» por enlace propio: usa un enlace externo.");
        }
        // Uno nuevo anula al que no se respondió: si no, el mismo evaluado
        // tendría dos enlaces vivos y no se sabría cuál vale.
        Database::query(
            'UPDATE laboral_enlaces SET anulado_en = NOW()
              WHERE evaluado_uid = ? AND prueba = ? AND enviado_en IS NULL AND anulado_en IS NULL',
            [$uid, $prueba]
        );
        $token = bin2hex(random_bytes(32));
        Database::query(
            'INSERT INTO laboral_enlaces (token_hash, evaluado_uid, prueba, tipo, creado_por, vence_en)
             VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ' . self::DIAS_DE_VIGENCIA . ' DAY))',
            [hash('sha256', $token), $uid, mb_substr($prueba, 0, 120), $tipo, $usuario]
        );
        return $token;
    }

    public static function porToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        return Database::uno('SELECT * FROM laboral_enlaces WHERE token_hash = ?', [hash('sha256', $token)]);
    }

    /** null si se puede responder; si no, por qué. */
    public static function motivoParaNoResponder(array $e): ?string
    {
        if ($e['enviado_en'] !== null) {
            return 'Esta prueba ya se envió. ¡Gracias! Si necesitas algo, escríbele al centro.';
        }
        if ($e['anulado_en'] !== null) {
            return 'Este enlace se reemplazó por uno más nuevo. Usa el último que te mandaron.';
        }
        if (strtotime((string) $e['vence_en']) < time()) {
            return 'Este enlace venció. Pídele al centro uno nuevo.';
        }
        return null;
    }

    /** Lo que ve el evaluado al abrir el enlace. */
    public static function abrir(array $e): array
    {
        Database::query(
            'UPDATE laboral_enlaces SET aperturas = aperturas + 1, abierto_en = COALESCE(abierto_en, NOW()) WHERE id = ?',
            [(int) $e['id']]
        );
        [$ev, $emp] = self::evaluado((string) $e['evaluado_uid']);
        $ev ??= [];
        $edad = '';
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) ($ev['nacimiento'] ?? ''), $m)) {
            $n = new \DateTimeImmutable("{$m[1]}-{$m[2]}-{$m[3]}");
            $edad = (string) $n->diff(new \DateTimeImmutable('today'))->y;
        }
        return [
            'marca'    => Marca::portada((int) $e['aperturas'] + 1),
            'paraQuien'=> Marca::nombreCorto(['nombre_completo' => (string) ($ev['nombre'] ?? '')]),
            'empresa'  => (string) ($emp['nombre'] ?? ''),
            // El logo de la empresa que encarga la evaluación, junto al del
            // centro: así el evaluado sabe por qué le llega esto.
            'empresaLogo' => (preg_match('#^data:image/(png|jpeg|webp);base64,#', (string) ($emp['logo'] ?? '')) && strlen((string) $emp['logo']) < 600_000) ? (string) $emp['logo'] : '',
            'prueba'   => (string) $e['prueba'],
            'tipo'     => (string) $e['tipo'],
            // Lo que el centro ya sabe se propone escrito; el evaluado corrige.
            'datos'    => [
                // El nombre NO se manda: la portada lo muestra recortado y
                // quien abre un enlace reenviado no debe leerlo entero.
                'edad'      => $edad,
                'grado'     => (string) ($ev['grado'] ?? ''),
                'profesion' => (string) ($ev['puesto'] ?? ''),
            ],
        ];
    }

    /** Guarda lo que mandó el evaluado. Sirve una sola vez. */
    public static function enviar(array $e, array $c, int $bytes): void
    {
        if ($bytes > self::TOPE_BYTES) {
            throw new AvisoAlUsuario('Los dibujos pesan demasiado. Vuelve a intentarlo; si sigue, escríbele al centro.');
        }
        $r = self::limpiar((string) $e['tipo'], $c);
        $ok = Database::query(
            'UPDATE laboral_enlaces SET respuestas = ?, segundos = ?, enviado_en = NOW()
              WHERE id = ? AND enviado_en IS NULL AND anulado_en IS NULL',
            [json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), max(0, min(86400, (int) ($c['segundos'] ?? 0))), (int) $e['id']]
        )->rowCount();
        if ($ok !== 1) {
            throw new AvisoAlUsuario('Esta prueba ya se había enviado.');
        }
    }

    /** Solo pasa lo que la prueba espera, con su forma y su tamaño. */
    private static function limpiar(string $tipo, array $c): array
    {
        $txt = static fn($v, int $max = 160): string => mb_substr(trim((string) ($v ?? '')), 0, $max);
        $datos = [];
        foreach (['nombre', 'edad', 'sexo', 'grado', 'profesion', 'lugar'] as $k) {
            $datos[$k] = $txt($c['datos'][$k] ?? '', 120);
        }
        if ($tipo === 'disc') {
            return ['datos' => $datos, 'grupos' => self::limpiarDisc($c)];
        }
        if ($tipo === 'zavic') {
            return ['datos' => $datos, 'situaciones' => self::limpiarZavic($c)];
        }
        if ($tipo !== 'wartegg') {
            throw new AvisoAlUsuario('Prueba no reconocida.');
        }
        $cuadros = [];
        $faltan = 0;
        for ($i = 0; $i < 8; $i++) {
            $q = $c['cuadros'][$i] ?? [];
            $img = (string) ($q['imagen'] ?? '');
            if (!preg_match('#^data:image/(png|jpeg);base64,[A-Za-z0-9+/=]+$#', $img) || strlen($img) > self::TOPE_DIBUJO) {
                $img = '';
            }
            if ($img === '' || empty($q['trazos'])) {
                $faltan++;
            }
            $cuadros[] = [
                'imagen'   => $img,
                'titulo'   => $txt($q['titulo'] ?? '', 200),
                'orden'    => max(0, min(8, (int) ($q['orden'] ?? 0))),
                'trazos'   => max(0, min(100000, (int) ($q['trazos'] ?? 0))),
                'segundos' => max(0, min(86400, (int) ($q['segundos'] ?? 0))),
            ];
        }
        if ($faltan > 0) {
            throw new AvisoAlUsuario($faltan === 1 ? 'Falta dibujar en un cuadro.' : "Faltan dibujar {$faltan} cuadros.");
        }
        $pref = [];
        foreach (['masGusto', 'menosGusto', 'masFacil', 'masDificil'] as $k) {
            $n = (int) ($c['preferencias'][$k] ?? 0);
            $pref[$k] = ($n >= 1 && $n <= 8) ? $n : 0;
        }
        return ['datos' => $datos, 'cuadros' => $cuadros, 'preferencias' => $pref];
    }

    /** DISC: en cada grupo de cuatro palabras, una «más» y una «menos», distintas. */
    private static function limpiarDisc(array $c): array
    {
        $out = [];
        $faltan = 0;
        for ($i = 0; $i < self::GRUPOS_DISC; $i++) {
            $g = $c['grupos'][$i] ?? [];
            $mas = isset($g['mas']) ? (int) $g['mas'] : -1;
            $menos = isset($g['menos']) ? (int) $g['menos'] : -1;
            if ($mas < 0 || $mas > 3 || $menos < 0 || $menos > 3 || $mas === $menos) {
                $faltan++;
            }
            $out[] = ['mas' => $mas, 'menos' => $menos];
        }
        if ($faltan > 0) {
            throw new AvisoAlUsuario($faltan === 1 ? 'Falta responder un grupo de palabras.' : "Faltan responder {$faltan} grupos de palabras.");
        }
        return $out;
    }

    /** Zavic: en cada situación, las cuatro respuestas ordenadas con 4, 3, 2 y 1, sin repetir. */
    private static function limpiarZavic(array $c): array
    {
        $out = [];
        $faltan = 0;
        for ($i = 0; $i < self::SITUACIONES_ZAVIC; $i++) {
            $v = array_map('intval', array_slice((array) ($c['situaciones'][$i] ?? []), 0, 4));
            $orden = $v;
            sort($orden);
            if ($orden !== [1, 2, 3, 4]) {
                $faltan++;
            }
            $out[] = $v;
        }
        if ($faltan > 0) {
            throw new AvisoAlUsuario($faltan === 1 ? 'Falta ordenar una situación.' : "Faltan ordenar {$faltan} situaciones.");
        }
        return $out;
    }

    /** Para el panel: el estado de cada enlace (sin las respuestas). */
    public static function estado(): array
    {
        return Database::todos(
            'SELECT evaluado_uid, prueba, tipo, creado_en, vence_en, abierto_en, aperturas, enviado_en
               FROM laboral_enlaces WHERE anulado_en IS NULL ORDER BY id'
        );
    }

    /** Para el panel: lo que respondió un evaluado. */
    public static function respuestas(string $uid): array
    {
        $filas = Database::todos(
            'SELECT prueba, tipo, creado_en, abierto_en, enviado_en, segundos, respuestas
               FROM laboral_enlaces WHERE evaluado_uid = ? AND enviado_en IS NOT NULL ORDER BY enviado_en',
            [$uid]
        );
        foreach ($filas as &$f) {
            $f['respuestas'] = json_decode((string) $f['respuestas'], true) ?: null;
        }
        return $filas;
    }
}
