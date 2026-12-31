<?php
declare(strict_types=1);

/**
 * API del panel.
 *
 *   GET    ?accion=coleccion&key=patients      -> {ok, version, value}
 *   PUT    ?accion=coleccion&key=patients      <- {version, value}
 *   POST   ?accion=login                       <- {usuario, clave}
 *   POST   ?accion=logout
 *   GET    ?accion=sesion                      -> estado de la sesión
 *   POST   ?accion=personal_pin                <- {pin} (cuentas personales)
 *   GET    ?accion=salud                       -> diagnóstico de conexión
 *
 * El panel guarda enviando el array completo de la colección. Para evitar
 * que dos personas trabajando a la vez se pisen los cambios, el PUT exige
 * la versión que se leyó: si no coincide, responde 409 y el panel recarga.
 */

require __DIR__ . '/../src/autoload.php';

use Centro\Auth;
use Centro\Colecciones;
use Centro\Database;
use Centro\Http;
use Centro\Movilidad;
use Centro\Repos\Bajas;
use Centro\Repos\Planes;

$accion = (string) ($_GET['accion'] ?? 'coleccion');

/* Con la clave prestada, la sesión solo sirve para cambiarla.
 *
 * La cuenta de alguien del equipo nace con su DNI como clave, y el DNI no
 * es un secreto: está en su carné, en su ficha y en la lista de
 * asistencia. Esa clave solo se aguanta si dura una entrada. Por eso el
 * bloqueo está acá, en el servidor, y no solo escondiendo pantallas: si
 * estuviera en el navegador, bastaría con no abrir el panel.
 *
 * Lo único que se deja pasar es lo imprescindible para poder cambiarla.
 */
const SIN_CLAVE_PROPIA_SE_PERMITE = ['salud', 'login', 'logout', 'sesion', 'credenciales'];

try {
    if (!in_array($accion, SIN_CLAVE_PROPIA_SE_PERMITE, true) && Auth::debeCambiarClave()) {
        Http::error(
            'Antes de usar el sistema tienes que cambiar la clave con la que entraste. '
          . 'Es la que te dio el centro y la conoce más de una persona.',
            403,
            ['debeCambiarClave' => true]
        );
    }

    switch ($accion) {
        case 'salud':
            Http::ok([
                'servidor' => Database::valor('SELECT VERSION()'),
                'base'     => Database::valor('SELECT DATABASE()'),
                'usuario'  => Database::valor('SELECT CURRENT_USER()'),
                'tablas'   => (int) Database::valor(
                    "SELECT COUNT(*) FROM information_schema.tables
                      WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
                ),
                // Qué versión del programa hay en el disco. El panel la
                // compara con la suya: una ventana abierta desde ayer
                // sigue corriendo el archivo viejo, y el botón Actualizar
                // trae los datos pero no el programa. Sin esto, la persona
                // busca un botón nuevo que su pantalla todavía no tiene.
                'panel'    => versionDelPanel(),
            ]);
            // no break: Http::ok() termina la ejecución

        case 'pedir_reinicio':
            // Sin sesión: es justo para quien no puede entrar.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            $c = Http::cuerpo();
            Http::ok(\Centro\Repos\Usuarios::pedirReinicio((string) ($c['usuario'] ?? '')));

        case 'pedidos_clave':
            Auth::exigir();
            if (!Auth::puede('usuarios.editar')) {
                Http::ok(['pedidos' => []]);
            }
            Http::ok(['pedidos' => \Centro\Repos\Usuarios::pedidosDeReinicio()]);
        case 'login':
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            $c = Http::cuerpo();
            $r = Auth::login((string) ($c['usuario'] ?? ''), (string) ($c['clave'] ?? ''));
            if (!$r['ok']) {
                Http::error($r['error'], 401);
            }
            Http::ok(['usuario' => $r['usuario']]);

        case 'credenciales':
            // Cambiar el propio usuario y/o clave, ya con la sesión abierta.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            $c = Http::cuerpo();
            $r = Auth::cambiarCredenciales(
                (string) ($c['claveActual'] ?? ''),
                (string) ($c['usuario'] ?? ''),
                (string) ($c['claveNueva'] ?? '')
            );
            if (!$r['ok']) {
                Http::error($r['error'], 400);
            }
            Http::ok(['usuario' => $r['usuario']]);

        case 'logout':
            Auth::logout();
            Http::ok();

        case 'sesion':
            $id = Auth::usuarioId();
            Http::ok([
                'autenticado'     => $id !== null,
                'loginRequerido'  => (int) (Database::valor(
                    'SELECT login_requerido FROM centro_config WHERE id = 1'
                ) ?? 0) === 1,
                'usuario'         => $id === null ? null : Auth::perfil($id),
            ]);

        case 'personal_pin':
            // La clave de las cuentas personales se comprueba aquí, contra
            // el hash. En el panel se comparaba en JavaScript contra el
            // valor en claro, que viajaba al navegador y salía también en
            // el JSON de la copia de seguridad.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            if ((int) (Database::valor('SELECT login_requerido FROM centro_config WHERE id = 1') ?? 0) === 1) {
                Auth::exigir();
            }
            $c = Http::cuerpo();
            // Quitar la clave olvidada. Solo puede hacerlo quien ya entró al
            // panel con su usuario y contraseña: esa es la puerta de verdad,
            // esta es una segunda tranca. Sin esto, olvidar la clave deja a
            // alguien fuera de sus propias cuentas para siempre.
            if (($c['quitar'] ?? false) === true) {
                Auth::exigir();
                if (!\Centro\Repos\PersonalConfig::quitarPin()) {
                    Http::error('No se pudo quitar la clave.', 400);
                }
                Http::ok(['quitada' => true]);
            }
            if (!\Centro\Repos\PersonalConfig::verificar((string) ($c['pin'] ?? ''))) {
                Http::error('Clave incorrecta.', 401);
            }
            Http::ok();

        case 'crear_usuario':
            // Dar de alta a alguien del equipo. La contraseña llega una vez
            // y se guarda con hash: nunca se puede volver a leer, solo
            // restablecer.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('usuarios.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => 'crear_usuario'], 'usuarios');
                Http::error('Solo un administrador puede crear usuarios.', 403);
            }
            try {
                $id = \Centro\Repos\Usuarios::crear(Http::cuerpo());
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok(['id' => $id]);

        case 'restablecer_clave':
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('usuarios.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => 'restablecer_clave'], 'usuarios');
                Http::error('Solo un administrador puede restablecer contraseñas.', 403);
            }
            $c = Http::cuerpo();
            try {
                $usuario = \Centro\Repos\Usuarios::restablecerClave(
                    (int) ($c['id'] ?? 0), (string) ($c['clave'] ?? '')
                );
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok(['usuario' => $usuario]);

        case 'crear_acceso':
            // El acceso de alguien que ya tiene ficha: profesional o
            // practicante. El usuario se arma con su nombre y la clave es
            // su DNI, marcada para cambiar al entrar.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('usuarios.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => 'crear_acceso'], 'usuarios');
                Http::error('Solo un administrador puede dar acceso al sistema.', 403);
            }
            $c = Http::cuerpo();
            try {
                $r = \Centro\Repos\Usuarios::crearAcceso(
                    (string) ($c['personaId'] ?? ''),
                    (string) ($c['rol'] ?? '')
                );
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok($r);

        /* Acceso para alguien que no tiene ficha de profesional ni de
           practicante (recepción, caja, administración): se busca o se
           crea su ficha por DNI y se le da la cuenta. */
        case 'acceso_persona_nueva':
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('usuarios.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => 'acceso_persona_nueva'], 'usuarios');
                Http::error('Solo un administrador puede dar acceso al sistema.', 403);
            }
            try {
                $r = \Centro\Repos\Usuarios::accesoPersonaNueva(Http::cuerpo());
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok($r);

        /* Cuántas veces entró cada persona y qué hizo. Es de quien
           administra el equipo: saber cuándo entró alguien y qué historias
           abrió es información sobre esa persona, no del centro. */
        case 'actividad_usuarios':
            Auth::exigir();
            if (!Auth::puede('usuarios.editar')) {
                Http::error('Solo quien administra el equipo puede ver esto.', 403);
            }
            if (isset($_GET['id'])) {
                Http::ok(['movimientos' => \Centro\Repos\Usuarios::movimientos((int) $_GET['id'])]);
            }
            Http::ok(['actividad' => \Centro\Repos\Usuarios::actividad()]);

        case 'roles':
            Auth::exigir();
            Http::ok(['roles' => \Centro\Repos\Usuarios::roles()]);

        case 'permisos':
            Auth::exigir();
            if (!Auth::puede('usuarios.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => $accion], 'roles');
                Http::error('Solo quien administra el equipo puede tocar los perfiles.', 403);
            }
            Http::ok(['permisos' => \Centro\Repos\Usuarios::permisos()]);

        /* Crear o cambiar un perfil. Los candados —que al administrador no
           se le quiten sus permisos, que no se borre un perfil con gente—
           van en el repositorio, no acá: esconder el botón no detiene a
           quien llame a la API a mano. */
        case 'guardar_perfil':
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('usuarios.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => $accion], 'roles');
                Http::error('Solo quien administra el equipo puede tocar los perfiles.', 403);
            }
            $d = Http::cuerpo();
            try {
                \Centro\Repos\Usuarios::guardarPerfil(
                    (string) ($d['clave'] ?? ''),
                    (string) ($d['nombre'] ?? ''),
                    (string) ($d['descripcion'] ?? ''),
                    array_values(array_filter((array) ($d['permisos'] ?? []), 'is_string'))
                );
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Auth::auditar('perfil.guardar', Auth::usuarioId(),
                ['clave' => $d['clave'] ?? ''], 'roles');
            Http::ok(['roles' => \Centro\Repos\Usuarios::roles()]);

        case 'borrar_perfil':
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('usuarios.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => $accion], 'roles');
                Http::error('Solo quien administra el equipo puede tocar los perfiles.', 403);
            }
            $d = Http::cuerpo();
            try {
                \Centro\Repos\Usuarios::borrarPerfil((string) ($d['clave'] ?? ''));
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Auth::auditar('perfil.borrar', Auth::usuarioId(),
                ['clave' => $d['clave'] ?? ''], 'roles');
            Http::ok(['roles' => \Centro\Repos\Usuarios::roles()]);

        /* Los permisos de UNA persona: lo que trae su perfil, lo que se le
           agregó y lo que se le quitó (db/41). Los candados —no tocarse a
           uno mismo, no quitarle al administrador sus llaves— viven en el
           repositorio, no acá. */
        case 'permisos_de_usuario':
        case 'guardar_permisos_usuario':
            Auth::exigir();
            if (!Auth::puede('usuarios.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => $accion], 'usuarios');
                Http::error('Solo quien administra el equipo puede ver o cambiar permisos.', 403);
            }
            try {
                if ($accion === 'permisos_de_usuario') {
                    Http::ok(\Centro\Repos\Usuarios::permisosDe((int) ($_GET['id'] ?? 0)));
                }
                if (Http::metodo() !== 'POST') {
                    Http::error('Método no permitido.', 405);
                }
                $c = Http::cuerpo();
                Http::ok(\Centro\Repos\Usuarios::guardarPermisosDe(
                    (int) ($c['id'] ?? 0),
                    is_array($c['permisos'] ?? null) ? $c['permisos'] : []
                ));
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }

        /* ---- Asistente de IA para la nota de sesión ----
           Solo propone: no guarda nada. Quien lo usa necesita poder
           escribir en la historia, y el paciente tiene que ser suyo (lo
           comprueba Asistente, igual que Historia). */
        case 'asistente_nota':
            Auth::exigir();
            if (Http::metodo() !== 'POST' || !Auth::puede('historia.editar')) {
                Http::error('Solo quien escribe en la historia clínica puede usar el asistente.', 403);
            }
            $c = Http::cuerpo();
            try {
                Http::ok(['propuesta' => \Centro\Asistente::propuestaDeNota(
                    (string) ($c['pacienteId'] ?? ''),
                    (string) ($c['notas'] ?? ''),
                    (string) ($c['fecha'] ?? '')
                )]);
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }

        // El modo gratuito: arma el texto (con los datos ya tapados) para
        // pegarlo en claude.ai. No llama a ningún servicio de pago.
        case 'asistente_copiar':
            Auth::exigir();
            if (Http::metodo() !== 'POST' || !Auth::puede('historia.editar')) {
                Http::error('Solo quien escribe en la historia clínica puede usar el asistente.', 403);
            }
            $c = Http::cuerpo();
            try {
                Http::ok(\Centro\Asistente::textoParaCopiar(
                    (string) ($c['pacienteId'] ?? ''),
                    (string) ($c['notas'] ?? ''),
                    (string) ($c['fecha'] ?? '')
                ));
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }

        case 'asistente_estado':
            Auth::exigir();
            Http::ok(['configurado' => \Centro\Asistente::configurado()]);

        /* ---- Primero se paga, después se atiende (db/42) ---- */

        // El panel de quien ve los pagos publica la deuda de cada paciente,
        // calculada con patientBalance(), que es la cuenta que vale.
        case 'publicar_deudas':
            Auth::exigir();
            if (Http::metodo() !== 'POST' || !Auth::puede('pagos.ver|pagos.propios')) {
                Http::error('Solo quien ve los pagos puede publicar las deudas.', 403);
            }
            $c = Http::cuerpo();
            try {
                $n = \Centro\Repos\Deudas::publicar(
                    is_array($c['deudas'] ?? null) ? $c['deudas'] : [],
                    is_array($c['citasPagadas'] ?? null) ? $c['citasPagadas'] : null
                );
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok(['conDeuda' => $n]);

        case 'deudas':
            Auth::exigir();
            if (!Auth::puede('citas.ver')) {
                Http::error('No tienes acceso a la agenda.', 403);
            }
            Http::ok(\Centro\Repos\Deudas::visibles());

        // Administración da el código para atender a un paciente que debe.
        case 'autorizar_atencion':
            Auth::exigir();
            if (Http::metodo() !== 'POST' || !Auth::puede('pagos.registrar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(), ['accion' => $accion], 'citas');
                Http::error('Solo administración o caja pueden autorizar una atención con deuda.', 403);
            }
            $c = Http::cuerpo();
            try {
                Http::ok(\Centro\Repos\Deudas::autorizar(
                    (string) ($c['pacienteId'] ?? ''), (string) ($c['motivo'] ?? '')
                ));
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }

        // La profesional escribe el código que le dictaron.
        case 'usar_autorizacion':
            Auth::exigir();
            if (Http::metodo() !== 'POST' || !Auth::puede('citas.editar')) {
                Http::error('No puedes cerrar atenciones.', 403);
            }
            $c = Http::cuerpo();
            try {
                \Centro\Repos\Deudas::usar(
                    (string) ($c['pacienteId'] ?? ''),
                    (string) ($c['codigo'] ?? ''),
                    (string) ($c['citaId'] ?? '')
                );
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok([]);

        /* ---- Mi ficha: la profesional, dentro de su cuenta ---- */
        case 'mi_ficha':
        case 'guardar_mi_ficha':
            Auth::exigir();
            $pid = Auth::personaId();
            // Vista previa: quien administra al equipo puede MIRAR la ficha
            // de otra. Solo al leer; guardar sigue siendo cada quien la suya.
            if ($accion === 'mi_ficha' && (string) ($_GET['de'] ?? '') !== '') {
                if (!Auth::puede('profesionales.editar')) {
                    Http::error('Solo administración puede ver la ficha de otra persona.', 403);
                }
                $otra = Database::valor('SELECT id FROM personas WHERE uid = ?', [(string) $_GET['de']]);
                $pid = $otra === null ? null : (int) $otra;
            }
            if ($pid === null || Database::valor(
                'SELECT 1 FROM profesionales WHERE persona_id = ?', [$pid]) === null) {
                Http::error('Esta cuenta no es de una profesional del centro.', 403);
            }
            if ($accion === 'mi_ficha') {
                Http::ok([
                    'centro' => (string) (Database::valor(
                        'SELECT COALESCE(NULLIF(nombre_comercial, ""), razon_social)
                           FROM centro_config WHERE id = 1') ?? 'Centro Psicológico'),
                    'ficha'  => \Centro\Repos\EnlacesProfesional::ficha($pid),
                ]);
            }
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            try {
                Database::transaccion(static function () use ($pid): void {
                    \Centro\Repos\EnlacesProfesional::guardarFicha($pid, Http::cuerpo());
                });
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok(['nombre' => (string) Database::valor(
                'SELECT nombre_completo FROM personas WHERE id = ?', [$pid])]);

        /* El enlace con el que una profesional completa su ficha y su
           horario. La clave se devuelve una sola vez. */
        case 'enlace_profesional':
        case 'enlaces_profesional':
            Auth::exigir();
            if (!Auth::puede('profesionales.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => $accion], 'profesionales');
                Http::error('No tienes permiso para tocar las fichas del equipo.', 403);
            }
            if ($accion === 'enlaces_profesional') {
                Http::ok(['enlaces' => \Centro\Repos\EnlacesProfesional::ultimos()]);
            }
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            $c = Http::cuerpo();
            try {
                Http::ok(\Centro\Repos\EnlacesProfesional::generar(
                    (string) ($c['personaId'] ?? ''),
                    (int) ($c['dias'] ?? 7),
                    (string) ($c['mensaje'] ?? '')
                ));
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }

        case 'invitar_practicante':
            // Genera el enlace con el que un practicante llena su ficha.
            // La clave se devuelve una sola vez: después queda su hash.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('practicantes.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => 'invitar_practicante'], 'practicantes');
                Http::error('No tienes permiso para dar de alta practicantes.', 403);
            }
            try {
                $r = \Centro\Repos\InvitacionesPracticante::invitar(Http::cuerpo());
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok($r);

        case 'anular_invitacion':
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('practicantes.editar')) {
                Http::error('No tienes permiso para anular invitaciones.', 403);
            }
            try {
                \Centro\Repos\InvitacionesPracticante::anular(
                    (string) (Http::cuerpo()['id'] ?? '')
                );
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok([]);


        /* Sacar de la lista una invitación terminada. El candado —no
           borrar la de alguien que sigue registrado— vive en el
           repositorio, no acá. */
        case 'borrar_invitacion':
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('practicantes.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => $accion], 'practicante_invitacion');
                Http::error('No tienes permiso para tocar las invitaciones.', 403);
            }
            $d = Http::cuerpo();
            try {
                \Centro\Repos\InvitacionesPracticante::borrar((string) ($d['id'] ?? ''));
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Auth::auditar('invitacion.borrar', Auth::usuarioId(),
                ['uid' => $d['id'] ?? ''], 'practicante_invitacion');
            Http::ok();
        case 'asignar_prueba':
            // Le asigna una prueba a un paciente y devuelve el enlace para
            // mandárselo. La clave del enlace se muestra una sola vez: después
            // queda guardada con hash y ya no se puede volver a leer.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('historia.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(), ['accion' => $accion]);
                Http::error('Tu usuario no puede hacer esto.', 403);
            }
            $c = Http::cuerpo();
            try {
                $r = \Centro\Repos\PruebaAplicaciones::asignar(
                    (string) ($c['prueba'] ?? ''),
                    (string) ($c['paciente'] ?? ''),
                    isset($c['profesional']) ? (string) $c['profesional'] : null,
                    isset($c['dias']) ? (int) $c['dias'] : null
                );
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            // La dirección de esta PC dentro de la red. Hace falta porque el
            // panel arma el enlace con la dirección que tiene en la barra, y
            // en el centro esa es "localhost": en el celular del paciente
            // localhost es su propio teléfono y el enlace no abre.
            $r['ipLocal'] = ipDeLaRed();
            Http::ok($r);

        case 'enlace_prueba':
            // Vuelve a generar el enlace de una prueba que sigue pendiente.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('historia.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(), ['accion' => $accion]);
                Http::error('Tu usuario no puede hacer esto.', 403);
            }
            $c = Http::cuerpo();
            try {
                $r = \Centro\Repos\PruebaAplicaciones::regenerarToken(
                    (string) ($c['id'] ?? ''),
                    isset($c['dias']) ? (int) $c['dias'] : null
                );
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok($r + ['ipLocal' => ipDeLaRed()]);

        case 'entregar_material':
            // Le deja material a un paciente y devuelve el enlace para
            // mandárselo. La clave se muestra una sola vez.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('historia.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => 'entregar_material'], 'material_entrega');
                Http::error('Tu usuario no puede entregar material a los pacientes.', 403);
            }
            $c = Http::cuerpo();
            try {
                $r = \Centro\Repos\MaterialEntregas::entregar(
                    (string) ($c['paciente'] ?? ''),
                    (array) ($c['materiales'] ?? []),
                    isset($c['profesional']) ? (string) $c['profesional'] : null,
                    isset($c['dias']) ? (int) $c['dias'] : null,
                    (string) ($c['titulo'] ?? ''),
                    (string) ($c['mensaje'] ?? ''),
                    (string) ($c['via'] ?? 'enlace')
                );
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok($r + ['ipLocal' => ipDeLaRed()]);

        case 'enlace_material':
            // Vuelve a generar el enlace de una entrega que sigue vigente.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('historia.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(), ['accion' => $accion]);
                Http::error('Tu usuario no puede hacer esto.', 403);
            }
            $c = Http::cuerpo();
            try {
                $r = \Centro\Repos\MaterialEntregas::regenerarToken(
                    (string) ($c['id'] ?? ''),
                    isset($c['dias']) ? (int) $c['dias'] : null
                );
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok($r + ['ipLocal' => ipDeLaRed()]);

        case 'eliminar_material':
            // Sacar un material de la biblioteca y borrarlo del disco.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('config.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => 'eliminar_material'], 'materiales');
                Http::error('Solo quien administra el centro puede borrar material.', 403);
            }
            try {
                \Centro\Repos\Materiales::eliminar((string) (Http::cuerpo()['id'] ?? ''));
            } catch (RuntimeException $e) {
                Http::error($e->getMessage(), 400);
            }
            Http::ok(['eliminado' => true]);

        case 'firmar_evolucion':
            // Firmar cierra la nota para siempre, así que exige el mismo
            // permiso que escribirla y deja rastro en la auditoría.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('historia.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => $accion], 'hc_evoluciones');
                Http::error('No tiene permiso para firmar notas de evolución.', 403);
            }
            $cuerpo = Http::cuerpo();
            $r = \Centro\Repos\Historia::firmarEvolucion(
                (string) ($cuerpo['id'] ?? ''), (int) Auth::usuarioId()
            );
            if (!$r['ok']) {
                Http::error($r['error'], 409);
            }
            Auth::auditar('EVOLUCION_FIRMADA', Auth::usuarioId(),
                ['evolucion' => $cuerpo['id'] ?? '', 'paciente' => $cuerpo['paciente'] ?? ''],
                'hc_evoluciones');
            Http::ok(['ok' => true]);

        case 'listo_para_internet':
            // El repaso antes de salir a internet. En Laragon varias cosas
            // que afuera son un agujero aca son lo normal, y ninguna avisa.
            // Esto las comprueba y dice que hacer, en vez de dejarlo en una
            // lista que alguien tiene que acordarse de repasar el dia de la
            // mudanza.
            Auth::exigir();
            if (!Auth::puede('config.editar')) {
                Http::error('Esto lo revisa el administrador.', 403);
            }
            Http::ok(\Centro\ListoParaInternet::revisar());
            break;

        case 'solicitar_baja':
            // Quien no puede ejecutar bajas las pide: la fila se marca
            // eliminada —le desaparece de su pantalla, porque si siguiera
            // viéndola pensaría que no se hizo— y queda la solicitud para
            // el administrador, que es quien va a llamarlo.
            //
            // Quien SÍ puede ejecutar no pasa por acá: borra desde la
            // conciliación de siempre. Mandarlo igual a la bandeja le
            // haría pedirse permiso a sí mismo.
            Auth::exigir();
            $c = Http::cuerpo();
            $r = Bajas::pedir(
                (string) ($c['coleccion'] ?? ''),
                (string) ($c['uid'] ?? ''),
                (string) ($c['rotulo'] ?? ''),
                (string) ($c['motivo'] ?? '')
            );
            if (!$r['ok']) {
                Http::error((string) $r['error'], 400);
            }
            Http::ok(['uid' => $r['uid']]);
            break;

        case 'restos_de_baja':
            // Citas y pagos de pacientes ya eliminados: verlos (GET) o, si
            // eran registros de prueba, darlos de baja también (POST).
            Auth::exigir();
            if (!Bajas::puedeEjecutar() || !Auth::puede('pagos.registrar')) {
                Http::error('Esto lo resuelve el administrador.', 403);
            }
            if (Http::metodo() === 'POST') {
                Http::ok(\Centro\Repos\RestosDeBaja::borrar((string) (Http::cuerpo()['id'] ?? '')));
            }
            Http::ok(['lista' => \Centro\Repos\RestosDeBaja::lista()]);

        case 'bajas_pendientes':
            // La bandeja. Trae el teléfono de quien pidió cada baja, no
            // solo su nombre: esto se resuelve llamando al profesional, y
            // buscar su número en otra pestaña es lo que hace que la
            // bandeja no se use.
            Auth::exigir();
            if (!Bajas::puedeEjecutar()) {
                Http::error('Esto lo resuelve el administrador.', 403);
            }
            Http::ok(['solicitudes' => Bajas::pendientes()]);
            break;

        case 'resolver_baja':
            // El administrador confirma la baja o devuelve la fila.
            // Confirmar no toca la tabla de origen —ya está marcada desde
            // que se pidió—; devolver le quita la fecha de borrado y la
            // fila reaparece donde estaba.
            Auth::exigir();
            $c = Http::cuerpo();
            $r = Bajas::resolver(
                (string) ($c['uid'] ?? ''),
                (bool) ($c['confirmar'] ?? false),
                (string) ($c['nota'] ?? '')
            );
            if (!$r['ok']) {
                Http::error((string) $r['error'], 403);
            }
            Http::ok(['hecho' => $r['hecho']]);
            break;

        case 'movilidad_sillas':
            // A cuántos km queda un pedido de sillas. El monto lo pone el
            // panel, porque cambia con la cantidad de sillas. Con 'soloUbicar' solo busca un punto: así se fija
            // en Ajustes de dónde salen las sillas.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (Auth::usuarioId() !== null && !Auth::puede('pagos.ver')) {
                Http::error('No tienes acceso al alquiler de sillas.', 403);
            }
            $c = Http::cuerpo();
            $p = Movilidad::ubicar(mb_substr((string) ($c['ubicacion'] ?? ''), 0, 500),
                mb_substr((string) ($c['direccion'] ?? ''), 0, 300), mb_substr((string) ($c['distrito'] ?? ''), 0, 100));
            if ($p === null) {
                Http::error('No se encontró esa ubicación. Pídele su ubicación por WhatsApp y pégala en el campo del GPS.', 404);
            }
            if (!empty($c['soloUbicar'])) {
                Http::ok(['punto' => $p]);
            }
            $o = Movilidad::origen();
            if ($o === null) {
                Http::error('Falta decir de dónde salen las sillas: ponlo en Ajustes, al final de esta pantalla.', 409);
            }
            $d = Movilidad::distancia($o, $p);
            Http::ok(['punto' => $p, 'origen' => ['lat' => $o['lat'], 'lng' => $o['lng']]] + $d);
            break;

        case 'planes':
            // La bandeja de planes. Administración ve los de todo el
            // centro; la profesional, los de sus pacientes.
            Auth::exigir();
            if (Auth::usuarioId() !== null && !Auth::puede('pacientes.ver')) {
                Http::error('No tienes acceso a los pacientes.', 403);
            }
            Http::ok(['planes' => Planes::listar(), 'puedeActivar' => Planes::puedeActivar()]);
            break;

        case 'sugerir_plan':
            // La profesional deja el plan para que administración le ponga
            // precio y lo active. Sin precio a propósito: eso no es suyo.
            Auth::exigir();
            if (Auth::usuarioId() !== null && !Auth::puede('pacientes.ver')) {
                Http::error('No tienes acceso a los pacientes.', 403);
            }
            $r = Planes::sugerir(Http::cuerpo());
            if (!$r['ok']) {
                Http::error((string) $r['error'], 400);
            }
            Http::ok($r);
            break;

        case 'resolver_plan':
            // «Activado» lo marca el panel DESPUÉS de abrir el paquete por
            // el camino de siempre; «Descartado» cierra la sugerencia.
            Auth::exigir();
            $c = Http::cuerpo();
            $r = Planes::resolver(
                (string) ($c['uid'] ?? ''),
                (string) ($c['estado'] ?? ''),
                (string) ($c['nota'] ?? '')
            );
            if (!$r['ok']) {
                Http::error((string) $r['error'], 403);
            }
            Http::ok($r);
            break;

        case 'pendientes_historia':
            // Cuántas atenciones se dieron sin que nadie escribiera nada.
            // Lo cuenta el servidor porque el panel solo tiene en memoria
            // la historia que está abierta, y el aviso tiene que hablar de
            // todas: justamente las que nadie abre son las que faltan.
            Auth::exigir();
            if (!Auth::puede('historia.ver')) {
                Http::error('No tiene permiso para ver historias.', 403);
            }
            // La primera atención queda registrada en la propia historia
            // clínica (motivo, antecedentes, plan): si ya está escrita, no
            // se le pide además una nota. Misma regla que sesionesSinNota().
            $primera = "EXISTS (SELECT 1 FROM historias_clinicas hc
                                  JOIN hc_episodios ep ON ep.historia_id = hc.id
                                 WHERE hc.paciente_id = c.paciente_id
                                   AND TRIM(CONCAT(COALESCE(ep.motivo_consulta, ''),
                                                   COALESCE(ep.anamnesis, ''))) <> '')
                        AND NOT EXISTS (SELECT 1 FROM citas antes
                                         WHERE antes.paciente_id = c.paciente_id
                                           AND antes.estado = 'Completada'
                                           AND antes.eliminado_en IS NULL
                                           AND (antes.inicio < c.inicio
                                                OR (antes.inicio = c.inicio AND antes.id < c.id)))";
            $filas = Database::todos(
                'SELECT per.uid AS paciente, per.nombre_completo AS nombre,
                        COUNT(*) AS atenciones,
                        SUM(ev.id IS NULL AND NOT (' . $primera . ')) AS sin_nota,
                        MIN(CASE WHEN ev.id IS NULL AND NOT (' . $primera . ')
                                 THEN DATE(c.inicio) END) AS mas_antigua
                   FROM citas c
                   JOIN personas per ON per.id = c.paciente_id
                   JOIN pacientes fic ON fic.persona_id = c.paciente_id
                   LEFT JOIN hc_evoluciones ev ON ev.cita_id = c.id
                  WHERE c.estado = ? AND c.eliminado_en IS NULL
                    AND (? = 1 OR (c.profesional_id = ? AND fic.profesional_id = c.profesional_id))
                  GROUP BY per.uid, per.nombre_completo
                 HAVING sin_nota > 0
                  ORDER BY sin_nota DESC',
                // La profesional ve solo las atenciones que dio ella y de
                // pacientes que siguen siendo suyos: si pasaron a otra, ya
                // no puede abrir esa historia.
                ['Completada', Auth::veTodoElCentro() ? 1 : 0, Auth::personaId() ?? -1]
            );
            Http::ok(['ok' => true, 'pacientes' => array_map(static fn($f) => [
                'paciente'   => (string) $f['paciente'],
                'nombre'     => (string) $f['nombre'],
                'atenciones' => (int) $f['atenciones'],
                'sinNota'    => (int) $f['sin_nota'],
                'masAntigua' => (string) ($f['mas_antigua'] ?? ''),
            ], $filas)]);

        case 'paquete_en_espera':
        case 'paquete_reactivar':
            // Pausar un paquete no es cerrarlo: el dinero y las sesiones
            // quedan como están. Va por acción propia porque cambia el
            // estado de una fila concreta, no la colección entera.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('pacientes.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => $accion], 'paciente_paquetes');
                Http::error('No tiene permiso para cambiar paquetes.', 403);
            }
            $cuerpo = Http::cuerpo();
            $paq    = (string) ($cuerpo['paquete'] ?? '');
            $r = $accion === 'paquete_reactivar'
                ? \Centro\Repos\Pacientes::reactivar($paq)
                : \Centro\Repos\Pacientes::ponerEnEspera($paq, (string) ($cuerpo['nota'] ?? ''));
            if (!$r['ok']) { Http::error($r['error'], 409); }
            Auth::auditar($accion === 'paquete_reactivar' ? 'PAQUETE_REACTIVADO' : 'PAQUETE_EN_ESPERA',
                Auth::usuarioId(), ['paquete' => $paq], 'paciente_paquetes');
            Http::ok(['ok' => true]);

        case 'pagar_gasto':
        case 'deshacer_pago_gasto':
            // El alquiler, la luz y el internet se pagan todos los meses.
            // Va por acción propia y no con la colección entera porque es
            // una operación puntual: la clave única (gasto, mes) de la
            // base impide pagar dos veces el mismo mes aunque haya dos
            // pantallas abiertas, y eso una conciliación no lo garantiza.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('config.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => $accion], 'gasto_pagos');
                Http::error('No tiene permiso para registrar gastos.', 403);
            }
            $cuerpo  = Http::cuerpo();
            $gasto   = (string) ($cuerpo['gasto'] ?? '');
            $periodo = (string) ($cuerpo['periodo'] ?? '');
            if ($accion === 'deshacer_pago_gasto') {
                $r = \Centro\Repos\Gastos::deshacerMes($gasto, $periodo);
                if (!$r['ok']) { Http::error($r['error'], 409); }
                Auth::auditar('GASTO_PAGO_DESHECHO', Auth::usuarioId(),
                    ['gasto' => $gasto, 'periodo' => $periodo], 'gasto_pagos');
                Http::ok(['ok' => true]);
            }
            $r = \Centro\Repos\Gastos::pagarMes(
                $gasto, $periodo,
                (string) ($cuerpo['fecha'] ?? ''),
                (float) ($cuerpo['monto'] ?? 0),
                (string) ($cuerpo['nota'] ?? '')
            );
            if (!$r['ok']) { Http::error($r['error'], 409); }
            Auth::auditar('GASTO_PAGADO', Auth::usuarioId(),
                ['gasto' => $gasto, 'periodo' => $periodo,
                 'monto' => $cuerpo['monto'] ?? 0], 'gasto_pagos');
            Http::ok(['ok' => true]);

        case 'numero_recibo':
            // El número de un recibo no lo puede calcular el panel: dos
            // pantallas abiertas sacarían el mismo "último + 1". Lo
            // entrega el servidor, de a uno, y una vez entregado se gastó
            // —aunque el pago se cancele después—, porque reutilizarlo
            // pondría dos pagos distintos bajo el mismo papel.
            if (Http::metodo() !== 'POST') {
                Http::error('Método no permitido.', 405);
            }
            Auth::exigir();
            if (!Auth::puede('pagos.registrar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
                    ['accion' => $accion], 'correlativos');
                Http::error('No tiene permiso para registrar pagos.', 403);
            }
            $cuerpo = Http::cuerpo();
            // El año del PAGO, no el de la atención: un recibo es de
            // cuando se entregó la plata. Si no viene, el de hoy.
            $anio = preg_match('/^\d{4}$/', (string) ($cuerpo['anio'] ?? ''))
                ? (string) $cuerpo['anio']
                : date('Y');
            // Serie propia, con su propia letra. La constancia de
            // liquidacion a un profesional y el recibo de un paciente son
            // documentos distintos, y hasta la migracion 40 compartian la
            // letra R: con los pagos numerados R-2026-00001..37, la
            // siguiente liquidacion habria sacado un R- ya usado y el
            // INSERT habria reventado contra el indice unico de
            // pagos.numero_recibo. L de liquidacion, y cada serie corre
            // por su lado.
            Http::ok(['ok' => true,
                'numero' => \Centro\Correlativos::formateado('liquidacion', 'L', $anio)]);

        case 'laboral_enlace':
        case 'laboral_estado':
        case 'laboral_respuestas':
            // Pruebas laborales por enlace (db/56). Las ve y las crea quien
            // hace informes: es el mismo permiso de la pestaña.
            Auth::exigir();
            if (!Auth::puede('informes.editar')) {
                Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(), ['accion' => $accion], 'laboral_enlaces');
                Http::error('No tiene permiso para las evaluaciones laborales.', 403);
            }
            if ($accion === 'laboral_enlace') {
                if (Http::metodo() !== 'POST') {
                    Http::error('Método no permitido.', 405);
                }
                $c = Http::cuerpo();
                $token = \Centro\Laborales::crearEnlace((string) ($c['uid'] ?? ''), (string) ($c['prueba'] ?? ''), Auth::usuarioId());
                Http::ok(['token' => $token, 'dias' => \Centro\Laborales::DIAS_DE_VIGENCIA]);
            }
            if ($accion === 'laboral_estado') {
                Http::ok(['enlaces' => \Centro\Laborales::estado()]);
            }
            Http::ok(['respuestas' => \Centro\Laborales::respuestas((string) ($_GET['uid'] ?? ''))]);

        case 'coleccion':
            manejarColeccion();

        default:
            Http::error('Acción desconocida: ' . $accion, 404);
    }
} catch (\Centro\AvisoAlUsuario $e) {
    Http::error($e->getMessage(), 409, ['aviso' => true]);
} catch (\Centro\VaciadoSospechoso $e) {
    // Esto no es un error interno: es un aviso para quien está delante
    // de la pantalla, y tiene que leerlo tal cual, con debug o sin él.
    error_log('[api] vaciado frenado: ' . $e->getMessage());
    Http::error($e->getMessage(), 409);
} catch (Throwable $e) {
    $debug = (bool) (Database::config()['debug'] ?? false);
    error_log('[api] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    Http::error(
        $debug ? $e->getMessage() : 'Error interno del servidor. Revisa el log de PHP.',
        500,
        $debug ? ['detalle' => $e->getFile() . ':' . $e->getLine()] : []
    );
}

/**
 * Corta la petición si quien entró no tiene permiso para esta sección.
 *
 * Los intentos rechazados quedan anotados: si alguien anda probando lo que
 * no le toca, se ve en el registro de auditoría.
 */
/**
 * La versión del programa que hay en el disco.
 *
 * Se lee del propio `index.html`, de la constante `PANEL_VERSION`, para
 * no tener que mantener el número en dos sitios —que es la forma segura
 * de que se desincronicen—. Solo se mira el final del archivo, que es
 * donde está, en vez de cargar más de un mega en memoria.
 */
function versionDelPanel(): array
{
    $ruta = __DIR__ . '/../index.html';
    if (!is_file($ruta)) {
        return ['version' => '', 'modificado' => null];
    }
    $version = '';
    $f = fopen($ruta, 'rb');
    if ($f !== false) {
        fseek($f, max(0, filesize($ruta) - 65536));
        $cola = (string) fread($f, 65536);
        fclose($f);
        if (preg_match("/PANEL_VERSION\s*=\s*'([^']*)'/", $cola, $m) === 1) {
            $version = $m[1];
        }
    }
    return [
        'version'    => $version,
        'modificado' => date('c', (int) filemtime($ruta)),
    ];
}

function comprobarPermiso(string $clave, bool $escribe): void
{
    // Las cuentas personales guardan a quién pertenece cada movimiento, así
    // que cada usuario ve las suyas y solo las suyas: eso lo resuelve el
    // repositorio al consultar, no hace falta un permiso aparte.
    if (Colecciones::esDeCadaUsuario($clave)) {
        return;
    }

    $permiso = Colecciones::permiso($clave, $escribe);
    if ($permiso === null || Auth::puede($permiso)) {
        return;
    }

    Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(),
        ['seccion' => $clave, 'permiso' => $permiso, 'escribe' => $escribe], 'usuarios');
    Http::error(
        $escribe
            ? 'Tu usuario no puede modificar esta sección. Pídeselo a quien administra el sistema.'
            : 'Tu usuario no tiene acceso a esta sección.',
        403
    );
}

/**
 * La IP de esta computadora dentro de la red local, o null si no se puede
 * averiguar. Sirve para proponerle al psicólogo una dirección que el celular
 * del paciente sí pueda abrir mientras el sistema no esté en internet.
 */
function ipDeLaRed(): ?string
{
    $ip = gethostbyname(gethostname());
    // gethostbyname devuelve el nombre tal cual si no resuelve.
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return null;
    }
    return str_starts_with($ip, '127.') ? null : $ip;
}

function manejarColeccion(): never
{
    $clave = (string) ($_GET['key'] ?? '');
    if (!Colecciones::valida($clave)) {
        Http::error('Clave de colección inválida.', 400);
    }
    $repo = Colecciones::para($clave);
    if ($repo === null) {
        Http::error('Colección desconocida: ' . $clave, 404);
    }

    // Si el centro activó el acceso con clave, todo exige sesión salvo lo
    // mínimo que la pantalla de login necesita para dibujarse.
    $loginRequerido = (int) (Database::valor('SELECT login_requerido FROM centro_config WHERE id = 1') ?? 0) === 1;
    // Estas dos se pueden LEER sin sesión: la pantalla de acceso no se
    // puede dibujar sin ellas. Escribirlas es otra cosa, y sí pide permiso.
    $publicasParaLeer = ['authConfig', 'centerInfo'];

    $escribe = Http::metodo() !== 'GET';

    if (Http::metodo() !== 'GET' && Http::metodo() !== 'PUT' && Http::metodo() !== 'POST') {
        Http::error('Método no permitido.', 405);
    }

    if ($loginRequerido && ($escribe || !in_array($clave, $publicasParaLeer, true))) {
        Auth::exigir();
    }

    // El permiso se comprueba aquí, del lado del servidor. Esconder un
    // botón en la pantalla no protege nada: quien sepa pedir la dirección
    // igual recibe los datos.
    if ($loginRequerido && ($escribe || !in_array($clave, $publicasParaLeer, true))) {
        comprobarPermiso($clave, $escribe);
    }

    // Quién abrió la historia clínica de quién. Es la pregunta que se hace
    // cuando hay un reclamo, y «no se registra» es la peor respuesta posible.
    //
    // Va DESPUÉS de comprobar sesión y permiso, a propósito: un intento
    // rechazado no es una lectura, y mezclarlo acá haría que «quién vio
    // esta historia» devolviera gente que nunca llegó a verla. Lo que sí
    // se rechazó queda en PERMISO_DENEGADO, que es su propio renglón.
    // Y solo las lecturas: el guardado ya deja su propio rastro.
    if (str_starts_with($clave, 'historia_') && !$escribe) {
        Auth::auditar('HISTORIA_ABIERTA', Auth::usuarioId(),
            ['paciente' => substr($clave, strlen('historia_'))], 'historias_clinicas');
    }

    if (!$escribe) {
        Http::ok(['version' => $repo->version(), 'value' => $repo->leer()]);
    }

    $cuerpo = Http::cuerpo();
    if (!array_key_exists('value', $cuerpo)) {
        Http::error('Falta el campo "value".', 400);
    }

    $actual  = $repo->version();
    $enviada = isset($cuerpo['version']) ? (int) $cuerpo['version'] : null;

    // Bloqueo optimista: solo se comprueba si el cliente dice qué versión
    // leyó. La historia clínica se identifica por paciente y no comparte
    // contador, así que no lo aplica.
    if ($enviada !== null && $actual > 0 && $enviada !== $actual) {
        Http::error(
            'Otra persona guardó cambios en esta sección mientras trabajabas. '
            . 'Se recargarán los datos actualizados para no perder su trabajo.',
            409,
            ['version' => $actual, 'value' => $repo->leer()]
        );
    }

    // Lo que la persona confirmó que elimina (ver Repositorio::noVaciarTodo).
    \Centro\Repositorio::$bajasConfirmadas = array_values(array_unique(array_filter(
        (array) ($cuerpo['bajas'] ?? []), static fn($x) => is_string($x) && $x !== '')));

    Database::transaccion(static function () use ($repo, $cuerpo): void {
        $repo->guardar($cuerpo['value']);
    });

    // Qué hizo cada quien: es lo que responde «¿para qué entró?» en su
    // ventana de acceso. Solo lo que se guardó bien.
    if (Auth::usuarioId() !== null) {
        Auth::auditar('GUARDADO', Auth::usuarioId(), str_starts_with($clave, 'historia_')
            ? ['coleccion' => 'historia', 'paciente' => substr($clave, strlen('historia_'))]
            : ['coleccion' => $clave], 'usuarios');
    }

    Http::ok(['version' => $repo->version()]);
}
