<?php

declare(strict_types=1);

namespace Centro;

/**
 * ¿Está listo para salir a internet?
 *
 * En la computadora del centro, con Laragon, muchas cosas que afuera son
 * un agujero acá son lo normal: MySQL sin contraseña, HTTP sin candado,
 * una sola cuenta. Nada de eso avisa, porque en una red de casa no pasa
 * nada; el día que el panel atiende por internet, cada una de esas cosas
 * es una puerta.
 *
 * Esto lo comprueba y lo dice en castellano, en vez de dejarlo en una
 * lista que alguien tiene que acordarse de repasar el día de la mudanza.
 * Se mira cuando se quiere, y además el panel avisa si se está sirviendo
 * por internet con algo sin resolver.
 *
 * Cada punto trae `como`: qué hacer. Un chequeo que dice «falta X» y no
 * dice cómo arreglarlo deja a la persona buscando en Google justo cuando
 * está apurada.
 */
final class ListoParaInternet
{
    /**
     * @return array{porInternet:bool, puntos:list<array<string,mixed>>, faltan:int}
     */
    public static function revisar(): array
    {
        $puntos = [];
        $porInternet = self::porInternet();

        // ---- 1. El candado ----
        $https = self::porHttps();
        $puntos[] = [
            'clave' => 'https',
            'que'   => 'La conexión va cifrada (HTTPS)',
            'bien'  => $https,
            'grave' => $porInternet && !$https,
            'porque' => 'Sin candado, la contraseña y las historias clínicas viajan en '
                      . 'texto plano: cualquiera en la misma red las lee. En esta '
                      . 'computadora no importa; por internet sí.',
            'como'  => $https
                ? 'Listo. La cookie de sesión ya sale marcada como segura.'
                : 'En el hosting se activa el certificado gratuito (Let\'s Encrypt) y se '
                . 'fuerza https. El programa lo detecta solo y marca la cookie: no hay '
                . 'nada que cambiar acá.',
        ];

        // ---- 2. La contraseña de la base ----
        //
        // Se prueba conectarse como root sin contraseña. Si entra, no
        // tiene. Es la única forma de saberlo: la configuración del panel
        // guarda el usuario de la aplicación, no el de root.
        $rootSinClave = self::rootEntraSinClave();
        $puntos[] = [
            'clave' => 'clave_mysql',
            'que'   => 'La base de datos pide contraseña',
            'bien'  => !$rootSinClave,
            'grave' => $porInternet && $rootSinClave,
            'porque' => 'El usuario root de MySQL entra sin contraseña. Es lo normal en '
                      . 'Laragon y es inaceptable en un servidor: quien llegue al puerto '
                      . 'de la base se lleva todo, sin pasar por el panel.',
            'como'  => $rootSinClave
                ? 'En el servidor, ponerle contraseña a root y crear el usuario de la '
                . 'aplicación con permiso SOLO sobre su base. En esta computadora se '
                . 'puede dejar como está: la base no se asoma a internet.'
                : 'Listo.',
        ];

        // ---- 3. El usuario de la aplicación, acotado ----
        $bases = self::basesQueAlcanza();
        $soloLaSuya = count($bases) <= 1;
        $puntos[] = [
            'clave' => 'permisos_base',
            'que'   => 'El programa solo alcanza su propia base',
            'bien'  => $soloLaSuya,
            'grave' => !$soloLaSuya,
            'porque' => 'El usuario con que el panel entra a MySQL debería ver una sola '
                      . 'base. Si alcanza más, un error en una pantalla puede tocar datos '
                      . 'de otra.',
            'como'  => $soloLaSuya
                ? 'Listo: solo ' . (($bases[0] ?? 'la suya'))
                : 'Alcanza ' . count($bases) . ': ' . implode(', ', $bases)
                . '. Revocar las que no corresponden.',
        ];

        // ---- 4. Entrar con clave ----
        $conClave = (int) (Database::valor('SELECT login_requerido FROM centro_config WHERE id = 1') ?? 0) === 1;
        $puntos[] = [
            'clave' => 'login',
            'que'   => 'El panel pide usuario y contraseña',
            'bien'  => $conClave,
            'grave' => $porInternet && !$conClave,
            'porque' => 'Sin esto, quien tenga la dirección entra y ve todo. En la '
                      . 'computadora del centro es cómodo; por internet la dirección se '
                      . 'sabe o se adivina.',
            'como'  => $conClave ? 'Listo.' : 'Activarlo en Datos del centro.',
        ];

        // ---- 5. Cuentas de verdad, una por persona ----
        $cuentas = (int) (Database::valor('SELECT COUNT(*) FROM usuarios WHERE activo = 1') ?? 0);
        $sinCambiar = (int) (Database::valor(
            'SELECT COUNT(*) FROM usuarios WHERE activo = 1 AND debe_cambiar_clave = 1'
        ) ?? 0);
        $puntos[] = [
            'clave' => 'cuentas',
            'que'   => 'Cada persona entra con su propia cuenta',
            'bien'  => $sinCambiar === 0,
            'grave' => false,
            'porque' => $cuentas === 1
                ? 'Hoy hay una sola cuenta. Mientras el panel lo use una sola persona '
                . 'está bien; el día que entre la psicóloga o recepción, cada una '
                . 'necesita la suya, o la auditoría no distingue quién hizo qué.'
                : "Hay $cuentas cuentas activas, y $sinCambiar todavía tiene(n) la clave "
                . 'provisional (el DNI), que no es un secreto: está en el carné y en la '
                . 'lista de asistencia.',
            'como'  => $sinCambiar === 0
                ? ($cuentas === 1
                    ? 'Listo por ahora. Las cuentas se crean desde la ficha de cada '
                    . 'persona, con el botón de la llave.'
                    : 'Listo: todas pusieron su propia clave.')
                : 'Esas personas tienen que entrar y cambiar su clave. Hasta que lo hagan, '
                . 'su sesión no sirve para nada más.',
        ];

        // ---- 6. El respaldo, saliendo ----
        $estado = self::estadoDelRespaldo();
        $puntos[] = [
            'clave' => 'respaldo',
            'que'   => 'Las copias salen de la computadora',
            'bien'  => $estado['bien'],
            'grave' => false,
            'porque' => 'Una copia en el mismo disco que la base no es una copia: un disco '
                      . 'malogrado o un virus que cifre el equipo se lleva las dos.',
            'como'  => $estado['como'],
        ];

        // ---- 7. Las credenciales, fuera del alcance del navegador ----
        $cfg = dirname(__DIR__) . '/config/config.php';
        $tieneCfg = is_file($cfg);
        $puntos[] = [
            'clave' => 'config',
            'que'   => 'Las credenciales están en su archivo y no en el programa',
            'bien'  => $tieneCfg,
            'grave' => !$tieneCfg,
            'porque' => 'La contraseña de la base vive en config/config.php, que no se sube '
                      . 'a GitHub. Si no está, el panel no arranca; si estuviera dentro del '
                      . 'programa, se subiría con él.',
            'como'  => $tieneCfg
                ? 'Listo. En el servidor hay que crear ese mismo archivo a mano, con los '
                . 'datos de la base de allá: no viaja con el programa, a propósito.'
                : 'Falta crearlo. Se copia config/config.ejemplo.php como '
                . 'config/config.php y se le ponen los datos de la base.',
        ];

        // ---- 8. Que ese archivo no se pueda leer desde el navegador ----
        //
        // Tener las credenciales en su archivo no sirve de nada si el
        // navegador las puede descargar. Acá las tapa el `.htaccess` de
        // `config/`, y se comprueba que exista — pero eso **solo vale en
        // Apache**: si el hosting corre Nginx, ese archivo se ignora y la
        // contraseña queda a un clic de distancia. Es la clase de detalle
        // que no se descubre hasta que ya pasó, así que el aviso lo dice
        // en vez de dar por buena una protección que depende del servidor
        // que haya del otro lado.
        $htaccess = dirname(__DIR__) . '/config/.htaccess';
        $tapado = is_file($htaccess);
        $apache = stripos((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''), 'apache') !== false;
        $puntos[] = [
            'clave' => 'config_tapado',
            'que'   => 'Las credenciales no se pueden abrir desde el navegador',
            'bien'  => $tapado,
            'grave' => !$tapado,
            'porque' => 'Sin eso, cualquiera que escriba la dirección de config/config.php '
                      . 'se descarga la contraseña de la base de datos.',
            'como'  => !$tapado
                ? 'Falta config/.htaccess con "Require all denied".'
                : ($apache
                    ? 'Listo: Apache lo tapa con config/.htaccess (devuelve 403).'
                    : 'Hay config/.htaccess, pero este servidor no parece ser Apache y '
                    . 'entonces ese archivo se ignora. En Nginx hay que agregar a la '
                    . 'configuración del sitio: location ^~ /config/ { deny all; } — y '
                    . 'después comprobarlo abriendo config/config.php en el navegador: '
                    . 'tiene que dar 403, no mostrar texto.'),
        ];

        $faltan = 0;
        foreach ($puntos as $p) {
            if (!$p['bien']) {
                $faltan++;
            }
        }

        return ['porInternet' => $porInternet, 'puntos' => $puntos, 'faltan' => $faltan];
    }

    /** ¿El pedido llegó por HTTPS? Mira también el proxy del hosting. */
    private static function porHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    /**
     * ¿Se está sirviendo por internet, o es la computadora del centro?
     *
     * Importa para graduar el aviso: en Laragon, MySQL sin contraseña no
     * es un problema y marcarlo en rojo enseña a ignorar los rojos.
     */
    private static function porInternet(): bool
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $host = (string) preg_replace('/:\d+$/', '', $host);
        if ($host === '' ) {
            return false;
        }
        foreach (['localhost', '127.0.0.1', '::1'] as $casa) {
            if ($host === $casa) {
                return false;
            }
        }
        // Las redes privadas tampoco son internet: 192.168.x, 10.x, 172.16-31.x
        if (preg_match('/^(192\.168\.|10\.|172\.(1[6-9]|2\d|3[01])\.)/', $host) === 1) {
            return false;
        }
        return !str_ends_with($host, '.local') && !str_ends_with($host, '.test');
    }

    /** Si root entra sin contraseña, la base no está protegida. */
    private static function rootEntraSinClave(): bool
    {
        $cfg = Database::config()['db'] ?? [];
        $host = (string) ($cfg['host'] ?? '127.0.0.1');
        $puerto = (int) ($cfg['puerto'] ?? 3306);
        try {
            new \PDO(
                "mysql:host=$host;port=$puerto",
                'root',
                '',
                [\PDO::ATTR_TIMEOUT => 3, \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Las bases que alcanza el usuario de la aplicación.
     *
     * Se pregunta a la base, no a la configuración: lo que importa es lo
     * que el usuario PUEDE tocar, y eso solo lo sabe MySQL. Los permisos
     * se acumulan —cada prueba contra una base desechable deja el suyo, y
     * borrar la base no lo borra— así que esto se desactualiza solo.
     *
     * @return list<string>
     */
    private static function basesQueAlcanza(): array
    {
        try {
            $filas = Database::todos(
                "SELECT DISTINCT TABLE_SCHEMA AS b FROM information_schema.SCHEMA_PRIVILEGES
                  WHERE GRANTEE = CONCAT('''', SUBSTRING_INDEX(CURRENT_USER(), '@', 1), '''@''',
                                         SUBSTRING_INDEX(CURRENT_USER(), '@', -1), '''')
                  ORDER BY b"
            );
            $bases = array_map(static fn (array $f): string => (string) $f['b'], $filas);
            return array_values(array_filter($bases, static fn (string $b): bool => $b !== ''));
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array{bien:bool, como:string} */
    private static function estadoDelRespaldo(): array
    {
        $parte = dirname(__DIR__) . '/respaldo/copias/estado.json';
        if (!is_file($parte)) {
            return ['bien' => false, 'como' => 'No encuentro el parte del respaldo. '
                . 'Correr respaldo\\respaldar.ps1 una vez a mano.'];
        }
        $j = json_decode((string) file_get_contents($parte), true);
        if (!is_array($j)) {
            return ['bien' => false, 'como' => 'El parte del respaldo no se puede leer.'];
        }
        $cuando = (string) ($j['fuera']['cuando'] ?? '');
        if ($cuando === '') {
            return ['bien' => false, 'como' => 'Ninguna copia ha salido de esta '
                . 'computadora. Revisar que exista respaldo\\clave.txt y que OneDrive '
                . 'esté con sesión iniciada.'];
        }
        $dias = (int) floor((time() - (int) strtotime($cuando)) / 86400);
        if ($dias > 2) {
            return ['bien' => false, 'como' => "La última copia salió hace $dias días "
                . '(' . $cuando . '). Suele ser que la computadora estuvo apagada a la '
                . 'hora de la tarea.'];
        }
        $ad = $j['adjuntos'] ?? null;
        $conAdjuntos = is_array($ad) && !empty($ad['fuera']);
        return [
            'bien' => true,
            'como' => "Listo: la última salió el $cuando"
                . ($conAdjuntos ? ', con los adjuntos clínicos incluidos.' : '.'),
        ];
    }
}
