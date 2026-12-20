<?php
declare(strict_types=1);

namespace Centro\Repos;

use Centro\Auth;
use Centro\Database;
use Centro\Repositorio;

/** Colección 'professionals'. */
final class Profesionales extends Repositorio
{
    private const MODELOS = ['Comisión','Alquiler de espacio','Planilla','Honorarios'];
    /** Cada cuánto se le liquida. 'A convenir' es para quien no tiene
     *  acuerdo fijo: se le paga cuando se coordina, sin períodos. */
    private const FRECUENCIAS = ['Diario', 'Por paciente', 'Semanal', 'Quincenal', 'Mensual', 'A convenir'];

    private const MODOS   = ['Por paciente','Por dia','Mensual'];

    public function clave(): string
    {
        return 'professionals';
    }

    public function leer(): array
    {
        $horarios = Personas::leerHorarios('Profesional');
        $excep    = $this->leerExcepciones();

        $filas = Database::todos(
            'SELECT p.id, p.uid, p.nombre_completo, p.documento, p.telefono, p.email,
                    p.dia_cumple, p.activo,
                    pr.titulo, pr.carrera, pr.especialidad, pr.colegiatura,
                    pr.colegiatura_habil, pr.colegiatura_vence, pr.colegiatura_verificada,
                    pr.colegiatura_esp, pr.colegiatura_esp_habil, pr.colegiatura_esp_vence,
                    pr.modelo_pago, pr.monto_centro_sesion, pr.pago_virtual, pr.pago_presencial, pr.pago_colegio, pr.centro_colegio,
                    pr.alquiler_modo,
                    pr.alquiler_tarifa, pr.horario_texto, pr.saldo_por_pagar,
                    pr.al_dia, pr.ultima_liquidacion, pr.liquidaciones_json,
                    pr.frecuencia_pago, pr.dia_pago,
                    pr.yape, pr.plin, pr.banco, pr.cuenta, pr.cci, pr.titular_cuenta
               FROM profesionales pr
               JOIN personas p ON p.id = pr.persona_id
              WHERE p.eliminado_en IS NULL
              ORDER BY p.id'
        );

        $salida = [];
        foreach ($filas as $f) {
            $uid = (string) $f['uid'];
            $salida[] = [
                'id'                          => $uid,
                'name'                        => (string) $f['nombre_completo'],
                'dni'                         => (string) ($f['documento'] ?? ''),
                'phone'                       => (string) ($f['telefono'] ?? ''),
                'email'                       => (string) ($f['email'] ?? ''),
                'titulo'                      => (string) ($f['titulo'] ?? ''),
                'carrera'                     => (string) ($f['carrera'] ?? ''),
                'specialty'                   => (string) ($f['especialidad'] ?? ''),
                'colegiatura'                 => (string) ($f['colegiatura'] ?? ''),
                'colegiaturaHabilitada'       => (int) $f['colegiatura_habil'] === 1,
                // Hasta cuándo. Un sí/no que alguien tiene que acordarse de
                // cambiar a mano no avisa de nada: el día que vence sigue
                // diciendo que sí. Con la fecha, el sistema avisa antes.
                'colegiaturaVence'            => (string) ($f['colegiatura_vence'] ?? ''),
                'colegiaturaVerificada'       => (string) ($f['colegiatura_verificada'] ?? ''),
                'specColegiaturaVence'        => (string) ($f['colegiatura_esp_vence'] ?? ''),
                'specColegiatura'             => (string) ($f['colegiatura_esp'] ?? ''),
                'specColegiaturaHabilitada'   => $f['colegiatura_esp_habil'] === null
                                                    ? null
                                                    : (int) $f['colegiatura_esp_habil'] === 1,
                'schedule'                    => (string) ($f['horario_texto'] ?? ''),
                'paymentModel'                => (string) $f['modelo_pago'],
                'centerShareAmount'           => (float) $f['monto_centro_sesion'],
                // Lo que se le paga a él por sesión, según cómo atendió. En
                // cero significa que esa ficha se sigue rigiendo por lo que
                // se queda el centro (centerShareAmount).
                'pagoVirtual'                 => (float) ($f['pago_virtual'] ?? 0),
                'pagoPresencial'              => (float) ($f['pago_presencial'] ?? 0),
                // El turno en colegio no reparte una tarifa: son dos montos
                // acordados, uno para él y otro para el centro.
                'pagoColegio'                 => (float) ($f['pago_colegio'] ?? 0),
                'centroColegio'               => (float) ($f['centro_colegio'] ?? 0),
                'roomRentalMode'              => (string) $f['alquiler_modo'],
                'roomRentalRate'              => (float) $f['alquiler_tarifa'],
                'birthday'                    => (string) ($f['dia_cumple'] ?? ''),
                'paid'                        => (int) $f['al_dia'] === 1,
                'amountToPay'                 => (float) $f['saldo_por_pagar'],
                'lastSettledDate'             => (string) ($f['ultima_liquidacion'] ?? ''),
                // Cada profesional cobra a su ritmo: una semanal, otra
                // quincenal, otra mensual. De esto sale en qué períodos se
                // parte su deuda, y por tanto de qué mes se le debe.
                // A dónde se le manda la plata. Sin esto, cada pago obliga a
                // buscar el número en un WhatsApp de hace tres semanas.
                'yape'                        => (string) ($f['yape'] ?? ''),
                'plin'                        => (string) ($f['plin'] ?? ''),
                'banco'                       => (string) ($f['banco'] ?? ''),
                'cuenta'                      => (string) ($f['cuenta'] ?? ''),
                'cci'                         => (string) ($f['cci'] ?? ''),
                'titularCuenta'               => (string) ($f['titular_cuenta'] ?? ''),
                'frecuenciaPago'              => (string) ($f['frecuencia_pago'] ?? 'Mensual'),
                'diaPago'                     => $f['dia_pago'] === null
                                                    ? null
                                                    : (int) $f['dia_pago'],
                // Cada pago guarda qué atenciones cubrió: con una sola fecha
                // de corte, lo atendido el mismo día del pago se perdía.
                'liquidaciones'               => json_decode((string) ($f['liquidaciones_json'] ?? '[]'), true) ?: [],
                'weeklySchedule'              => $horarios[$uid] ?? null,
                'scheduleExceptions'          => $excep[(int) $f['id']] ?? [],
                'active'                      => (int) $f['activo'] === 1,
                '_persona'                    => (int) $f['id'],
            ];
        }
        return self::soloLoQueLeToca($salida);
    }

    /**
     * Una profesional necesita saber quiénes son sus colegas y a qué hora
     * atienden —para no agendar encima—, pero no cuánto se le paga a cada
     * una, su Yape, su cuenta, lo que se les debe ni su DNI. Todo eso le
     * llegaba entero: la pantalla lo escondía, pero bastaba abrir la consola
     * del navegador para leerlo. Se corta acá, en el servidor. Su propia
     * ficha le llega completa: es su acuerdo con el centro.
     *
     * @param list<array<string,mixed>> $filas
     * @return list<array<string,mixed>>
     */
    private static function soloLoQueLeToca(array $filas): array
    {
        $veTodo = Auth::veTodoElCentro() || Auth::puede('profesionales.editar');
        $yo = Auth::personaId();
        $publico = ['id', 'name', 'specialty', 'schedule', 'weeklySchedule',
                    'scheduleExceptions', 'active', 'birthday'];
        $salida = [];
        foreach ($filas as $f) {
            $propia = $yo !== null && $f['_persona'] === $yo;
            unset($f['_persona']);
            $salida[] = ($veTodo || $propia) ? $f : array_intersect_key($f, array_flip($publico));
        }
        return $salida;
    }

    /** El día del mes en que se le paga. Fuera de 1..31 no es un día:
     *  se guarda nulo antes que un número que la base rechazaría. */
    private static function diaDelMes($v): ?int
    {
        if ($v === null || $v === '') { return null; }
        $n = (int) $v;
        return ($n >= 1 && $n <= 31) ? $n : null;
    }

    /** @return array<int,list<array>> */
    private function leerExcepciones(): array
    {
        $out = [];
        foreach (Database::todos(
            'SELECT id, persona_id, fecha, tipo, hora_inicio, hora_fin, nota
               FROM persona_horario_excepciones ORDER BY fecha'
        ) as $f) {
            $out[(int) $f['persona_id']][] = [
                'id'    => 'ex' . $f['id'],
                'date'  => (string) $f['fecha'],
                'type'  => (string) $f['tipo'],
                'start' => substr((string) ($f['hora_inicio'] ?? ''), 0, 5),
                'end'   => substr((string) ($f['hora_fin'] ?? ''), 0, 5),
                'note'  => (string) ($f['nota'] ?? ''),
            ];
        }
        return $out;
    }

    public function guardar(mixed $valor): void
    {
        if (!is_array($valor)) {
            return;
        }
        $uids = [];

        foreach ($valor as $item) {
            if (!is_array($item)) {
                continue;
            }
            $personaId = Personas::upsert($item);
            $uids[] = self::txt($item['id'] ?? '');

            $espHabil = $item['specColegiaturaHabilitada'] ?? null;

            Database::query(
                'INSERT INTO profesionales
                    (persona_id, titulo, carrera, especialidad, colegiatura, colegiatura_habil,
                     colegiatura_vence, colegiatura_verificada,
                     colegiatura_esp, colegiatura_esp_habil, colegiatura_esp_vence,
                     modelo_pago, monto_centro_sesion,
                     pago_virtual, pago_presencial, pago_colegio, centro_colegio,
                     alquiler_modo, alquiler_tarifa, horario_texto, saldo_por_pagar,
                     al_dia, ultima_liquidacion, liquidaciones_json,
                     frecuencia_pago, dia_pago,
                     yape, plin, banco, cuenta, cci, titular_cuenta)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                    titulo=VALUES(titulo), carrera=VALUES(carrera),
                    especialidad=VALUES(especialidad), colegiatura=VALUES(colegiatura),
                    colegiatura_habil=VALUES(colegiatura_habil),
                    colegiatura_vence=VALUES(colegiatura_vence),
                    colegiatura_verificada=VALUES(colegiatura_verificada),
                    colegiatura_esp_vence=VALUES(colegiatura_esp_vence),
                    colegiatura_esp=VALUES(colegiatura_esp),
                    colegiatura_esp_habil=VALUES(colegiatura_esp_habil),
                    modelo_pago=VALUES(modelo_pago),
                    monto_centro_sesion=VALUES(monto_centro_sesion),
                    pago_virtual=VALUES(pago_virtual),
                    pago_presencial=VALUES(pago_presencial),
                    pago_colegio=VALUES(pago_colegio),
                    centro_colegio=VALUES(centro_colegio),
                    liquidaciones_json=COALESCE(VALUES(liquidaciones_json), liquidaciones_json),
                    alquiler_modo=VALUES(alquiler_modo),
                    alquiler_tarifa=VALUES(alquiler_tarifa),
                    horario_texto=VALUES(horario_texto),
                    saldo_por_pagar=VALUES(saldo_por_pagar),
                    al_dia=VALUES(al_dia),
                    ultima_liquidacion=VALUES(ultima_liquidacion),
                    frecuencia_pago=VALUES(frecuencia_pago),
                    dia_pago=VALUES(dia_pago),
                    yape=VALUES(yape), plin=VALUES(plin), banco=VALUES(banco),
                    cuenta=VALUES(cuenta), cci=VALUES(cci),
                    titular_cuenta=VALUES(titular_cuenta)',
                [
                    $personaId,
                    self::nz($item['titulo'] ?? null),
                    self::nz($item['carrera'] ?? null),
                    self::nz($item['specialty'] ?? null),
                    self::nz($item['colegiatura'] ?? null),
                    self::bool($item['colegiaturaHabilitada'] ?? true),
                    self::fecha($item['colegiaturaVence'] ?? null),
                    self::fecha($item['colegiaturaVerificada'] ?? null),
                    self::nz($item['specColegiatura'] ?? null),
                    $espHabil === null ? null : self::bool($espHabil),
                    self::fecha($item['specColegiaturaVence'] ?? null),
                    self::enum($item['paymentModel'] ?? null, self::MODELOS, 'Comisión'),
                    self::num($item['centerShareAmount'] ?? 0),
                    self::num($item['pagoVirtual'] ?? 0),
                    self::num($item['pagoPresencial'] ?? 0),
                    self::num($item['pagoColegio'] ?? 0),
                    self::num($item['centroColegio'] ?? 0),
                    self::enum($item['roomRentalMode'] ?? null, self::MODOS, 'Por paciente'),
                    self::num($item['roomRentalRate'] ?? 0),
                    self::nz($item['schedule'] ?? null),
                    self::num($item['amountToPay'] ?? 0),
                    self::bool($item['paid'] ?? true),
                    self::fecha($item['lastSettledDate'] ?? null),
                    // Si no viene la lista no es que no haya pagos: es que esa
                    // pantalla no la mandó. Nulo = se queda la que hay.
                    is_array($item['liquidaciones'] ?? null)
                        ? json_encode($item['liquidaciones'], JSON_UNESCAPED_UNICODE) : null,
                    self::enum($item['frecuenciaPago'] ?? null, self::FRECUENCIAS, 'Mensual'),
                    self::diaDelMes($item['diaPago'] ?? null),
                    self::nz($item['yape'] ?? null),
                    self::nz($item['plin'] ?? null),
                    self::nz($item['banco'] ?? null),
                    self::nz($item['cuenta'] ?? null),
                    self::nz($item['cci'] ?? null),
                    self::nz($item['titularCuenta'] ?? null),
                ]
            );

            Personas::guardarHorario($personaId, 'Profesional', $item['weeklySchedule'] ?? null);
            $this->guardarExcepciones($personaId, $item['scheduleExceptions'] ?? []);
        }

        Personas::bajaFaltantes('profesionales', array_filter($uids));
        $this->subirVersion();
    }

    /**
     * (persona_id, fecha) ya es único, así que sirve de clave natural: se
     * hace upsert sobre ella y solo se borran las fechas que el panel dejó
     * de enviar. Así el id de cada excepción se mantiene estable.
     */
    private function guardarExcepciones(int $personaId, mixed $lista): void
    {
        $fechas = [];
        foreach ((array) $lista as $e) {
            if (!is_array($e)) {
                continue;
            }
            $fecha = self::fecha($e['date'] ?? null);
            // uq_excepcion es (persona_id, fecha): sin fecha o repetida, se omite.
            if ($fecha === null || isset($fechas[$fecha])) {
                continue;
            }
            $fechas[$fecha] = true;

            $tipo = self::enum($e['type'] ?? null, ['Libre','Especial'], 'Libre');
            $ini  = self::hora($e['start'] ?? null);
            $fin  = self::hora($e['end'] ?? null);
            // chk_excepcion_horas: si es 'Especial' necesita un rango válido.
            if ($tipo === 'Especial' && ($ini === null || $fin === null || $fin <= $ini)) {
                $tipo = 'Libre';
                $ini = $fin = null;
            }
            Database::query(
                'INSERT INTO persona_horario_excepciones
                    (persona_id, fecha, tipo, hora_inicio, hora_fin, nota)
                 VALUES (?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                    tipo=VALUES(tipo), hora_inicio=VALUES(hora_inicio),
                    hora_fin=VALUES(hora_fin), nota=VALUES(nota)',
                [$personaId, $fecha, $tipo, $ini, $fin, self::nz($e['note'] ?? null)]
            );
        }

        $sql = 'DELETE FROM persona_horario_excepciones WHERE persona_id = ?';
        $par = [$personaId];
        if ($fechas !== []) {
            $sql .= ' AND fecha NOT IN (' . implode(',', array_fill(0, count($fechas), '?')) . ')';
            $par = [...$par, ...array_keys($fechas)];
        }
        Database::query($sql, $par);
    }
}
