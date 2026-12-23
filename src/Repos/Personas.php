<?php
declare(strict_types=1);

namespace Centro\Repos;

use Centro\Database;
use Centro\Repositorio as R;

/**
 * Alta y actualización de la parte común de una persona.
 *
 * Los tres subtipos (paciente, profesional, practicante) comparten los
 * mismos datos base. Este helper los resuelve una sola vez y devuelve el
 * persona_id que usan los repositorios de cada subtipo.
 */
final class Personas
{
    /** Días de la semana del panel -> numeración ISO (1 = lunes). */
    public const DIAS = [
        'Lunes' => 1, 'Martes' => 2, 'Miercoles' => 3, 'Jueves' => 4,
        'Viernes' => 5, 'Sabado' => 6, 'Domingo' => 7,
    ];

    /** @return array<int,string> ISO -> clave del panel */
    public static function diasInverso(): array
    {
        return array_flip(self::DIAS);
    }

    /**
     * Inserta o actualiza una persona a partir de un elemento del panel.
     *
     * Si el documento ya existe en otra ficha, se REUTILIZA esa persona en
     * vez de fallar: es exactamente el caso que motiva el supertipo (un
     * practicante que pasa a profesional, un profesional que además se
     * atiende como paciente).
     */
    public static function upsert(array $item): int
    {
        $uid       = R::txt($item['id'] ?? '') ?: R::nuevoUid();
        $documento = self::soloDocumento($item['dni'] ?? null);

        $id = Database::valor('SELECT id FROM personas WHERE uid = ?', [$uid]);
        if ($id === null && $documento !== null) {
            $id = Database::valor(
                'SELECT id FROM personas WHERE documento = ? AND tipo_documento = ?',
                [$documento, self::tipoDocumento($documento)]
            );
        }

        $campos = [
            'documento'      => $documento,
            'tipo_documento' => self::tipoDocumento($documento),
            'nombres'        => R::txt($item['name'] ?? '') ?: 'Sin nombre',
            // La fecha completa cuando el panel la tiene; el mes-día siempre,
            // porque es lo que usan las alertas de cumpleaños. El trigger
            // trg_persona_cumple deriva el mes-día si llega la fecha completa.
            'fecha_nacimiento' => R::fecha($item['birthDate'] ?? null),
            'dia_cumple'     => R::diaMes($item['birthday'] ?? null),
            'telefono'       => R::nz($item['phone'] ?? null),
            'email'          => R::nz($item['email'] ?? null),
            'notas'          => R::nz($item['notes'] ?? null),
            'activo'         => array_key_exists('active', $item) ? R::bool($item['active']) : 1,
            'eliminado_en'   => null,
        ];

        // La fecha completa solo la manda la ficha del paciente. Si no viene
        // —la lista de profesionales no la trae—, no se toca: si no, cada
        // guardado de esa lista la dejaba en blanco y solo sobrevivía el
        // día y mes del cumpleaños.
        if (!array_key_exists('birthDate', $item)) {
            unset($campos['fecha_nacimiento']);
        }

        // El sexo solo lo pregunta la ficha del paciente. Si el elemento no
        // lo trae, la columna no se toca: un profesional que además se
        // atiende como paciente perdería el dato cada vez que se guardara
        // la lista de profesionales.
        if (array_key_exists('sex', $item)) {
            $campos['sexo'] = self::sexoEnum($item['sex']);
        }

        if ($id !== null) {
            $id = (int) $id;
            $set = implode(', ', array_map(static fn($c) => "$c = ?", array_keys($campos)));
            Database::query(
                "UPDATE personas SET {$set}, uid = COALESCE(uid, ?) WHERE id = ?",
                [...array_values($campos), $uid, $id]
            );
            return $id;
        }

        $campos['uid'] = $uid;
        $cols = implode(', ', array_keys($campos));
        $ph   = implode(', ', array_fill(0, count($campos), '?'));
        Database::query("INSERT INTO personas ({$cols}) VALUES ({$ph})", array_values($campos));
        return Database::ultimoId();
    }

    /**
     * El prototipo permite escribir cualquier cosa en el campo DNI. Solo se
     * guarda como documento lo que parece uno; el resto se descarta para no
     * chocar contra el UNIQUE con basura repetida ('-', 'no tiene', ...).
     */
    public static function soloDocumento(mixed $v): ?string
    {
        $s = R::nz($v);
        if ($s === null) {
            return null;
        }
        $s = preg_replace('/\s+/', '', $s) ?? '';
        return preg_match('/^[0-9A-Za-z]{6,20}$/', $s) === 1 ? strtoupper($s) : null;
    }

    /**
     * Sexo del panel ('Femenino', 'Masculino', 'Otro') -> ENUM de la base.
     * Se acepta también la inicial, por si el dato viene de una migración.
     */
    public static function sexoEnum(mixed $v): ?string
    {
        $s = mb_strtoupper(R::txt($v));
        return match (true) {
            str_starts_with($s, 'F') => 'F',
            str_starts_with($s, 'M') => 'M',
            str_starts_with($s, 'O'), $s === 'X' => 'X',
            default => null,
        };
    }

    /** ENUM de la base -> la palabra que muestra el panel. */
    public static function sexoTexto(mixed $v): string
    {
        return match (R::txt($v)) {
            'F' => 'Femenino',
            'M' => 'Masculino',
            'X' => 'Otro',
            default => '',
        };
    }

    private static function tipoDocumento(?string $doc): string
    {
        if ($doc === null) {
            return 'SIN';
        }
        if (preg_match('/^\d{8}$/', $doc) === 1) {
            return 'DNI';
        }
        if (preg_match('/^\d{11}$/', $doc) === 1) {
            return 'RUC';
        }
        return 'CE';
    }

    /** Da de baja lógica a las personas de un subtipo que ya no vienen. */
    public static function bajaFaltantes(string $subtipo, array $uidsVigentes): void
    {
        $todas = R::mapaPersonas($subtipo);
        // Mismo freno que en citas: una lista vacía es casi siempre una
        // lectura fallida, y dar de baja a todos los pacientes por eso
        // sería convertir un error de pantalla en pérdida de datos.
        // Se cuentan las VIVAS: con las ya eliminadas adentro decía «hay 4»
        // a quien solo tenía una, y con la lista vacía no dejaba guardar nunca.
        R::noVaciarTodo($subtipo, $uidsVigentes, (int) Database::valor(
            "SELECT COUNT(*) FROM personas p JOIN {$subtipo} s ON s.persona_id = p.id WHERE p.eliminado_en IS NULL"));
        $sobran = array_diff_key($todas, array_flip($uidsVigentes));
        foreach ($sobran as $id) {
            // Nunca DELETE: la historia clínica, los pagos y las citas de esa
            // persona deben sobrevivir. Se marca como eliminada y deja de
            // aparecer en las lecturas.
            Database::query(
                'UPDATE personas SET eliminado_en = NOW() WHERE id = ? AND eliminado_en IS NULL',
                [$id]
            );
        }
    }

    /** Los turnos de un día, en orden, sin los imposibles y sin que se pisen. */
    public static function turnosLimpios(array $turnos): array
    {
        $ok = [];
        foreach ($turnos as $t) {
            $ini = is_array($t) ? R::hora($t['start'] ?? null) : null;
            $fin = is_array($t) ? R::hora($t['end'] ?? null) : null;
            if ($ini !== null && $fin !== null && $fin > $ini) {
                $ok[] = [$ini, $fin];
            }
        }
        sort($ok);
        $salida = [];
        foreach ($ok as [$ini, $fin]) {
            $u = count($salida) - 1;
            if ($u >= 0 && $ini <= $salida[$u][1]) {
                $salida[$u][1] = max($salida[$u][1], $fin);   // se pisan: son uno solo
            } else {
                $salida[] = [$ini, $fin];
            }
        }
        return array_slice($salida, 0, 4);
    }

    /**
     * Guarda el horario semanal del panel como filas de persona_horarios:
     * una por turno. Quien trabaja de 8 a 13 en MAGUSA, se va a otro lugar
     * y vuelve a las 16 tiene dos filas ese día, y el hueco del medio no
     * es hora suya de aquí.
     */
    public static function guardarHorario(int $personaId, string $rol, mixed $weeklySchedule): void
    {
        $tenia = [];
        foreach (Database::todos(
            'SELECT dia_semana, hora_inicio, hora_fin FROM persona_horarios
              WHERE persona_id = ? AND rol = ? AND activo = 1 ORDER BY hora_inicio',
            [$personaId, $rol]
        ) as $f) {
            $tenia[(int) $f['dia_semana']][] = ['start' => substr((string) $f['hora_inicio'], 0, 5),
                                                'end'   => substr((string) $f['hora_fin'], 0, 5)];
        }        Database::query(
            'DELETE FROM persona_horarios WHERE persona_id = ? AND rol = ?',
            [$personaId, $rol]
        );
        if (!is_array($weeklySchedule)) {
            return;
        }
        foreach (self::DIAS as $clave => $iso) {
            $d = $weeklySchedule[$clave] ?? null;
            if (!is_array($d)) {
                continue;
            }
            $activo = R::bool($d['active'] ?? false);
            $corrido = ['start' => $d['start'] ?? '09:00', 'end' => $d['end'] ?? '18:00'];
            $turnos = is_array($d['turnos'] ?? null) && $activo ? $d['turnos'] : [$corrido];
            // Una pantalla abierta desde antes no conoce los turnos y manda
            // solo el principio y el fin del día: si son los mismos que hay,
            // no los cambió ella, y guardarlos borraría el hueco del medio.
            $hay = $tenia[$iso] ?? [];
            if (!isset($d['turnos']) && $activo && count($hay) > 1
                && substr((string) $corrido['start'], 0, 5) === $hay[0]['start']
                && substr((string) $corrido['end'], 0, 5) === $hay[count($hay) - 1]['end']) {
                $turnos = $hay;
            }
            foreach (self::turnosLimpios($turnos) as [$ini, $fin]) Database::query(
                'INSERT INTO persona_horarios (persona_id, rol, dia_semana, hora_inicio, hora_fin, activo)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$personaId, $rol, $iso, $ini, $fin, $activo]
            );
        }
    }

    /** Reconstruye el objeto weeklySchedule que espera el panel. */
    public static function leerHorarios(string $rol): array
    {
        $inverso = self::diasInverso();
        $out = [];
        $filas = Database::todos(
            'SELECT p.uid, h.dia_semana, h.hora_inicio, h.hora_fin, h.activo
               FROM persona_horarios h
               JOIN personas p ON p.id = h.persona_id
              WHERE h.rol = ?
              ORDER BY h.hora_inicio',
            [$rol]
        );
        foreach ($filas as $f) {
            $uid = (string) $f['uid'];
            $out[$uid] ??= [];
            $dia = $inverso[(int) $f['dia_semana']];
            $t = ['start' => substr((string) $f['hora_inicio'], 0, 5), 'end' => substr((string) $f['hora_fin'], 0, 5)];
            // start y end siguen siendo el principio y el fin del día; las
            // horas en que de verdad está son las de 'turnos'.
            $out[$uid][$dia] ??= ['active' => (int) $f['activo'] === 1, 'start' => $t['start'], 'end' => $t['end'], 'turnos' => []];
            $out[$uid][$dia]['end'] = max($out[$uid][$dia]['end'], $t['end']);
            $out[$uid][$dia]['turnos'][] = $t;
        }
        return $out;
    }
}
