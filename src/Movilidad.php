<?php
declare(strict_types=1);

namespace Centro;

/**
 * Qué tan lejos queda un pedido de sillas (cuánto cobrar lo decide el panel).
 *
 * El punto del cliente se busca en este orden, de lo exacto a lo
 * aproximado, y el resultado SIEMPRE dice cuál fue:
 *   gps      · coordenadas o enlace de Google Maps
 *   calle    · la calle, sin el número: los mapas libres no tienen la
 *              numeración de San Juan de Lurigancho
 *   avenida  · lo mismo en una vía larga, donde el punto puede caer a km
 *   zona     · la urbanización
 *   distrito · el centro del distrito; sirve para tener una idea, no para cobrar
 *
 * Usa servicios gratuitos de OpenStreetMap (Nominatim y Photon para
 * ubicar, OSRM para la ruta). A ellos viaja la dirección o el punto y nada más: ni el
 * nombre ni el teléfono del cliente. Nominatim admite una consulta por
 * segundo, y por eso se consulta al tocar el botón y no al escribir.
 */
final class Movilidad
{
    /** Solo se abren enlaces de Google Maps: el enlace lo pega una persona
     *  y el servidor no debe ir a donde cualquiera le diga. */
    private const HOSTS = ['maps.app.goo.gl', 'goo.gl', 'maps.google.com', 'maps.google.com.pe',
        'www.google.com', 'google.com', 'www.google.com.pe', 'google.com.pe', 'consent.google.com'];
    /** Lima y Callao: oeste, norte, este, sur. */
    private const LIMA = '-77.30,-11.50,-76.55,-12.60';
    /** Los demás distritos: «Cercado de Lima» en el mapa es «Lima», y todas
     *  las direcciones dicen Lima, así que se descarta por los otros. */
    private const OTROS_DISTRITOS = ['san juan de lurigancho', 'ancon', 'ate', 'barranco', 'brena', 'carabayllo', 'chaclacayo',
        'chorrillos', 'cieneguilla', 'comas', 'el agustino', 'independencia', 'jesus maria',
        'la molina', 'la victoria', 'lince', 'los olivos', 'lurin', 'magdalena del mar', 'miraflores',
        'pachacamac', 'pucusana', 'pueblo libre', 'puente piedra', 'punta hermosa', 'punta negra',
        'rimac', 'san bartolo', 'san borja', 'san isidro', 'san juan de miraflores', 'san luis',
        'san martin de porres', 'san miguel', 'santa anita', 'santa maria del mar', 'santa rosa',
        'santiago de surco', 'surquillo', 'villa el salvador', 'villa maria del triunfo', 'callao',
        'bellavista', 'carmen de la legua reynoso', 'la perla', 'la punta', 'mi peru', 'ventanilla',
        'lurigancho'];
    /** Como se escribe => como lo llama el mapa. */
    private const ALIAS = ['cercado de lima' => 'Lima', 'cercado' => 'Lima', 'lima cercado' => 'Lima', 'centro de lima' => 'Lima',
        'lurigancho-chosica' => 'Lurigancho', 'chosica' => 'Lurigancho', 'sjl' => 'San Juan de Lurigancho',
        'sjm' => 'San Juan de Miraflores', 'smp' => 'San Martín de Porres', 'vmt' => 'Villa María del Triunfo',
        'ves' => 'Villa El Salvador', 'surco' => 'Santiago de Surco', 'magdalena' => 'Magdalena del Mar',
        'ate vitarte' => 'Ate', 'vitarte' => 'Ate', 'carmen de la legua' => 'Carmen de la Legua Reynoso'];
    /** Las calles nunca van en línea recta. */
    private const RODEO = 1.4;

    private static float $ultimaBusqueda = 0.0;

    /** @return array{lat:float,lng:float,precision:string,encontrado:string}|null */
    public static function ubicar(string $ubicacion, string $direccion, string $distrito): ?array
    {
        $ubicacion = trim($ubicacion);
        if ($ubicacion !== '') {
            $p = self::coordenadas($ubicacion);
            if ($p === null && preg_match('~^https?://~i', $ubicacion)) {
                [$p, $texto] = self::abrirEnlace($ubicacion);
                if ($p === null && $texto !== '' && ($r = self::buscar($texto, '')) !== null) {
                    return $r;
                }
                if ($p === null && trim($direccion) === '') {
                    return null;   // un enlace que no dice dónde es no ubica nada
                }
            } elseif ($p === null) {
                if (!preg_match('~\p{L}{3}~u', $ubicacion)) {
                    return null;   // números que no son un punto del Perú: se avisa, no se adivina
                }
                // En el campo del GPS también se escribe la dirección.
                $direccion = $direccion !== '' ? $direccion : $ubicacion;
            }
            if ($p !== null) {
                return ['lat' => $p[0], 'lng' => $p[1], 'precision' => 'gps', 'encontrado' => ''];
            }
        }
        return self::buscar($direccion, $distrito);
    }

    /** De dónde salen las sillas: lo guardado o, si no hay, la dirección del centro. */
    public static function origen(): ?array
    {
        $c = Database::uno('SELECT origen_lat, origen_lng FROM alquiler_sillas_config WHERE id = 1') ?? [];
        if (isset($c['origen_lat'], $c['origen_lng'])) {
            return ['lat' => (float) $c['origen_lat'], 'lng' => (float) $c['origen_lng']];
        }
        $dir = (string) (Database::valor('SELECT direccion FROM centro_config WHERE id = 1') ?? '');
        $p = $dir !== '' ? self::buscar($dir, '') : null;
        if ($p === null || $p['precision'] === 'distrito') {
            return null;
        }
        // Se recuerda: el local no se mueve y no hay por qué buscarlo cada vez.
        Database::query('UPDATE alquiler_sillas_config SET origen_lat = ?, origen_lng = ? WHERE id = 1',
            [$p['lat'], $p['lng']]);
        return $p;
    }

    /** @return array{km:float,minutos:?int,porCalles:bool} */
    public static function distancia(array $a, array $b): array
    {
        $r = self::pedir(sprintf('https://router.project-osrm.org/route/v1/driving/%F,%F;%F,%F?overview=false',
            $a['lng'], $a['lat'], $b['lng'], $b['lat']));
        $d = json_decode($r['cuerpo'], true);
        if (is_array($d) && ($d['code'] ?? '') === 'Ok' && isset($d['routes'][0]['distance'])) {
            return ['km' => round($d['routes'][0]['distance'] / 1000, 1),
                    'minutos' => (int) ceil($d['routes'][0]['duration'] / 60), 'porCalles' => true];
        }
        $r1 = deg2rad($a['lat']); $r2 = deg2rad($b['lat']);
        $h = sin(($r2 - $r1) / 2) ** 2 + cos($r1) * cos($r2) * sin(deg2rad($b['lng'] - $a['lng']) / 2) ** 2;
        return ['km' => round(12742 * asin(min(1, sqrt($h))) * self::RODEO, 1), 'minutos' => null, 'porCalles' => false];
    }

    /* ------------------------------ GPS ------------------------------ */

    /** @return array{0:float,1:float}|null */
    public static function coordenadas(string $t): ?array
    {
        $t = urldecode($t);
        $n = '(-?\d{1,2}\.\d+)';
        $m = '(-?\d{2,3}\.\d+)';
        // !3d…!4d… es el punto marcado; @… es solo el centro de la pantalla.
        foreach (["~!3d$n!4d$m~", "~[?&](?:q|query|ll|destination|daddr)=(?:loc:)?\s*$n\s*,\s*\+?$m~",
                  "~/(?:search|place|dir)/(?:.*/)?$n\s*,\s*\+?$m~", "~@$n,$m~", "~^\(?\s*$n\s*[,;\s]\s*$m\s*\)?$~"] as $re) {
            if (preg_match($re, $t, $x)) {
                $lat = (float) $x[1]; $lng = (float) $x[2];
                // Dentro del Perú: con los números al revés no se calcula nada.
                if ($lat > -18.6 && $lat < 0.2 && $lng > -81.6 && $lng < -68.5) {
                    return [$lat, $lng];
                }
            }
        }
        return null;
    }

    /** Sigue el enlace corto que manda el celular. @return array{0:?array,1:string} */
    private static function abrirEnlace(string $url): array
    {
        $texto = '';
        for ($i = 0; $i < 6; $i++) {
            $url = (string) preg_replace('~^http://~i', 'https://', $url);
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if (!in_array($host, self::HOSTS, true) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
                break;
            }
            if (($p = self::coordenadas($url)) !== null) {
                return [$p, ''];
            }
            $u = urldecode($url);
            if (preg_match('~/place/([^/@]+)~', $u, $x) || preg_match('~[?&](?:q|query)=([^&]+)~', $u, $x)) {
                $texto = trim(str_replace('+', ' ', $x[1]));
            }
            $r = self::pedir($url);
            if ($r['destino'] === '') {
                break;
            }
            $url = $r['destino'];
        }
        return [null, $texto];
    }

    /* --------------------------- dirección --------------------------- */

    private static function buscar(string $direccion, string $distrito): ?array
    {
        [$partes, $distrito] = self::partir($direccion, $distrito);
        foreach ($partes as $parte) {
            [$nombre, $esZona] = $parte;
            $p = self::nominatim($nombre . ', ' . $distrito, $distrito) ?? self::photon($nombre, $distrito);
            // Que conteste el distrito entero no es haber encontrado la calle.
            if ($p !== null && self::plano($p['nombre']) !== self::plano($distrito)) {
                $larga = preg_match('~^(motorway|trunk|primary|secondary|tertiary)~', $p['tipo']) === 1;
                return ['lat' => $p['lat'], 'lng' => $p['lng'],
                        'precision' => $esZona || $p['clase'] !== 'highway' ? 'zona' : ($larga ? 'avenida' : 'calle'),
                        'encontrado' => $p['nombre']];
            }
        }
        $p = self::nominatim($distrito, $distrito);
        return $p === null ? null
            : ['lat' => $p['lat'], 'lng' => $p['lng'], 'precision' => 'distrito', 'encontrado' => $distrito];
    }

    /**
     * «Jr. Nevado Huandoy 259, Las Flores — SJL (a una cuadra…)» no lo
     * encuentra ningún mapa libre; «Nevado Huandoy» sí. Se quita el
     * número, la manzana y lo que va entre paréntesis, y se prueba por partes.
     *
     * @return array{0:list<array{0:string,1:bool}>,1:string} cada parte con si es una urbanización
     */
    public static function partir(string $direccion, string $distrito): array
    {
        $sjl = 'San Juan de Lurigancho';
        $t = (string) preg_replace('~\([^)]*\)|\b15\d{3}\b~u', ' ', $direccion);
        if (preg_match('~\bs\.?\s*j\.?\s*l\b\.?|san juan de lurigancho~iu', $t)) {
            $distrito = $distrito !== '' ? $distrito : $sjl;
            $t = (string) preg_replace('~\bs\.?\s*j\.?\s*l\b\.?|san juan de lurigancho~iu', ',', $t);
        }
        $distrito = trim($distrito) !== '' ? trim($distrito) : $sjl;
        $distrito = self::ALIAS[str_replace('.', '', self::plano($distrito))] ?? $distrito;
        $partes = [];
        foreach (preg_split('~[,;—–|]|\s-\s|\b(?:ref(?:erencia)?|cerca|frente|altura|alt|al costado|esquina)\b.*~iu', $t) ?: [] as $s) {
            $s = preg_replace('~\b(mz|mza|manzana|lt|lte|lote|dpto|departamento|int|interior|piso|paradero|pdro|cdra|cuadra)\b\.?\s*[\w-]*~iu', ' ', $s);
            $esZona = preg_match('~^\s*(urb|aa\.?\s?hh|apv|coop|asoc)~iu', (string) $s) === 1;
            $s = preg_replace('~^\s*(jr|jiron|jirón|av|avda|avenida|ca|cl|calle|psje|pje|pasaje|prol|prolongacion|prolongación|urb|urbanizacion|urbanización|aa\.?\s?hh|apv|coop|cooperativa|asoc|asociacion|asociación)\b\.?\s*~iu', '', (string) $s);
            $s = preg_replace('~\s+(n[°º]?|nro|no)?\.?\s*#?\s*\d+\s*-?[a-z]?\s*$~iu', '', trim((string) $s));
            $s = trim((string) preg_replace('~\s+~u', ' ', (string) $s), " .\t#");
            // Sin letras no es una calle: son números sueltos o unas
            // coordenadas mal copiadas, y el mapa contesta cualquier cosa.
            if (preg_match('~\p{L}{3}~u', $s) && !preg_match('~^(lima|per[uú]|callao)$~iu', $s)
                && self::plano($s) !== self::plano($distrito)) {
                $partes[self::plano($s)] ??= [$s, $esZona];
            }
        }
        return [array_slice(array_values($partes), 0, 3), $distrito];
    }

    private static function nominatim(string $q, string $distrito): ?array
    {
        // Una consulta por segundo: es la condición para usarlo gratis.
        $falta = 1.1 - (microtime(true) - self::$ultimaBusqueda);
        if ($falta > 0) {
            usleep((int) ($falta * 1e6));
        }
        $r = self::pedir('https://nominatim.openstreetmap.org/search?' . http_build_query([
            'q' => $q, 'format' => 'json', 'limit' => 10, 'countrycodes' => 'pe',
            'viewbox' => self::LIMA, 'bounded' => 1,
        ]));
        self::$ultimaBusqueda = microtime(true);
        foreach (is_array($d = json_decode($r['cuerpo'], true)) ? $d : [] as $x) {
            // «Nevado Huandoy» hay en cuatro distritos: solo vale el pedido.
            if (isset($x['lat'], $x['lon']) && self::esDe($distrito, explode(', ', (string) ($x['display_name'] ?? '')))) {
                return ['lat' => (float) $x['lat'], 'lng' => (float) $x['lon'],
                        'clase' => (string) ($x['class'] ?? ''), 'tipo' => (string) ($x['type'] ?? ''), 'nombre' => (string) ($x['name'] ?? '')];
            }
        }
        return null;
    }

    /** @param list<string> $lugares */
    private static function esDe(string $distrito, array $lugares): bool
    {
        $lugares = array_map([self::class, 'plano'], $lugares);
        return in_array(self::plano($distrito), $lugares, true)
            // El departamento también se llama Lima: sin mirar la provincia,
            // un «Jr. Cusco» de Huaral pasaba por el del Cercado.
            && ($distrito !== 'Lima' || (array_intersect($lugares, self::OTROS_DISTRITOS) === []
                && array_intersect($lugares, ['lima metropolitana', 'provincia de lima']) !== []));
    }

    /**
     * Segunda fuente: tolera errores de escritura —del que pregunta y del
     * propio mapa, donde «Nevado Coropuna» figura «Corpuna»—. Como siempre
     * devuelve algo, solo vale un nombre casi igual al pedido.
     */
    private static function photon(string $nombre, string $distrito): ?array
    {
        $r = self::pedir('https://photon.komoot.io/api/?' . http_build_query(['q' => $nombre . ' ' . $distrito, 'limit' => 10])
            . '&bbox=-77.30,-12.60,-76.55,-11.50');
        $d = json_decode($r['cuerpo'], true);
        $quiere = self::plano($nombre);
        foreach (is_array($d) ? ($d['features'] ?? []) : [] as $x) {
            $q = $x['properties'] ?? [];
            $hay = (string) preg_replace('~^(jiron|avenida|calle|pasaje|prolongacion|urbanizacion)\s+(de\s+)?~', '', self::plano((string) ($q['name'] ?? '')));
            $donde = [(string) ($q['city'] ?? ''), (string) ($q['district'] ?? ''), (string) ($q['county'] ?? '')];
            if (isset($x['geometry']['coordinates'][1]) && self::esDe($distrito, $donde)
                && levenshtein($quiere, $hay) <= (strlen($quiere) >= 8 ? 2 : 1)) {
                return ['lat' => (float) $x['geometry']['coordinates'][1], 'lng' => (float) $x['geometry']['coordinates'][0],
                        'clase' => (string) ($q['osm_key'] ?? ''), 'tipo' => (string) ($q['osm_value'] ?? ''),
                        'nombre' => (string) ($q['name'] ?? '')];
            }
        }
        return null;
    }

    private static function plano(string $t): string
    {
        return strtr(mb_strtolower(trim($t)), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
    }

    /** @return array{cuerpo:string,destino:string} */
    private static function pedir(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            // Las redirecciones se siguen a mano, revisando cada destino.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_USERAGENT      => 'panel-alquiler/1.0',
            CURLOPT_HTTPHEADER     => ['Accept-Language: es'],
        ]);
        $cuerpo = curl_exec($ch);
        $destino = (string) (curl_getinfo($ch, CURLINFO_REDIRECT_URL) ?: '');
        if ($cuerpo === false) {
            error_log('[movilidad] ' . (string) parse_url($url, PHP_URL_HOST) . ': ' . curl_error($ch));
        }
        curl_close($ch);
        return ['cuerpo' => is_string($cuerpo) ? $cuerpo : '', 'destino' => $destino];
    }
}
