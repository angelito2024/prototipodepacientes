<?php
declare(strict_types=1);

namespace Centro;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\RateLimitException;
use RuntimeException;

/**
 * El asistente de IA de la historia clínica.
 *
 * La psicóloga pega lo que anotó en la sesión, tal como lo anotó, y el
 * asistente le devuelve una propuesta para los cuatro campos de la nota
 * (S, O, A, P) más los hallazgos que conviene no pasar por alto. Ella la
 * revisa, la corrige y la guarda; firmar sigue siendo cosa suya. El
 * asistente no guarda nada: solo propone.
 *
 * Tres cuidados, porque son datos de salud y salen del centro:
 *
 *   · Antes de enviar, el nombre, el DNI, el teléfono y el correo del
 *     paciente y de sus apoderados se cambian por marcadores
 *     ([PACIENTE], [APODERADO 1]…), y se restituyen al volver. Lo que
 *     viaja son las notas de la sesión, no a quién pertenecen.
 *   · Se envían las notas de ESTA sesión y la edad, nada de la historia
 *     anterior: lo mínimo para hacer el trabajo.
 *   · Queda en `auditoria` quién lo usó, para qué paciente y cuándo, como
 *     queda quién abrió una historia.
 *
 * La clave de Anthropic vive en `integraciones` (como el token de DNI): la
 * usa solo el servidor y nunca viaja al navegador.
 */
final class Asistente
{
    private const MODELO   = 'claude-opus-5-5';
    private const MAX_NOTA = 20000;      // caracteres que se aceptan pegados
    private const POR_HORA = 40;         // usos por persona y hora

    private const SISTEMA = <<<'TXT'
Eres el asistente de documentación clínica de un centro psicológico en el Perú.
Una psicóloga colegiada te pega las notas que tomó durante una sesión, en borrador
y desordenadas. Tu trabajo es ordenarlas en una nota de evolución SOAP en español,
en el registro profesional que se usa en una historia clínica.

Reglas:
- Usa SOLO lo que está en las notas. No inventes síntomas, puntajes, diagnósticos,
  antecedentes ni acuerdos. Si algo no está, no lo pongas; si una sección queda sin
  información, escribe "Sin información registrada en las notas."
- S (subjetivo): lo que refiere el paciente o su familia, en tercera persona.
- O (objetivo): lo que la psicóloga observó (conducta, afecto, lenguaje, aspecto,
  pruebas aplicadas con su resultado si lo anotó).
- A (análisis): la lectura clínica que se desprende de las notas, prudente y sin
  diagnosticar por tu cuenta. Si la psicóloga escribió una hipótesis, recógela
  como suya.
- P (plan): tareas, próximos pasos, derivaciones y lo acordado para la siguiente
  sesión.
- Los nombres llegan cambiados por marcadores como [PACIENTE] o [APODERADO 1].
  Escribe "el paciente" o "la paciente" en el texto; usa un marcador solo cuando
  haga falta distinguir a una persona, y entonces cópialo tal cual.
- Hallazgos: lo que la psicóloga no debería pasar por alto. Si hay cualquier
  indicio de riesgo (ideas de muerte o de hacerse daño, autolesiones, violencia,
  abuso, negligencia, consumo), va PRIMERO y con tipo "riesgo", aunque en las notas
  aparezca de pasada. Si no hay ninguno, no lo inventes.
- Faltantes: datos que una nota completa suele llevar y estas notas no traen
  (por ejemplo, si no se anotó el estado de ánimo observado o la tarea pactada).
- Sé conciso: frases claras, sin relleno. Es un borrador que ella va a corregir.
TXT;

    public static function configurado(): bool
    {
        return Database::hayTabla('integraciones')
            && (string) (Database::valor(
                "SELECT valor FROM integraciones WHERE clave = 'anthropic_api_key'"
            ) ?? '') !== '';
    }

    /**
     * El modo gratuito: en vez de llamar a la API, arma el texto para que
     * la psicóloga lo pegue en SU cuenta de claude.ai (la gratuita alcanza)
     * y traiga la respuesta de vuelta. Mismos cuidados que el automático —
     * datos tapados, solo pacientes propios, queda registrado—; lo que
     * cambia es quién hace el viaje. Devuelve el texto y cómo restituir
     * los nombres al volver.
     *
     * @return array{texto:string, vuelta:array<string,string>}
     */
    public static function textoParaCopiar(string $pacienteUid, string $notas, string $fecha): array
    {
        $notas = self::validarNotas($notas);
        $p = self::paciente($pacienteUid);
        self::limitarUso();
        [$mapa, $vuelta] = self::marcadores($p);
        $texto = self::SISTEMA
            . "\n\nResponde ÚNICAMENTE con un objeto JSON, sin texto antes ni después, con esta forma exacta:\n"
            . '{"subjetivo":"…","objetivo":"…","analisis":"…","plan":"…",'
            . '"hallazgos":[{"texto":"…","tipo":"riesgo|clinico|seguimiento"}],"faltantes":["…"]}'
            . "\n\n" . self::contexto($p, $fecha)
            . "\n\nNotas de la sesión:\n<notas>\n" . self::anonimizar($notas, $mapa) . "\n</notas>";
        Auth::auditar('ASISTENTE_IA_COPIA', Auth::usuarioId(),
            ['paciente' => $pacienteUid, 'caracteres' => mb_strlen($notas)], 'hc_evoluciones');
        return ['texto' => $texto, 'vuelta' => $vuelta];
    }

    private static function validarNotas(string $notas): string
    {
        $notas = trim($notas);
        if (mb_strlen($notas) < 20) {
            throw new RuntimeException('Pega las notas de la sesión: con tan poco texto no hay qué ordenar.');
        }
        if (mb_strlen($notas) > self::MAX_NOTA) {
            throw new RuntimeException('Son demasiadas notas para una sola sesión (más de 20 000 caracteres). '
                . 'Pega solo las de esta sesión.');
        }
        return $notas;
    }

    private static function contexto(array $p, string $fecha): string
    {
        return 'Fecha de la sesión: ' . ($fecha ?: date('Y-m-d'))
            . ($p['edad'] !== null ? '. Edad del paciente: ' . $p['edad'] . ' años' : '')
            . ($p['sexo'] ? '. Sexo: ' . ($p['sexo'] === 'F' ? 'femenino' : ($p['sexo'] === 'M' ? 'masculino' : 'otro')) : '')
            . ($p['es_menor'] ? '. Es menor de edad (vino con su apoderado).' : '.');
    }

    /**
     * @return array{s:string, o:string, a:string, p:string,
     *               hallazgos:list<array{texto:string,tipo:string}>, faltantes:list<string>}
     */
    public static function propuestaDeNota(string $pacienteUid, string $notas, string $fecha): array
    {
        $notas = self::validarNotas($notas);
        $p = self::paciente($pacienteUid);
        self::limitarUso();

        $clave = (string) (Database::valor(
            "SELECT valor FROM integraciones WHERE clave = 'anthropic_api_key'"
        ) ?? '');
        if ($clave === '') {
            throw new RuntimeException('El asistente todavía no está activado: falta poner la clave de '
                . 'Anthropic en Datos del centro.');
        }

        // La librería de Anthropic vive en vendor/ (Composer). Se carga recién
        // acá: el resto del sistema no la necesita y sigue sin dependencias.
        $autoload = __DIR__ . '/../vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new RuntimeException('Falta instalar la librería del asistente: corre «composer install» '
                . 'en la carpeta del panel.');
        }
        require_once $autoload;

        [$mapa, $vuelta] = self::marcadores($p);
        $anonimas = self::anonimizar($notas, $mapa);
        $contexto = self::contexto($p, $fecha);

        $cliente = new Client(apiKey: $clave);
        try {
            $r = $cliente->beta->messages->create(
                model: self::MODELO,
                maxTokens: 8000,
                system: self::SISTEMA,
                messages: [[
                    'role' => 'user',
                    'content' => $contexto . "\n\nNotas de la sesión:\n<notas>\n" . $anonimas . "\n</notas>",
                ]],
                outputConfig: [
                    'effort' => 'medium',
                    'format' => ['type' => 'json_schema', 'schema' => self::esquema()],
                ],
                // Si el modelo declina por política, el servidor reintenta
                // con su respaldo por defecto en vez de dejarla sin nada.
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (AuthenticationException) {
            throw new RuntimeException('La clave de Anthropic no es válida. Revísala en Datos del centro.');
        } catch (RateLimitException) {
            throw new RuntimeException('El asistente está atendiendo muchas solicitudes. Espera un minuto y vuelve a intentarlo.');
        } catch (APIStatusException $e) {
            error_log('[asistente] ' . $e->getMessage());
            throw new RuntimeException('El asistente no pudo responder ahora. Vuelve a intentarlo en un momento.');
        } catch (APIConnectionException) {
            throw new RuntimeException('No hay conexión con el asistente. Revisa el internet del centro.');
        }

        if ($r->stopReason === 'refusal') {
            throw new RuntimeException('El asistente no quiso procesar estas notas. Escríbelas a mano esta vez.');
        }
        if ($r->stopReason === 'max_tokens') {
            throw new RuntimeException('La respuesta salió cortada. Prueba pegando menos texto.');
        }
        $json = null;
        foreach ($r->content as $b) {
            if ($b->type === 'text') {
                $json = json_decode($b->text, true);
                break;
            }
        }
        if (!is_array($json)) {
            throw new RuntimeException('El asistente devolvió algo que no se pudo leer. Vuelve a intentarlo.');
        }

        $volver = static fn(string $t): string => strtr($t, $vuelta);
        Auth::auditar('ASISTENTE_IA_NOTA', Auth::usuarioId(), [
            'paciente'  => $pacienteUid,
            'caracteres' => mb_strlen($notas),
            'tokens'    => ['entrada' => $r->usage->inputTokens ?? null, 'salida' => $r->usage->outputTokens ?? null],
        ], 'hc_evoluciones');

        return [
            's' => $volver((string) ($json['subjetivo'] ?? '')),
            'o' => $volver((string) ($json['objetivo'] ?? '')),
            'a' => $volver((string) ($json['analisis'] ?? '')),
            'p' => $volver((string) ($json['plan'] ?? '')),
            'hallazgos' => array_values(array_map(static fn($h) => [
                'texto' => $volver((string) ($h['texto'] ?? '')),
                'tipo'  => (string) ($h['tipo'] ?? 'clinico'),
            ], is_array($json['hallazgos'] ?? null) ? $json['hallazgos'] : [])),
            'faltantes' => array_values(array_map(
                static fn($f) => $volver((string) $f),
                is_array($json['faltantes'] ?? null) ? $json['faltantes'] : []
            )),
        ];
    }

    private static function esquema(): array
    {
        $texto = ['type' => 'string'];
        return [
            'type' => 'object',
            'properties' => [
                'subjetivo' => $texto, 'objetivo' => $texto, 'analisis' => $texto, 'plan' => $texto,
                'hallazgos' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'texto' => $texto,
                        'tipo'  => ['type' => 'string', 'enum' => ['riesgo', 'clinico', 'seguimiento']],
                    ],
                    'required' => ['texto', 'tipo'],
                    'additionalProperties' => false,
                ]],
                'faltantes' => ['type' => 'array', 'items' => $texto],
            ],
            'required' => ['subjetivo', 'objetivo', 'analisis', 'plan', 'hallazgos', 'faltantes'],
            'additionalProperties' => false,
        ];
    }

    /** El paciente, si quien pide puede verlo. Lo mismo que Historia::puedoVerla. */
    private static function paciente(string $uid): array
    {
        $p = Database::uno(
            'SELECT p.id, p.nombres, p.apellido_paterno, p.apellido_materno, p.documento,
                    p.telefono, p.telefono_alt, p.email, p.fecha_nacimiento, p.sexo,
                    pa.es_menor, pa.profesional_id
               FROM personas p JOIN pacientes pa ON pa.persona_id = p.id
              WHERE p.uid = ? AND p.eliminado_en IS NULL',
            [$uid]
        );
        if ($p === null) {
            throw new RuntimeException('Ese paciente ya no está en el sistema.');
        }
        if (!Auth::veTodoElCentro() && (int) ($p['profesional_id'] ?? 0) !== (Auth::personaId() ?? -1)) {
            Auth::auditar('PERMISO_DENEGADO', Auth::usuarioId(), ['accion' => 'asistente', 'paciente' => $uid], 'hc_evoluciones');
            throw new RuntimeException('Ese paciente no es tuyo: el asistente solo trabaja con tus pacientes.');
        }
        $p['edad'] = $p['fecha_nacimiento']
            ? (int) (new \DateTime((string) $p['fecha_nacimiento']))->diff(new \DateTime())->y : null;
        $p['acompanantes'] = Database::todos(
            'SELECT nombre, documento, telefono, email FROM paciente_acompanantes
              WHERE paciente_id = ? ORDER BY orden, id',
            [(int) $p['id']]
        );
        return $p;
    }

    /**
     * Qué se reemplaza y por qué. Devuelve [ida, vuelta]: lo que se
     * cambia antes de enviar y cómo se restituye al volver.
     */
    private static function marcadores(array $p): array
    {
        $ida = [];
        $vuelta = [];
        $nombres = trim((string) $p['nombres']);
        $pila = preg_split('/\s+/', $nombres)[0] ?? $nombres;
        $completo = trim($nombres . ' ' . $p['apellido_paterno'] . ' ' . $p['apellido_materno']);
        $vuelta['[PACIENTE]'] = self::bonito($pila);
        foreach ([$completo, $nombres, (string) $p['apellido_paterno'], (string) $p['apellido_materno']] as $n) {
            self::agregarNombre($ida, $n, '[PACIENTE]');
        }
        foreach (preg_split('/\s+/', $nombres) ?: [] as $n) {
            self::agregarNombre($ida, $n, '[PACIENTE]');
        }
        foreach ([$p['documento'], $p['telefono'], $p['telefono_alt'], $p['email']] as $dato) {
            if ($dato) { $ida[(string) $dato] = '[DATO PERSONAL]'; }
        }
        foreach ($p['acompanantes'] as $i => $a) {
            $marca = '[APODERADO ' . ($i + 1) . ']';
            $vuelta[$marca] = self::bonito(preg_split('/\s+/', trim((string) $a['nombre']))[0] ?? '');
            self::agregarNombre($ida, (string) $a['nombre'], $marca);
            foreach (preg_split('/\s+/', trim((string) $a['nombre'])) ?: [] as $n) {
                self::agregarNombre($ida, $n, $marca);
            }
            foreach ([$a['documento'], $a['telefono'], $a['email']] as $dato) {
                if ($dato) { $ida[(string) $dato] = '[DATO PERSONAL]'; }
            }
        }
        // Lo más largo primero: «Mateo Quispe» antes que «Mateo».
        uksort($ida, static fn($x, $y) => mb_strlen((string) $y) <=> mb_strlen((string) $x));
        return [$ida, $vuelta];
    }

    private static function agregarNombre(array &$ida, string $nombre, string $marca): void
    {
        $nombre = trim($nombre);
        // Palabras de menos de 3 letras («de», «la») no son un nombre.
        if (mb_strlen($nombre) >= 3) {
            $ida[$nombre] = $marca;
        }
    }

    /** Reemplaza sin importar mayúsculas ni tildes, y solo palabras enteras. */
    private static function anonimizar(string $texto, array $ida): string
    {
        foreach ($ida as $buscar => $marca) {
            $buscar = (string) $buscar;
            $patron = '/(?<![\p{L}\p{N}])' . self::sinTildesRegex($buscar) . '(?![\p{L}\p{N}])/iu';
            $texto = preg_replace($patron, $marca, $texto) ?? $texto;
        }
        // Y lo que tenga forma de dato aunque no esté en la ficha: un DNI
        // o un celular que se anotó de pasada, un correo.
        $texto = preg_replace('/\b\d{8}\b/u', '[DATO PERSONAL]', $texto) ?? $texto;
        $texto = preg_replace('/\b9\d{2}[\s-]?\d{3}[\s-]?\d{3}\b/u', '[DATO PERSONAL]', $texto) ?? $texto;
        $texto = preg_replace('/[\w.+-]+@[\w-]+\.[\w.]+/u', '[DATO PERSONAL]', $texto) ?? $texto;
        // «Mateo José Quispe» sale como tres marcadores seguidos: son uno.
        $texto = preg_replace('/(\[[A-ZÁÉÍÓÚ ]+\d*\])(?:\s+\1)+/u', '$1', $texto) ?? $texto;
        return $texto;
    }

    private static function sinTildesRegex(string $s): string
    {
        $mapa = ['a' => '[aá]', 'e' => '[eé]', 'i' => '[ií]', 'o' => '[oó]', 'u' => '[uúü]', 'n' => '[nñ]'];
        $base = strtr(mb_strtolower($s), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $out = '';
        foreach (preg_split('//u', $base, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $c) {
            $out .= $mapa[$c] ?? (ctype_space($c) ? '\s+' : preg_quote($c, '/'));
        }
        return $out;
    }

    private static function bonito(string $n): string
    {
        return mb_convert_case(mb_strtolower(trim($n)), MB_CASE_TITLE);
    }

    private static function limitarUso(): void
    {
        $usos = (int) Database::valor(
            "SELECT COUNT(*) FROM auditoria WHERE accion = 'ASISTENTE_IA_NOTA'
                AND usuario_id <=> ? AND creado_en >= NOW() - INTERVAL 1 HOUR",
            [Auth::usuarioId()]
        );
        if ($usos >= self::POR_HORA) {
            throw new RuntimeException('Usaste el asistente muchas veces en la última hora. Espera un rato.');
        }
    }
}
