<?php
declare(strict_types=1);

namespace Centro\Repos;


use Centro\Auth;
use Centro\Database;
use Centro\Repositorio;

/**
 * Colección 'patients'.
 *
 * Un elemento del panel se reparte en cuatro tablas:
 *   personas              datos base (nombre, documento, contacto)
 *   pacientes             lo propio de su condición de paciente
 *   paciente_acompanantes acompañantes y apoderado
 *   paciente_paquetes     paquete vigente + historial de paquetes cerrados
 */
final class Pacientes extends Repositorio
{
    private const TIPOS = ['Individual','Pareja','Familia','Colegio','Organizacional','Evaluación','Taller','Charla'];
    private const MODALIDADES = ['Presencial','Virtual','Domicilio'];
    private const INFORMES = ['No aplica','Pendiente','En revisión','Entregado'];
    private const ESTADOS_PAGO = ['Pendiente','Parcial','Completo'];

    public function clave(): string
    {
        return 'patients';
    }

    public function leer(): array
    {
        $filas = Database::todos(
            "SELECT p.id, p.uid, p.nombre_completo, p.documento, p.telefono, p.email,
                    p.dia_cumple, p.fecha_nacimiento, p.sexo, p.notas, p.activo,
                    pa.tipo_atencion, pa.modalidad_default, pa.zona_horaria, pa.es_menor,
                    pa.enlace_default, pa.direccion_default, pa.referencia_default,
                    pa.estado_informe, pa.fecha_limite_informe, pa.estado_pago_manual,
                    pa.avisar_paciente,
                    pa.consentimiento_fecha, pa.consentimiento_firmante,
                    prof.uid AS profesional_uid,
                    -- Cuándo se tocó su ficha por última vez, y cuándo se
                    -- escribió lo último en su historia clínica. Son dos
                    -- cosas distintas: cambiarle el teléfono no es lo mismo
                    -- que anotar cómo le fue en la sesión.
                    p.actualizado_en,
                    hc.actualizado_en AS historia_actualizada,
                    ev.ultima_nota
               FROM pacientes pa
               JOIN personas p    ON p.id = pa.persona_id
               LEFT JOIN personas prof ON prof.id = pa.profesional_id
               LEFT JOIN historias_clinicas hc ON hc.paciente_id = pa.persona_id
               LEFT JOIN (SELECT h.paciente_id, MAX(e.fecha) AS ultima_nota
                            FROM hc_evoluciones e
                            JOIN historias_clinicas h ON h.id = e.historia_id
                           GROUP BY h.paciente_id) ev ON ev.paciente_id = pa.persona_id
              WHERE p.eliminado_en IS NULL
                AND (? = 1 OR pa.profesional_id = ?)
              ORDER BY p.id",
            // Quien no administra el centro ve SOLO a sus pacientes.
            // No es una comodidad de pantalla: leer la ficha —y de ahí
            // la historia clínica— de un paciente que uno no atiende es
            // una falta de confidencialidad. Por eso el corte va en el
            // WHERE y no filtrando después: lo que no corresponde no
            // llega a salir de la base.
            [Auth::veTodoElCentro() ? 1 : 0, Auth::personaId() ?? -1]
        );
        if ($filas === []) {
            return [];
        }

        $acomp   = $this->leerAcompanantes();
        $paquetes = $this->leerPaquetes();

        $salida = [];
        foreach ($filas as $f) {
            $pid = (int) $f['id'];
            // Las claves tienen que coincidir con las que arma leerAcompanantes():
            // con el nombre antiguo en singular, un paciente SIN apoderado ni
            // acompañantes rompía la lectura de toda la pestaña Pacientes.
            $a   = $acomp[$pid] ?? ['apoderados' => [], 'lista' => [], 'avisos' => []];
            $pk  = $paquetes[$pid] ?? ['activo' => null, 'historial' => []];
            $act = $pk['activo'];

            $salida[] = [
                'id'                 => (string) $f['uid'],
                'name'               => (string) $f['nombre_completo'],
                'dni'                => (string) ($f['documento'] ?? ''),
                'phone'              => (string) ($f['telefono'] ?? ''),
                'email'              => (string) ($f['email'] ?? ''),
                'type'               => (string) $f['tipo_atencion'],
                'modality'           => (string) $f['modalidad_default'],
                // Dónde está el paciente. Vacío es Perú, que es casi
                // siempre: solo hace falta para quien se atiende desde
                // otro país y lee la hora en su propio reloj.
                'zonaHoraria'        => (string) ($f['zona_horaria'] ?? ''),
                'professionalId'     => (string) ($f['profesional_uid'] ?? ''),
                'billingType'        => $act['billingType'] ?? 'Paquete',
                // Cuando dos personas comparten un paquete, aquí va el
                // titular: el dueño de las sesiones y de la deuda.
                'packageHolderId'    => $act['packageHolderId'] ?? '',
                'packageTotal'       => $act['packageTotal'] ?? 0,
                'sessionsUsed'       => $act['sessionsUsed'] ?? 0,
                'billedSessions'     => $act['billedSessions'] ?? 0,
                'pricePerSession'    => $act['pricePerSession'] ?? 0,
                'packagePrice'       => $act['packagePrice'] ?? 0,
                'packageStartDate'   => $act['packageStartDate'] ?? '',
                'packageConcepto'    => $act['concepto'] ?? '',
                'paquetesHistorial'  => $pk['historial'],
                // Para saber de quién no se sabe nada hace tiempo.
                'fichaActualizada'   => (string) ($f['actualizado_en'] ?? ''),
                'historiaActualizada'=> (string) ($f['historia_actualizada'] ?? ''),
                'ultimaNota'         => (string) ($f['ultima_nota'] ?? ''),
                'paymentStatus'      => (string) $f['estado_pago_manual'],
                'reportStatus'       => (string) $f['estado_informe'],
                // Cuándo firmó su consentimiento informado y quién lo firmó.
                'consentimientoFecha'    => (string) ($f['consentimiento_fecha'] ?? ''),
                'consentimientoFirmante' => (string) ($f['consentimiento_firmante'] ?? ''),
                'reportDueDate'      => (string) ($f['fecha_limite_informe'] ?? ''),
                'birthday'           => (string) ($f['dia_cumple'] ?? ''),
                'birthDate'          => (string) ($f['fecha_nacimiento'] ?? ''),
                'isMinor'            => (int) $f['es_menor'] === 1,
                'sex'                => Personas::sexoTexto($f['sexo'] ?? null),
                'guardians'          => $a['apoderados'],
                // El primer apoderado es el contacto principal. Se copia a
                // los campos sueltos porque de ahí los leen los recibos y
                // los mensajes de cita.
                'guardianName'       => $a['apoderados'][0]['name']  ?? '',
                'guardianPhone'      => $a['apoderados'][0]['phone'] ?? '',
                'guardianEmail'      => $a['apoderados'][0]['email'] ?? '',
                'guardianDni'        => $a['apoderados'][0]['dni']   ?? '',
                'notifyOverrides'    => self::destinatarios($f['avisar_paciente'] ?? null, $a['avisos']),
                'defaultMeetingLink' => (string) ($f['enlace_default'] ?? ''),
                'defaultAddress'     => (string) ($f['direccion_default'] ?? ''),
                'defaultReference'   => (string) ($f['referencia_default'] ?? ''),
                'companions'         => $a['lista'],
                'notes'              => (string) ($f['notas'] ?? ''),
                'active'             => (int) $f['activo'] === 1,
            ];
        }
        return $salida;
    }

    /**
     * Apoderados y acompañantes de cada paciente, en orden.
     *
     * Un paciente puede tener más de un apoderado (padre y madre, o el
     * abuelo que lo trae los martes): antes solo cabía uno y el segundo se
     * perdía. `avisos` recoge, por clave de destinatario, quién quedó
     * silenciado o reactivado a mano.
     *
     * @return array<int,array{apoderados:list<array>,lista:list<array>,avisos:array<string,bool>}>
     */
    private function leerAcompanantes(): array
    {
        $out = [];
        $filas = Database::todos(
            'SELECT paciente_id, id, nombre, documento, parentesco, telefono, email,
                    es_apoderado, avisar
               FROM paciente_acompanantes ORDER BY paciente_id, orden, id'
        );
        foreach ($filas as $f) {
            $pid = (int) $f['paciente_id'];
            $out[$pid] ??= ['apoderados' => [], 'lista' => [], 'avisos' => []];
            $esApoderado = (int) $f['es_apoderado'] === 1;
            $id  = 'ac' . $f['id'];
            $reg = [
                'id'    => $id,
                'name'  => (string) $f['nombre'],
                'dni'   => (string) ($f['documento'] ?? ''),
                'phone' => (string) ($f['telefono'] ?? ''),
                'email' => (string) ($f['email'] ?? ''),
            ];
            if ($esApoderado) {
                $reg['relationship'] = (string) ($f['parentesco'] ?? '');
                $out[$pid]['apoderados'][] = $reg;
            } else {
                $out[$pid]['lista'][] = $reg;
            }
            if ($f['avisar'] !== null) {
                $out[$pid]['avisos'][($esApoderado ? 'g:' : 'c:') . $id] = (int) $f['avisar'] === 1;
            }
        }
        return $out;
    }

    /**
     * A quién se le avisa y a quién no. Solo se devuelven las decisiones
     * tomadas a mano: lo que no está aquí lo resuelve el panel por defecto
     * (a un menor se le avisa al apoderado; a un adulto, a él).
     *
     * @param array<string,bool> $avisos
     * @return array<string,bool>|\stdClass
     */
    private static function destinatarios(mixed $avisarPaciente, array $avisos): mixed
    {
        if ($avisarPaciente !== null) {
            $avisos['patient'] = (int) $avisarPaciente === 1;
        }
        // Sin decisiones, un array vacío se serializaría como [] y el panel
        // espera un objeto.
        return $avisos === [] ? new \stdClass() : $avisos;
    }

    /** @return array<int,array{activo:?array,historial:list<array>}> */
    private function leerPaquetes(): array
    {
        $out = [];
        $filas = Database::todos(
            'SELECT p.paciente_id, p.uid, p.tipo_facturacion, p.sesiones_totales, p.sesiones_usadas,
                    p.sesiones_facturadas, p.precio_sesion, p.precio_total,
                    p.fecha_inicio, p.fecha_cierre, p.estado, p.concepto,
                    p.en_espera_desde, p.en_espera_nota,
                    p.titular_id, tit.uid AS titular_uid
               FROM paciente_paquetes p
          LEFT JOIN personas tit ON tit.id = p.titular_id
              WHERE p.estado <> \'Anulado\'
              ORDER BY p.fecha_inicio, p.id'
        );
        foreach ($filas as $f) {
            $pid = (int) $f['paciente_id'];
            $out[$pid] ??= ['activo' => null, 'historial' => []];
            if ($f['estado'] === 'Activo') {
                // Con titular, esta persona no tiene paquete propio: consume
                // del de otro. El panel lo llama 'Compartido'.
                $titular = $f['titular_uid'] === null ? '' : (string) $f['titular_uid'];
                $out[$pid]['activo'] = [
                    'billingType'      => $titular !== '' ? 'Compartido' : (string) $f['tipo_facturacion'],
                    'packageHolderId'  => $titular,
                    'packageTotal'     => (int) ($f['sesiones_totales'] ?? 0),
                    'sessionsUsed'     => (int) $f['sesiones_usadas'],
                    'billedSessions'   => (int) $f['sesiones_facturadas'],
                    'pricePerSession'  => (float) $f['precio_sesion'],
                    // El precio pactado del paquete entero. Manda sobre la
                    // multiplicación: un acuerdo de S/290 por seis sesiones
                    // no son seis veces 48.33.
                    'packagePrice'     => $f['precio_total'] === null ? 0 : (float) $f['precio_total'],
                    'packageStartDate' => (string) $f['fecha_inicio'],
                    'concepto'         => (string) ($f['concepto'] ?? ''),
                    // El identificador de la fila, para poder pausarlo o
                    // reactivarlo sin tener que adivinar cuál es.
                    'paqueteUid'       => (string) ($f['uid'] ?? ''),
                ];
            } else {
                $out[$pid]['historial'][] = [
                    'id'              => (string) ($f['uid'] ?? ''),
                    'packageTotal'    => (int) ($f['sesiones_totales'] ?? 0),
                    'sessionsUsed'    => (int) $f['sesiones_usadas'],
                    'pricePerSession' => (float) $f['precio_sesion'],
                    // El precio pactado y de qué era el paquete. Sin esto el
                    // historial es una lista de números sin sentido: cinco
                    // sesiones, diez sesiones, ¿de qué?
                    'packagePrice'    => $f['precio_total'] === null ? 0 : (float) $f['precio_total'],
                    'concepto'        => (string) ($f['concepto'] ?? ''),
                    'iniciadoEl'      => (string) ($f['fecha_inicio'] ?? ''),
                    'cerradoEl'       => (string) ($f['fecha_cierre'] ?? ''),
                    // Pausado, no terminado: el dinero y las sesiones
                    // siguen intactos y puede volver a activarse.
                    'enEspera'        => $f['estado'] === 'En espera',
                    'enEsperaDesde'   => (string) ($f['en_espera_desde'] ?? ''),
                    'enEsperaNota'    => (string) ($f['en_espera_nota'] ?? ''),
                ];
            }
        }
        return $out;
    }

    public function guardar(mixed $valor): void
    {
        if (!is_array($valor)) {
            return;
        }
        $profesionales = self::mapaPersonas('profesionales');
        $uids = [];

        // La profesional que no ve todo el centro recibe solo SUS pacientes.
        // Lo que manda de vuelta es eso: puede registrar uno nuevo —queda
        // a su nombre— y cambiar los suyos, pero no tocar ni dar de baja
        // los de otra. Y como no ve los pagos, tampoco toca el paquete ni
        // el estado de pago: eso lo maneja administración.
        $veTodo    = Auth::veTodoElCentro();
        $miPersona = $veTodo ? null : (Auth::personaId() ?? -1);
        $sinPagos  = Auth::usuarioId() !== null && !Auth::puede('pagos.ver');

        foreach ($valor as $item) {
            if (!is_array($item)) {
                continue;
            }
            $previo = self::pacienteExistente($item);
            if (!$veTodo) {
                if ($previo !== null && (int) ($previo['profesional_id'] ?? 0) !== $miPersona) {
                    if ($previo['uid'] === self::txt($item['id'] ?? '')) {
                        continue;   // es de otra profesional: no se toca
                    }
                    throw new \Centro\AvisoAlUsuario(
                        'Ese DNI ya es de un paciente del centro que atiende otra profesional. '
                      . 'Pídele a administración que te lo asigne.'
                    );
                }
                $item['professionalId'] = array_search($miPersona, $profesionales, true) ?: '';
            }
            if ($sinPagos && $previo !== null) {
                $item['paymentStatus'] = $previo['estado_pago_manual'];
            }
            $personaId = Personas::upsert($item);
            $uids[] = self::txt($item['id'] ?? '');

            $profUid = self::txt($item['professionalId'] ?? '');
            Database::query(
                'INSERT INTO pacientes
                    (persona_id, tipo_atencion, modalidad_default, profesional_id, es_menor,
                     enlace_default, direccion_default, referencia_default,
                     estado_informe, fecha_limite_informe, estado_pago_manual,
                     avisar_paciente, consentimiento_fecha, consentimiento_firmante,
                     zona_horaria)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                    tipo_atencion        = VALUES(tipo_atencion),
                    modalidad_default    = VALUES(modalidad_default),
                    profesional_id       = VALUES(profesional_id),
                    es_menor             = VALUES(es_menor),
                    enlace_default       = VALUES(enlace_default),
                    direccion_default    = VALUES(direccion_default),
                    referencia_default   = VALUES(referencia_default),
                    estado_informe       = VALUES(estado_informe),
                    fecha_limite_informe = VALUES(fecha_limite_informe),
                    estado_pago_manual   = VALUES(estado_pago_manual),
                    avisar_paciente      = VALUES(avisar_paciente),
                    zona_horaria         = VALUES(zona_horaria),
                    consentimiento_fecha    = VALUES(consentimiento_fecha),
                    consentimiento_firmante = VALUES(consentimiento_firmante)',
                [
                    $personaId,
                    self::enum($item['type'] ?? null, self::TIPOS, 'Individual'),
                    self::enum($item['modality'] ?? null, self::MODALIDADES, 'Presencial'),
                    $profesionales[$profUid] ?? null,
                    self::bool($item['isMinor'] ?? false),
                    self::nz($item['defaultMeetingLink'] ?? null),
                    self::nz($item['defaultAddress'] ?? null),
                    self::nz($item['defaultReference'] ?? null),
                    self::enum($item['reportStatus'] ?? null, self::INFORMES, 'No aplica'),
                    self::fecha($item['reportDueDate'] ?? null),
                    self::enum($item['paymentStatus'] ?? null, self::ESTADOS_PAGO, 'Pendiente'),
                    self::avisoDe($item, 'patient'),
                    self::fecha($item['consentimientoFecha'] ?? null),
                    self::nz($item['consentimientoFirmante'] ?? null),
                    self::nz($item['zonaHoraria'] ?? null),
                ]
            );

            $this->guardarAcompanantes($personaId, $item);
            if (!$sinPagos) {
                $this->guardarPaquetes($personaId, $item);
            }
        }

        if ($veTodo) {
            Personas::bajaFaltantes('pacientes', array_filter($uids));
        } else {
            $this->bajaDeLosMios((int) $miPersona, array_filter($uids));
        }
        $this->subirVersion();
    }

    /** El paciente que ya existe con ese uid o ese DNI, y de quién es. */
    private static function pacienteExistente(array $item): ?array
    {
        $uid = self::txt($item['id'] ?? '');
        $doc = Personas::soloDocumento($item['dni'] ?? null);
        return Database::uno(
            'SELECT p.uid, pa.profesional_id, pa.estado_pago_manual
               FROM personas p JOIN pacientes pa ON pa.persona_id = p.id
              WHERE p.uid = ? OR (? IS NOT NULL AND p.documento = ?)
              ORDER BY (p.uid = ?) DESC LIMIT 1',
            [$uid, $doc, $doc, $uid]
        );
    }

    /** Como Personas::bajaFaltantes, pero solo entre los pacientes de ella. */
    private function bajaDeLosMios(int $miPersona, array $uidsVigentes): void
    {
        $mios = array_column(Database::todos(
            'SELECT p.uid, p.id FROM personas p JOIN pacientes pa ON pa.persona_id = p.id
              WHERE p.eliminado_en IS NULL AND pa.profesional_id = ?',
            [$miPersona]
        ), 'id', 'uid');
        self::noVaciarTodo('pacientes', $uidsVigentes, count($mios));
        foreach (array_diff_key($mios, array_flip($uidsVigentes)) as $id) {
            Database::query(
                'UPDATE personas SET eliminado_en = NOW() WHERE id = ? AND eliminado_en IS NULL',
                [(int) $id]
            );
        }
    }

    /**
     * Se actualiza en vez de borrar y reinsertar: así el id de cada
     * acompañante es estable entre guardados y el AUTO_INCREMENT no crece
     * sin motivo cada vez que se toca la ficha.
     */
    private function guardarAcompanantes(int $pacienteId, array $item): void
    {
        $conservar = [];
        $orden = 0;

        $apoderados = (array) ($item['guardians'] ?? []);
        if ($apoderados === [] && self::nz($item['guardianName'] ?? null) !== null) {
            // Ficha guardada antes de que hubiera lista de apoderados: se
            // toma el suelto, y se enlaza con la fila que ya exista para no
            // duplicarlo en cada guardado.
            $idApoderado = Database::valor(
                'SELECT id FROM paciente_acompanantes
                  WHERE paciente_id = ? AND es_apoderado = 1 ORDER BY orden, id LIMIT 1',
                [$pacienteId]
            );
            $apoderados = [[
                'id'    => $idApoderado === null ? null : 'ac' . $idApoderado,
                'name'  => $item['guardianName'],
                'dni'   => $item['guardianDni'] ?? null,
                'phone' => $item['guardianPhone'] ?? null,
                'email' => $item['guardianEmail'] ?? null,
            ]];
        }

        foreach ($apoderados as $g) {
            if (!is_array($g) || self::nz($g['name'] ?? null) === null) {
                continue;
            }
            $conservar[] = $this->upsertAcompanante($pacienteId, $g, true, $orden++, $item);
        }

        foreach ((array) ($item['companions'] ?? []) as $c) {
            if (!is_array($c) || self::nz($c['name'] ?? null) === null) {
                continue;
            }
            $conservar[] = $this->upsertAcompanante($pacienteId, $c, false, $orden++, $item);
        }

        $sql = 'DELETE FROM paciente_acompanantes WHERE paciente_id = ?';
        $par = [$pacienteId];
        if ($conservar !== []) {
            $sql .= ' AND id NOT IN (' . implode(',', array_fill(0, count($conservar), '?')) . ')';
            $par = [...$par, ...$conservar];
        }
        Database::query($sql, $par);
    }

    private function upsertAcompanante(
        int $pacienteId,
        array $c,
        bool $esApoderado,
        int $orden,
        array $paciente
    ): int {
        $params = [
            $pacienteId,
            self::txt($c['name']),
            self::nz($c['dni'] ?? null),
            self::nz($c['parentesco'] ?? $c['relationship'] ?? null),
            self::nz($c['phone'] ?? null),
            self::nz($c['email'] ?? null),
            $esApoderado ? 1 : 0,
            $orden,
            // La decisión de avisar viaja indexada por el id que trae el
            // panel, que en un apoderado recién creado todavía no es el de
            // la base. Por eso se busca con ese id, no con el definitivo.
            self::avisoDe($paciente, ($esApoderado ? 'g:' : 'c:') . self::txt($c['id'] ?? '')),
        ];

        $marcado = self::txt($c['id'] ?? '');
        if (str_starts_with($marcado, 'ac')) {
            $id = (int) substr($marcado, 2);
            $existe = Database::valor(
                'SELECT id FROM paciente_acompanantes WHERE id = ? AND paciente_id = ?',
                [$id, $pacienteId]
            );
            if ($existe !== null) {
                Database::query(
                    'UPDATE paciente_acompanantes
                        SET paciente_id=?, nombre=?, documento=?, parentesco=?, telefono=?,
                            email=?, es_apoderado=?, orden=?, avisar=?
                      WHERE id=?',
                    [...$params, $id]
                );
                return $id;
            }
        }

        Database::query(
            'INSERT INTO paciente_acompanantes
                (paciente_id, nombre, documento, parentesco, telefono, email,
                 es_apoderado, orden, avisar)
             VALUES (?,?,?,?,?,?,?,?,?)',
            $params
        );
        return Database::ultimoId();
    }

    /**
     * Decisión explícita sobre un destinatario de recordatorios, o NULL si
     * no la hay (y entonces manda el criterio por defecto del panel).
     */
    private static function avisoDe(array $item, string $clave): ?int
    {
        $ov = $item['notifyOverrides'] ?? null;
        if (!is_array($ov) || !array_key_exists($clave, $ov)) {
            return null;
        }
        return self::bool($ov[$clave]);
    }

    /**
     * El panel lleva el paquete vigente en campos sueltos del paciente y los
     * anteriores en paquetesHistorial[]. Aquí todos son filas: primero se
     * cierran los históricos, después se deja uno solo en estado Activo
     * (uq_paquete_activo lo garantiza).
     */
    private function guardarPaquetes(int $pacienteId, array $item): void
    {
        $vistos = [];

        foreach ((array) ($item['paquetesHistorial'] ?? []) as $h) {
            if (!is_array($h)) {
                continue;
            }
            $uid = self::txt($h['id'] ?? '') ?: self::nuevoUid();
            $vistos[] = $uid;
            $total = self::ent($h['packageTotal'] ?? 0);
            Database::query(
                'INSERT INTO paciente_paquetes
                    (uid, paciente_id, tipo_facturacion, sesiones_totales, sesiones_usadas,
                     precio_sesion, precio_total, concepto, fecha_inicio, fecha_cierre, estado)
                 VALUES (?,?,?,?,?,?,?,?,?,?,\'Cerrado\')
                 ON DUPLICATE KEY UPDATE
                    sesiones_totales = VALUES(sesiones_totales),
                    sesiones_usadas  = VALUES(sesiones_usadas),
                    precio_sesion    = VALUES(precio_sesion),
                    precio_total     = VALUES(precio_total),
                    concepto         = VALUES(concepto),
                    fecha_inicio     = VALUES(fecha_inicio),
                    fecha_cierre     = VALUES(fecha_cierre),
                    estado           = \'Cerrado\'',
                [
                    $uid,
                    $pacienteId,
                    $total > 0 ? 'Paquete' : 'Individual',
                    $total > 0 ? $total : null,
                    self::ent($h['sessionsUsed'] ?? 0),
                    self::num($h['pricePerSession'] ?? 0),
                    self::num($h['packagePrice'] ?? 0) > 0 ? self::num($h['packagePrice']) : null,
                    self::nz($h['concepto'] ?? null),
                    // Un paquete cerrado que empieza y termina el mismo día
                    // no es un paquete: es lo que pasaba cuando la fecha de
                    // inicio no se guardaba. Si viene, se respeta.
                    self::fecha($h['iniciadoEl'] ?? null)
                        ?? self::fecha($h['cerradoEl'] ?? null) ?? date('Y-m-d'),
                    self::fecha($h['cerradoEl'] ?? null) ?? date('Y-m-d'),
                ]
            );
        }

        // 'Compartido' no es un tipo de facturación distinto: es un paquete
        // normal cuyo dueño es otra persona. Se guarda como 'Paquete' con
        // el titular apuntado, así el resto del esquema no cambia.
        $compartido = ($item['billingType'] ?? '') === 'Compartido';
        $titularId  = null;
        if ($compartido) {
            $titularUid = self::nz($item['packageHolderId'] ?? null);
            if ($titularUid !== null) {
                $titularId = Database::valor(
                    'SELECT p.id FROM personas p JOIN pacientes pa ON pa.persona_id = p.id WHERE p.uid = ?',
                    [$titularUid]
                );
                $titularId = $titularId === null ? null : (int) $titularId;
            }
            // Sin titular válido no hay paquete compartido que valga: se
            // guarda como paquete propio antes que dejarlo colgando.
            if ($titularId === null || $titularId === $pacienteId) {
                $compartido = false;
                $titularId  = null;
            }
        }

        $tipo  = $compartido
            ? 'Paquete'
            : self::enum($item['billingType'] ?? null, ['Paquete','Individual'], 'Paquete');
        $total = self::ent($item['packageTotal'] ?? 0);

        $activoUid = Database::valor(
            "SELECT uid FROM paciente_paquetes WHERE paciente_id = ? AND estado = 'Activo'",
            [$pacienteId]
        );
        $activoUid ??= self::nuevoUid();
        $vistos[] = (string) $activoUid;

        Database::query(
            'INSERT INTO paciente_paquetes
                (uid, paciente_id, tipo_facturacion, sesiones_totales, sesiones_usadas,
                 sesiones_facturadas, precio_sesion, precio_total, concepto,
                 fecha_inicio, estado, titular_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,\'Activo\',?)
             ON DUPLICATE KEY UPDATE
                tipo_facturacion    = VALUES(tipo_facturacion),
                sesiones_totales    = VALUES(sesiones_totales),
                sesiones_usadas     = VALUES(sesiones_usadas),
                sesiones_facturadas = VALUES(sesiones_facturadas),
                precio_sesion       = VALUES(precio_sesion),
                precio_total        = VALUES(precio_total),
                concepto            = VALUES(concepto),
                fecha_inicio        = VALUES(fecha_inicio),
                titular_id          = VALUES(titular_id)',
            [
                $activoUid,
                $pacienteId,
                $tipo,
                // El check del esquema exige sesiones > 0 en un paquete. En
                // uno compartido las sesiones son las del titular; se copia
                // su total para cumplirlo y para que la fila se entienda
                // sola si alguien la mira desde la base.
                $tipo === 'Individual' ? null : ($total > 0 ? $total : 1),
                self::ent($item['sessionsUsed'] ?? 0),
                self::ent($item['billedSessions'] ?? 0),
                self::num($item['pricePerSession'] ?? 0),
                // Solo tiene sentido en un paquete: sin paquete no hay total
                // pactado que guardar.
                ($tipo === 'Individual' || self::num($item['packagePrice'] ?? 0) <= 0)
                    ? null : self::num($item['packagePrice']),
                // De qué es el paquete: evaluación, terapia, terapia de
                // lenguaje. Un paciente puede tomar varios, y sin esto el
                // historial no dice de qué fue cada uno.
                $tipo === 'Individual' ? null : self::nz($item['packageConcepto'] ?? null),
                self::fecha($item['packageStartDate'] ?? null) ?? date('Y-m-d'),
                $titularId,
            ]
        );

        // Paquetes que la app ya no reporta: se anulan, no se borran.
        $sobran = Database::todos(
            'SELECT id FROM paciente_paquetes WHERE paciente_id = ? AND estado <> \'Anulado\'',
            [$pacienteId]
        );
        $vigentes = Database::todos(
            'SELECT id FROM paciente_paquetes WHERE paciente_id = ? AND uid IN ('
            . implode(',', array_fill(0, max(1, count($vistos)), '?')) . ')',
            [$pacienteId, ...($vistos ?: [''])]
        );
        $idsVigentes = array_column($vigentes, 'id');
        foreach ($sobran as $s) {
            if (!in_array($s['id'], $idsVigentes, false)) {
                Database::query(
                    "UPDATE paciente_paquetes SET estado = 'Anulado' WHERE id = ?",
                    [$s['id']]
                );
            }
        }
    }
    /**
     * Pausa un paquete sin cerrarlo.
     *
     * Hace falta cuando el paciente deja de venir y deja de
     * contestar: no se le dio de alta y tampoco se le puede dar por
     * perdido, porque pagó sesiones que no recibió. Dejarlo activo lo
     * mantiene en las alertas todas las semanas; cerrarlo obliga a
     * decidir hoy qué pasa con su dinero. Esto es la tercera salida.
     *
     * No toca el dinero ni las sesiones: eso se decide al cerrar.
     *
     * @return array{ok:bool,error?:string}
     */
    public static function ponerEnEspera(string $uid, string $nota = ''): array
    {
        $estado = Database::valor(
            'SELECT estado FROM paciente_paquetes WHERE uid = ?', [$uid]
        );
        if ($estado === null) {
            return ['ok' => false, 'error' => 'Ese paquete no existe.'];
        }
        if ($estado !== 'Activo') {
            return ['ok' => false,
                    'error' => 'Solo se puede poner en espera un paquete activo. '
                             . 'Este está ' . mb_strtolower($estado) . '.'];
        }
        Database::query(
            'UPDATE paciente_paquetes
                SET estado = ?, en_espera_desde = CURDATE(), en_espera_nota = ?
              WHERE uid = ?',
            ['En espera', $nota !== '' ? $nota : null, $uid]
        );
        return ['ok' => true];
    }

    /** Vuelve a ponerlo en curso. Solo puede haber un paquete activo
     *  por paciente: dos a la vez dejarían las sesiones sin saber a
     *  cuál ir. */
    public static function reactivar(string $uid): array
    {
        $fila = Database::uno(
            'SELECT paciente_id, estado FROM paciente_paquetes WHERE uid = ?', [$uid]
        );
        if ($fila === null) {
            return ['ok' => false, 'error' => 'Ese paquete no existe.'];
        }
        if ($fila['estado'] !== 'En espera') {
            return ['ok' => false, 'error' => 'Ese paquete no está en espera.'];
        }
        $otro = Database::valor(
            'SELECT uid FROM paciente_paquetes
              WHERE paciente_id = ? AND estado = ? AND uid <> ?',
            [$fila['paciente_id'], 'Activo', $uid]
        );
        if ($otro !== null) {
            return ['ok' => false,
                    'error' => 'Ese paciente ya tiene otro paquete en curso. '
                             . 'Ciérralo antes de reactivar este.'];
        }
        Database::query(
            'UPDATE paciente_paquetes
                SET estado = ?, en_espera_desde = NULL, en_espera_nota = NULL
              WHERE uid = ?',
            ['Activo', $uid]
        );
        return ['ok' => true];
    }

}
