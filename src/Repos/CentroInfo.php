<?php
declare(strict_types=1);

namespace Centro\Repos;

use Centro\Database;
use Centro\Repositorio;

/**
 * Colección 'centerInfo' (objeto, no lista).
 *
 * El token de apiperu.dev NO se devuelve al navegador: vive en la tabla
 * `integraciones` y lo usa el proxy del servidor (api/dni.php). En el
 * prototipo viaja dentro del JSON del panel, así que cualquiera con acceso
 * a la pantalla podía leerlo desde la consola.
 */
final class CentroInfo extends Repositorio
{
    public function clave(): string
    {
        return 'centerInfo';
    }

    public function leer(): array
    {
        $c = Database::uno('SELECT * FROM centro_config WHERE id = 1') ?? [];
        return [
            // La razón social, con su S.A.C.: es la que acompaña al RUC
            // en informes, contratos y recibos.
            'name'                => (string) ($c['razon_social'] ?? 'Centro Psicológico'),
            // Con el que lo conoce la gente. Va en las páginas donde entra
            // el paciente: un niño que abre su prueba no tiene por qué
            // leer «S.A.C.».
            'nombreComercial'     => (string) ($c['nombre_comercial'] ?? ''),
            'address'             => (string) ($c['direccion'] ?? ''),
            'phone'               => (string) ($c['telefono'] ?? ''),
            // Por acá le escriben los colegios y las empresas. Estaba en
            // la base desde el principio y nadie lo leía.
            'email'               => (string) ($c['email'] ?? ''),
            'ruc'                 => (string) ($c['ruc'] ?? ''),
            'slogan'              => (string) ($c['lema'] ?? ''),
            // El nombre que el Gobierno le pone al año. Va arriba de
            // cada documento oficial y cambia cada enero por decreto,
            // así que se edita desde Datos del centro y no se escribe
            // dentro del programa.
            'lemaAnio'            => (string) ($c['lema_anio'] ?? ''),
            // El texto corto que ve el paciente en las páginas públicas:
            // su prueba, su tarea para la casa. Va en la base y no en el
            // programa porque es la voz del centro, y cambiarla no puede
            // depender de que alguien edite un archivo.
            'mensajePacientes'    => (string) ($c['mensaje_pacientes'] ?? ''),
            // ¿Esos enlaces piden además el documento del paciente?
            'pedirDocumento'      => (int) ($c['pedir_documento'] ?? 0) === 1,
            // Quién responde por el centro y por los datos de los pacientes.
            // Va en el consentimiento informado, que debe identificarlo con
            // nombre y documento (Ley 29733 y su Reglamento).
            'titular_nombre'      => (string) ($c['titular_nombre'] ?? ''),
            'titular_documento'   => (string) ($c['titular_documento'] ?? ''),
            'titular_cargo'       => (string) ($c['titular_cargo'] ?? ''),
            'titular_colegiatura' => (string) ($c['titular_colegiatura'] ?? ''),
            'paymentMethods'      => (string) ($c['medios_pago'] ?? ''),
            // Salas fijas de videollamada: se guardan una vez y se reúsan en
            // cada cita virtual, sin tener que crearlas de nuevo cada vez.
            'zoomSala'            => (string) ($c['sala_zoom'] ?? ''),
            'meetSala'            => (string) ($c['sala_meet'] ?? ''),
            // Dirección con la que se arman los enlaces que se envían al
            // paciente. Sin esto salen con "localhost", que en el celular del
            // paciente apunta a su propio teléfono y no abre nunca.
            'publicUrl'           => (string) ($c['url_publica'] ?? ''),
            'reminderMinutes'     => (int) ($c['minutos_recordatorio'] ?? 10),
            'sessionMinutes'      => (int) ($c['minutos_sesion'] ?? 60),
            'rescheduleHours'     => (int) ($c['horas_reprogramacion'] ?? 24),
            'latePenaltyPercent'  => (float) ($c['porcentaje_penalidad'] ?? 10),
            'includePolicy'       => (int) ($c['incluir_politica'] ?? 1) === 1,
            // Se informa si hay token configurado, pero nunca su valor.
            'apiPeruToken'        => '',
            // La base personal no tiene `integraciones`: allá no se
            // consultan DNI, así que simplemente no hay token.
            // Lo mismo con la clave del asistente: se dice si está, nunca cuál es.
            'anthropicKey'        => '',
            'asistenteConfigurado' => \Centro\Asistente::configurado(),
            'apiPeruConfigurado'  => Database::hayTabla('integraciones') && Database::valor(
                "SELECT COUNT(*) FROM integraciones WHERE clave = 'apiperu_token' AND valor IS NOT NULL"
            ) > 0,
        ];
    }

    public function guardar(mixed $valor): void
    {
        if (!is_array($valor)) {
            return;
        }

        Database::query(
            'INSERT INTO centro_config
                (id, razon_social, nombre_comercial, direccion, telefono, email, ruc, lema, lema_anio, medios_pago,
                 mensaje_pacientes, pedir_documento,
                 titular_nombre, titular_documento, titular_cargo, titular_colegiatura,
                 sala_zoom, sala_meet, url_publica,
                 minutos_recordatorio, minutos_sesion, horas_reprogramacion,
                 porcentaje_penalidad, incluir_politica)
             VALUES (1,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
                razon_social=VALUES(razon_social),
                nombre_comercial=VALUES(nombre_comercial),
                direccion=VALUES(direccion),
                telefono=VALUES(telefono), email=VALUES(email),
                ruc=VALUES(ruc), lema=VALUES(lema),
                lema_anio=VALUES(lema_anio),
                medios_pago=VALUES(medios_pago),
                mensaje_pacientes=VALUES(mensaje_pacientes),
                pedir_documento=VALUES(pedir_documento),
                titular_nombre=VALUES(titular_nombre),
                titular_documento=VALUES(titular_documento),
                titular_cargo=VALUES(titular_cargo),
                titular_colegiatura=VALUES(titular_colegiatura),
                sala_zoom=VALUES(sala_zoom), sala_meet=VALUES(sala_meet),
                url_publica=VALUES(url_publica),
                minutos_recordatorio=VALUES(minutos_recordatorio),
                minutos_sesion=VALUES(minutos_sesion),
                horas_reprogramacion=VALUES(horas_reprogramacion),
                porcentaje_penalidad=VALUES(porcentaje_penalidad),
                incluir_politica=VALUES(incluir_politica)',
            [
                self::txt($valor['name'] ?? '') ?: 'Centro Psicológico',
                self::nz($valor['nombreComercial'] ?? null),
                self::nz($valor['address'] ?? null),
                self::nz($valor['phone'] ?? null),
                self::nz($valor['email'] ?? null),
                self::nz($valor['ruc'] ?? null),
                self::nz($valor['slogan'] ?? null),
                self::nz($valor['lemaAnio'] ?? null),
                self::nz($valor['paymentMethods'] ?? null),
                self::nz($valor['mensajePacientes'] ?? null),
                self::bool($valor['pedirDocumento'] ?? false),
                self::nz($valor['titular_nombre'] ?? null),
                self::nz($valor['titular_documento'] ?? null),
                self::nz($valor['titular_cargo'] ?? null),
                self::nz($valor['titular_colegiatura'] ?? null),
                self::nz($valor['zoomSala'] ?? null),
                self::nz($valor['meetSala'] ?? null),
                self::nz($valor['publicUrl'] ?? null),
                self::ent($valor['reminderMinutes'] ?? 10) ?: 10,
                // Duración de la sesión: es el rango con el que se comparan
                // los cruces de agenda.
                self::ent($valor['sessionMinutes'] ?? 60) ?: 60,
                self::ent($valor['rescheduleHours'] ?? 24) ?: 24,
                self::num($valor['latePenaltyPercent'] ?? 10),
                self::bool($valor['includePolicy'] ?? true),
            ]
        );

        // Solo se escribe el token si el panel manda uno nuevo; una cadena
        // vacía significa "no lo toques", no "bórralo".
        $token = self::nz($valor['apiPeruToken'] ?? null);
        if ($token !== null && Database::hayTabla('integraciones')) {
            Database::query(
                'INSERT INTO integraciones (clave, valor, descripcion)
                 VALUES (\'apiperu_token\', ?, \'Token de apiperu.dev para consulta de DNI\')
                 ON DUPLICATE KEY UPDATE valor = VALUES(valor)',
                [$token]
            );
        }

        // La clave del asistente de IA, con la misma regla: vacía = no tocar.
        // Se valida la forma para no guardar un token de otra cosa pegado
        // en el campo equivocado.
        $clave = self::nz($valor['anthropicKey'] ?? null);
        if ($clave !== null && Database::hayTabla('integraciones')) {
            if (!str_starts_with($clave, 'sk-ant-')) {
                throw new \Centro\AvisoAlUsuario('Esa no parece una clave de Anthropic: empiezan con «sk-ant-».');
            }
            Database::query(
                'INSERT INTO integraciones (clave, valor, descripcion)
                 VALUES (\'anthropic_api_key\', ?, \'Clave de Anthropic para el asistente de IA\')
                 ON DUPLICATE KEY UPDATE valor = VALUES(valor)',
                [$clave]
            );
        }

        $this->subirVersion();
    }
}
