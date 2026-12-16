<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Convierte texto libre de una carta (pegado por el dueño) en filas de platos
 * editables. El parser determinista en PHP es la base confiable: entiende
 * líneas como "Arroz marinero $28.000", "Encocado de camarón - 25000" o
 * "Limonada natural: 6.000" y encabezados de categoría.
 *
 * Si el proveedor de texto configurado (Qwen vía el prefijo "opencode") está
 * disponible y responde JSON válido rápido, se usa como apoyo: solo completa
 * categoría/descripción faltantes o agrega platos que el parser no detectó.
 * Si falla, expira o responde algo inválido, se ignora sin lanzar error al
 * usuario. No se usan APIs de visión ni imágenes.
 */
class MenuImportService
{
    public const DEFAULT_PREP_MINUTES = 15;

    public const MAX_ITEMS = 300;

    public const MAX_TEXT_LENGTH = 20000;

    /**
     * @return array<int, array{category: ?string, name: string, description: ?string, price: float, prep_minutes: int}>
     */
    public function parse(string $text): array
    {
        $text = $this->sanitizeText($text);

        if ($text === '') {
            return [];
        }

        $deterministic = $this->parseDeterministic($text);
        $fromAi = $this->parseWithAi($text);

        if ($fromAi === null) {
            return $deterministic;
        }

        return $this->merge($deterministic, $fromAi);
    }

    /**
     * Parser determinista, sin dependencias externas.
     *
     * @return array<int, array{category: ?string, name: string, description: ?string, price: float, prep_minutes: int}>
     */
    public function parseDeterministic(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $items = [];
        $category = null;

        foreach ($lines as $rawLine) {
            $line = $this->cleanLine($rawLine);

            if ($line === '') {
                continue;
            }

            $price = $this->extractPrice($line);

            if ($price === null) {
                $heading = $this->detectCategory($line);

                if ($heading !== null) {
                    $category = $heading;
                }

                continue;
            }

            $name = $this->cleanName(substr($line, 0, $price['offset']));

            if ($name === '') {
                continue;
            }

            $description = $this->cleanDescription(substr($line, $price['offset'] + $price['length']));

            $items[] = [
                'category' => $category,
                'name' => Str::limit($name, 150, ''),
                'description' => $description !== null ? Str::limit($description, 1000, '') : null,
                'price' => $price['value'],
                'prep_minutes' => self::DEFAULT_PREP_MINUTES,
            ];

            if (count($items) >= self::MAX_ITEMS) {
                break;
            }
        }

        return $items;
    }

    /**
     * Normaliza el precio que llega del formulario editable (puede venir como
     * número o como texto con separadores de miles, ej. "28.000").
     */
    public function toPrice(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return max(0.0, round((float) $value, 2));
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        return $this->normalizePrice($value);
    }

    public function sanitizeText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = str_replace("\u{FEFF}", '', $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? $text;

        if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            $text = mb_substr($text, 0, self::MAX_TEXT_LENGTH);
        }

        return trim($text);
    }

    private function cleanLine(string $line): string
    {
        $line = str_replace("\u{FEFF}", '', $line);
        $line = trim($line);

        if ($line === '') {
            return '';
        }

        // Viñetas de lista al inicio.
        $line = preg_replace('/^\s*[-*•·]\s+(?=\S)/u', '', $line) ?? $line;
        // Negrita/itálica envolvente.
        $line = preg_replace('/^\*\*(.*)\*\*$/u', '$1', $line) ?? $line;
        $line = preg_replace('/^__(.*)__$/u', '$1', $line) ?? $line;
        // Citas markdown.
        $line = preg_replace('/^\s*>\s?/u', '', $line) ?? $line;

        return trim($line);
    }

    /**
     * @return array{offset: int, length: int, value: float}|null
     */
    private function extractPrice(string $line): ?array
    {
        $pattern = '/(?:\$|COP\s*)?\s*(\d{1,3}(?:[.,]\d{3})+(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)\s*(?:pesos|cop)?/iu';

        if (preg_match_all($pattern, $line, $matches, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        $best = null;
        $bestScore = -1;

        foreach ($matches[1] as $index => $capture) {
            [$number, $offset] = $capture;
            $number = trim((string) $number);

            if ($number === '') {
                continue;
            }

            $value = $this->normalizePrice($number);

            if ($value === null) {
                continue;
            }

            $full = (string) ($matches[0][$index][0] ?? $number);
            $score = 0;

            $digits = preg_replace('/\D+/', '', $number) ?? '';
            $digitLength = strlen($digits);

            if ($digitLength >= 4) {
                $score += 2;
            } elseif ($digitLength === 3) {
                $score += 1;
            }

            if (str_contains($full, '$') || preg_match('/cop/i', $full) === 1) {
                $score += 5;
            }

            if (preg_match('/[.,]/', $number) === 1) {
                $score += 3;
            }

            $after = substr($line, $offset + strlen($number));

            if (trim($after) === '' || preg_match('/^\s*(?:pesos|cop)\s*$/iu', $after) === 1) {
                $score += 4;
            }

            $before = $offset > 0 ? substr($line, $offset - 1, 1) : '';

            if ($before !== '' && preg_match('/[a-záéíóúñ]/iu', $before) === 1) {
                $score -= 3;
            }

            if ($score >= $bestScore) {
                $bestScore = $score;
                $best = [
                    'offset' => $offset,
                    'length' => strlen($number),
                    'value' => $value,
                ];
            }
        }

        return $best;
    }

    private function normalizePrice(string $number): ?float
    {
        $number = trim(str_replace([' ', "\u{00A0}"], '', $number));

        if ($number === '' || preg_match('/\d/', $number) !== 1) {
            return null;
        }

        $lastDot = strrpos($number, '.');
        $lastComma = strrpos($number, ',');

        if ($lastDot !== false && $lastComma !== false) {
            if ($lastDot > $lastComma) {
                $number = str_replace(',', '', $number);
            } else {
                $number = str_replace('.', '', $number);
                $number = str_replace(',', '.', $number);
            }
        } elseif ($lastDot !== false) {
            $parts = explode('.', $number);

            if (count($parts) > 2) {
                $number = implode('', $parts);
            } else {
                $decimals = strlen($parts[1] ?? '');
                $number = $decimals === 3 ? $parts[0].$parts[1] : $number;
            }
        } elseif ($lastComma !== false) {
            $parts = explode(',', $number);

            if (count($parts) > 2) {
                $number = implode('', $parts);
            } else {
                $decimals = strlen($parts[1] ?? '');
                $number = $decimals === 3
                    ? $parts[0].$parts[1]
                    : $parts[0].'.'.($parts[1] ?? '');
            }
        }

        if (! is_numeric($number)) {
            return null;
        }

        return max(0.0, round((float) $number, 2));
    }

    private function cleanName(string $value): string
    {
        $value = trim($value);
        $value = preg_replace('/[\s\-–—:|.,;·•\*_\$]+$/u', '', $value) ?? $value;

        return trim($value);
    }

    private function cleanDescription(string $value): ?string
    {
        $value = trim($value);
        $value = preg_replace('/^[\s\-–—:|.,;·•\*_\$]+/u', '', $value) ?? $value;
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function detectCategory(string $line): ?string
    {
        $value = $line;

        if (preg_match('/^#{1,6}\s*(.+)$/u', $value, $matches) === 1) {
            $value = $matches[1];
        } elseif (preg_match('/^\[(.+)\]$/u', $value, $matches) === 1) {
            $value = $matches[1];
        } elseif (preg_match('/^(?:categor[ií]a|secci[oó]n|grupo)\s*[:\-–—]\s*(.+)$/iu', $value, $matches) === 1) {
            $value = $matches[1];
        } else {
            // Línea sin precio: se acepta como encabezado solo si parece una
            // etiqueta corta (sin dígitos ni moneda) y no es decorativa.
            if (preg_match('/\d/', $value) === 1 || str_contains($value, '$')) {
                return null;
            }

            if (preg_match('/^[\s\-=\*_#.·•]+$/u', $value) === 1) {
                return null;
            }
        }

        $value = preg_replace('/[\s:.\-–—|]+$/u', '', trim($value)) ?? $value;
        $value = trim($value);

        if ($value === '' || mb_strlen($value) > 60) {
            return null;
        }

        return Str::limit($value, 80, '');
    }

    /**
     * Consulta la IA (texto) y devuelve filas validadas o null si no está
     * disponible o falla. Nunca lanza excepciones al usuario.
     *
     * @return array<int, array{category: ?string, name: string, description: ?string, price: float, prep_minutes: int}>|null
     */
    private function parseWithAi(string $text): ?array
    {
        $ai = $this->aiSettings();

        if (! in_array($ai['provider'], ['opencode', 'gemini'], true)) {
            return null;
        }

        if ($ai['api_key'] === '' || $ai['model'] === '' || $ai['base_url'] === '') {
            return null;
        }

        $raw = match ($ai['provider']) {
            'opencode' => $this->askOpenCode($text, $ai),
            'gemini' => $this->askGemini($text, $ai),
            default => null,
        };

        if ($raw === null) {
            return null;
        }

        $decoded = $this->decodeJson($raw);

        if ($decoded === []) {
            return null;
        }

        $items = $this->normalizeAiItems($decoded);

        return $items === [] ? null : $items;
    }

    /**
     * @param  array<string, mixed>  $ai
     */
    private function askOpenCode(string $text, array $ai): ?string
    {
        $endpoint = str_ends_with($ai['base_url'], '/chat/completions')
            ? $ai['base_url']
            : $ai['base_url'].'/chat/completions';

        try {
            $response = Http::withToken($ai['api_key'])
                ->connectTimeout($ai['connect_timeout'])
                ->timeout($ai['timeout'])
                ->acceptJson()
                ->post($endpoint, [
                    'model' => $ai['model'],
                    'messages' => [
                        ['role' => 'system', 'content' => $this->systemPrompt()],
                        ['role' => 'user', 'content' => $this->userPrompt($text)],
                    ],
                    'temperature' => 0.1,
                    'max_tokens' => max(700, $ai['max_output_tokens']),
                    'stream' => false,
                ]);

            if (! $response->successful()) {
                $this->logFailure($ai, 'status '.$response->status());

                return null;
            }

            $json = $response->json();
            $json = is_array($json) ? $json : [];
            $content = $json['choices'][0]['message']['content'] ?? null;

            return is_string($content) && trim($content) !== '' ? trim($content) : null;
        } catch (\Throwable $e) {
            $this->logFailure($ai, $e->getMessage());

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $ai
     */
    private function askGemini(string $text, array $ai): ?string
    {
        $endpoint = $ai['base_url'].'/v1beta/models/'.rawurlencode($ai['model']).':generateContent';
        $url = $endpoint.'?key='.rawurlencode($ai['api_key']);

        try {
            $response = Http::connectTimeout($ai['connect_timeout'])
                ->timeout($ai['timeout'])
                ->acceptJson()
                ->post($url, [
                    'systemInstruction' => ['parts' => [['text' => $this->systemPrompt()]]],
                    'contents' => [[
                        'role' => 'user',
                        'parts' => [['text' => $this->userPrompt($text)]],
                    ]],
                    'generationConfig' => [
                        'temperature' => 0.1,
                        'maxOutputTokens' => max(700, $ai['max_output_tokens']),
                    ],
                ]);

            if (! $response->successful()) {
                $this->logFailure($ai, 'status '.$response->status());

                return null;
            }

            $json = $response->json();
            $json = is_array($json) ? $json : [];
            $content = $json['candidates'][0]['content']['parts'][0]['text'] ?? null;

            return is_string($content) && trim($content) !== '' ? trim($content) : null;
        } catch (\Throwable $e) {
            $this->logFailure($ai, $e->getMessage());

            return null;
        }
    }

    private function systemPrompt(): string
    {
        return implode("\n", [
            'Eres un asistente que digitaliza cartas de restaurante.',
            'Conviertes texto libre de una carta en datos estructurados.',
            'Respondes SIEMPRE con un arreglo JSON válido, sin markdown ni explicaciones.',
        ]);
    }

    private function userPrompt(string $text): string
    {
        return implode("\n", [
            'Extrae todos los platos del siguiente texto de carta.',
            'Texto de la carta:',
            '"""',
            $text,
            '"""',
            '',
            'Reglas:',
            '- Detecta encabezados de categoría (ej. "Entradas", "Bebidas", "Postres").',
            '- Para cada plato devuelve "category" (o null), "name", "description" (o null) y "price" (número sin símbolos, mayor o igual a 0).',
            '- No inventes platos que no estén en el texto. Ignora líneas que no sean platos.',
            '- Si un plato no tiene precio, omítelo.',
            '',
            'Devuelve SOLO un arreglo JSON con este formato:',
            '[{"category":"Bebidas","name":"Limonada natural","description":null,"price":6000}]',
        ]);
    }

    /**
     * @return array<int, mixed>
     */
    private function decodeJson(string $text): array
    {
        $text = trim($text);
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text) ?? $text;
        $text = trim($text);

        $decoded = json_decode($text, true);

        if (is_array($decoded)) {
            return $this->unwrap($decoded);
        }

        if (preg_match('/\[.*\]/s', $text, $matches) === 1) {
            $decoded = json_decode($matches[0], true);

            if (is_array($decoded)) {
                return $this->unwrap($decoded);
            }
        }

        if (preg_match('/\{.*\}/s', $text, $matches) === 1) {
            $decoded = json_decode($matches[0], true);

            if (is_array($decoded)) {
                return $this->unwrap($decoded);
            }
        }

        return [];
    }

    /**
     * @param  array<string|int, mixed>  $decoded
     * @return array<int, mixed>
     */
    private function unwrap(array $decoded): array
    {
        foreach (['items', 'dishes', 'platos', 'menu'] as $key) {
            if (isset($decoded[$key]) && is_array($decoded[$key])) {
                return array_values($decoded[$key]);
            }
        }

        return array_values($decoded);
    }

    /**
     * @param  array<int, mixed>  $raw
     * @return array<int, array{category: ?string, name: string, description: ?string, price: float, prep_minutes: int}>
     */
    private function normalizeAiItems(array $raw): array
    {
        $items = [];

        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $name = trim((string) ($entry['name'] ?? $entry['nombre'] ?? ''));

            if ($name === '') {
                continue;
            }

            $priceRaw = $entry['price'] ?? $entry['precio'] ?? null;

            if (! is_numeric($priceRaw)) {
                continue;
            }

            $price = (float) $priceRaw;

            if ($price < 0) {
                continue;
            }

            $category = trim((string) ($entry['category'] ?? $entry['categoria'] ?? ''));
            $description = trim((string) ($entry['description'] ?? $entry['descripcion'] ?? ''));
            $prep = $entry['prep_minutes'] ?? self::DEFAULT_PREP_MINUTES;
            $prep = is_numeric($prep) ? (int) $prep : self::DEFAULT_PREP_MINUTES;

            $items[] = [
                'category' => $category !== '' ? Str::limit($category, 80, '') : null,
                'name' => Str::limit($name, 150, ''),
                'description' => $description !== '' ? Str::limit($description, 1000, '') : null,
                'price' => round(max(0, $price), 2),
                'prep_minutes' => max(1, min(240, $prep)),
            ];

            if (count($items) >= self::MAX_ITEMS) {
                break;
            }
        }

        return $items;
    }

    /**
     * El parser determinista manda: la IA solo completa datos faltantes del
     * mismo plato o agrega platos que no se detectaron por texto.
     *
     * @param  array<int, array{category: ?string, name: string, description: ?string, price: float, prep_minutes: int}>  $deterministic
     * @param  array<int, array{category: ?string, name: string, description: ?string, price: float, prep_minutes: int}>  $ai
     * @return array<int, array{category: ?string, name: string, description: ?string, price: float, prep_minutes: int}>
     */
    private function merge(array $deterministic, array $ai): array
    {
        $merged = $deterministic;
        $index = [];

        foreach ($merged as $position => $row) {
            $index[$this->nameKey($row['name'])] = $position;
        }

        foreach ($ai as $row) {
            $key = $this->nameKey($row['name']);

            if (isset($index[$key])) {
                $position = $index[$key];

                if (($merged[$position]['category'] ?? null) === null && ($row['category'] ?? null) !== null) {
                    $merged[$position]['category'] = $row['category'];
                }

                if (($merged[$position]['description'] ?? null) === null && ($row['description'] ?? null) !== null) {
                    $merged[$position]['description'] = $row['description'];
                }

                continue;
            }

            $index[$key] = count($merged);
            $merged[] = $row;

            if (count($merged) >= self::MAX_ITEMS) {
                break;
            }
        }

        return $merged;
    }

    private function nameKey(string $name): string
    {
        return Str::lower(Str::ascii(trim($name)));
    }

    /**
     * @param  array<string, mixed>  $ai
     */
    private function logFailure(array $ai, string $reason): void
    {
        Log::warning('MenuImportService: fallo al consultar la IA, se usa el parser determinista', [
            'provider' => $ai['provider'] ?? '',
            'model' => $ai['model'] ?? '',
            'used_ai' => false,
            'reason' => str_replace((string) ($ai['api_key'] ?? ''), '[redacted]', $reason),
        ]);
    }

    /**
     * @return array{provider: string, model: string, base_url: string, api_key: string, timeout: int, connect_timeout: int, max_output_tokens: int}
     */
    private function aiSettings(): array
    {
        $config = config('services.ai', []);
        $provider = strtolower(trim((string) ($config['provider'] ?? 'opencode'))) ?: 'opencode';
        $providers = is_array($config['providers'] ?? null) ? $config['providers'] : [];
        $defaults = is_array($providers[$provider] ?? null) ? $providers[$provider] : [];

        return [
            'provider' => $provider,
            'model' => trim((string) ($config['model'] ?? $defaults['model'] ?? '')),
            'base_url' => rtrim(trim((string) ($config['base_url'] ?? $defaults['base_url'] ?? '')), '/'),
            'api_key' => trim((string) ($config['api_key'] ?? '')),
            // Se limita el tiempo para que una respuesta lenta caiga pronto al
            // parser determinista en lugar de bloquear la vista previa.
            'timeout' => max(3, min(12, (int) ($config['timeout'] ?? $defaults['timeout'] ?? 8))),
            'connect_timeout' => max(1, min(5, (int) ($config['connect_timeout'] ?? $defaults['connect_timeout'] ?? 3))),
            'max_output_tokens' => max(500, (int) ($config['max_output_tokens'] ?? 500)),
        ];
    }
}
