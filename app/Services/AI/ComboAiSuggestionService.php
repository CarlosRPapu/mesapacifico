<?php

namespace App\Services\AI;

use App\Models\Combo;
use App\Models\Product;
use App\Models\Restaurant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Genera propuestas de combos para un restaurante usando la integración de IA
 * ya existente en el proyecto (OpenAI-compatible / Gemini).
 *
 * La IA solo propone una idea; este servicio valida de forma estricta que los
 * productos pertenezcan al restaurante, estén disponibles, tengan cantidades
 * válidas y que el precio respete un descuento coherente (10%-20%). Si la IA
 * falla, no hay clave o responde algo inválido, devuelve un respaldo
 * determinista armado con las categorías/productos reales del restaurante para
 * que la acción nunca rompa la interfaz.
 */
class ComboAiSuggestionService
{
    public const MIN_DISCOUNT = 0.10;
    public const MAX_DISCOUNT = 0.20;
    public const DEFAULT_DISCOUNT = 0.15;
    public const MIN_PROPOSALS = 3;
    public const MAX_PROPOSALS = 4;
    public const MIN_QUANTITY = 1;
    public const MAX_QUANTITY = 20;

    /**
     * Devuelve entre 1 y MAX_PROPOSALS combos validados (idealmente 3-4).
     *
     * @return array<int, array{
     *     name: string,
     *     description: ?string,
     *     price: int,
     *     items: array<int, array{product_id: int, quantity: int, name: string}>,
     *     normal_total: float,
     *     savings: float,
     *     savings_percent: int
     * }>
     */
    public function suggest(Restaurant $restaurant): array
    {
        $products = $this->products($restaurant);

        if ($products->count() < 2) {
            return [];
        }

        $raw = $this->requestAi($restaurant, $products);
        $proposals = $this->normalizeProposals($products, $raw);

        if (count($proposals) < self::MIN_PROPOSALS) {
            $fallback = $this->fallbackProposals($products);
            $proposals = $this->mergeUnique($proposals, $fallback);
        }

        return array_slice($proposals, 0, self::MAX_PROPOSALS);
    }

    /**
     * Guarda un combo sugerido como borrador (is_active = false). No se publica
     * en la carta, el catálogo ni WhatsApp hasta que el dueño lo revise y lo
     * active explícitamente.
     *
     * @param  array{name: string, description?: ?string, price: int|float, items: array<int, array{product_id: int, quantity: int}>}  $proposal
     */
    public function persist(Restaurant $restaurant, array $proposal): Combo
    {
        return DB::transaction(function () use ($restaurant, $proposal): Combo {
            $combo = $restaurant->combos()->create([
                'name' => Str::limit((string) ($proposal['name'] ?? 'Combo'), 120, ''),
                'description' => isset($proposal['description']) && trim((string) $proposal['description']) !== ''
                    ? Str::limit((string) $proposal['description'], 1000, '')
                    : null,
                'price' => (float) ($proposal['price'] ?? 0),
                'is_active' => false,
            ]);

            foreach ((array) ($proposal['items'] ?? []) as $item) {
                $combo->items()->create([
                    'product_id' => (int) ($item['product_id'] ?? 0),
                    'quantity' => max(self::MIN_QUANTITY, (int) ($item['quantity'] ?? 1)),
                ]);
            }

            return $combo;
        });
    }

    /**
     * Genera propuestas deterministas a partir de las categorías/productos
     * disponibles, sin depender de la IA.
     *
     * @return array<int, array{name: string, description: ?string, price: int, items: array<int, array{product_id: int, quantity: int, name: string}>, normal_total: float, savings: float, savings_percent: int}>
     */
    public function fallbackProposals(?Collection $products = null): array
    {
        $products = $products ?? collect();

        if ($products->count() < 2) {
            return [];
        }

        $classified = $this->classify($products);
        $mains = $classified['mains'] !== [] ? $classified['mains'] : $products->all();
        $companions = array_merge($classified['drinks'], $classified['desserts']);

        if ($companions === []) {
            $companions = $products->all();
        }

        $proposals = [];
        $seen = [];
        $companionCount = count($companions);
        $index = 0;

        foreach ($mains as $main) {
            if (count($proposals) >= self::MAX_PROPOSALS) {
                break;
            }

            $companion = $this->pickCompanion($companions, $main, $index++);

            if (! $companion instanceof Product) {
                continue;
            }

            $signature = $this->signature([(int) $main->id, (int) $companion->id]);

            if (isset($seen[$signature])) {
                continue;
            }

            $seen[$signature] = true;

            $normal = (float) $main->price + (float) $companion->price;
            $price = $this->priceFor(null, $normal);
            $savings = round($normal - $price, 2);

            $proposals[] = [
                'name' => Str::limit('Combo '.$main->name.' + '.$companion->name, 120, ''),
                'description' => 'Incluye '.$main->name.' y '.$companion->name.'.',
                'price' => $price,
                'items' => [
                    ['product_id' => (int) $main->id, 'quantity' => 1, 'name' => (string) $main->name],
                    ['product_id' => (int) $companion->id, 'quantity' => 1, 'name' => (string) $companion->name],
                ],
                'normal_total' => round($normal, 2),
                'savings' => $savings,
                'savings_percent' => $normal > 0 ? (int) round($savings / $normal * 100) : 0,
            ];
        }

        return $proposals;
    }

    /**
     * Productos activos y disponibles del restaurante autenticado.
     *
     * @return Collection<int, Product>
     */
    private function products(Restaurant $restaurant): Collection
    {
        return Product::query()
            ->with('category:id,name')
            ->where('restaurant_id', $restaurant->id)
            ->orderable()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'restaurant_id', 'category_id', 'name', 'description', 'price', 'stock', 'is_available', 'is_sold_out', 'available'])
            ->filter(fn (Product $product): bool => $product->isOrderable())
            ->values();
    }

    /**
     * Consulta la IA y devuelve el arreglo crudo de propuestas (o vacío).
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, mixed>
     */
    private function requestAi(Restaurant $restaurant, Collection $products): array
    {
        $ai = $this->aiSettings();

        if (! in_array($ai['provider'], ['opencode', 'gemini'], true)) {
            return [];
        }

        if ($ai['api_key'] === '' || $ai['model'] === '' || $ai['base_url'] === '') {
            return [];
        }

        $catalog = $products->map(fn (Product $product): array => [
            'product_id' => (int) $product->id,
            'nombre' => (string) $product->name,
            'categoria' => $product->category?->name,
            'precio' => (float) $product->price,
            'descripcion' => trim((string) $product->description) ?: null,
        ])->values()->all();

        if ($catalog === []) {
            return [];
        }

        $raw = match ($ai['provider']) {
            'opencode' => $this->askOpenCode($restaurant, $catalog, $ai),
            'gemini' => $this->askGemini($restaurant, $catalog, $ai),
            default => null,
        };

        return $this->decodeJson($raw);
    }

    /**
     * @param  array<int, array<string, mixed>>  $catalog
     * @param  array{provider: string, model: string, base_url: string, api_key: string, timeout: int, connect_timeout: int, max_output_tokens: int, reasoning_effort: string, max_attempts: int, retry_delay_ms: int}  $ai
     */
    private function askOpenCode(Restaurant $restaurant, array $catalog, array $ai): ?string
    {
        $endpoint = str_ends_with($ai['base_url'], '/chat/completions')
            ? $ai['base_url']
            : $ai['base_url'].'/chat/completions';

        $payload = [
            'model' => $ai['model'],
            'messages' => [
                ['role' => 'system', 'content' => $this->systemPrompt()],
                ['role' => 'user', 'content' => $this->userPrompt($catalog)],
            ],
            'temperature' => 0.4,
            'max_tokens' => max(700, $ai['max_output_tokens']),
            'stream' => false,
        ];

        if ($ai['reasoning_effort'] !== '') {
            $payload['reasoning_effort'] = $ai['reasoning_effort'];
        }

        try {
            $response = Http::withToken($ai['api_key'])
                ->connectTimeout($ai['connect_timeout'])
                ->timeout($this->requestTimeout($ai))
                ->acceptJson()
                ->post($endpoint, $payload);

            if (! $response->successful()) {
                $this->logFailure($restaurant, $ai, 'status '.$response->status());

                return null;
            }

            $json = $response->json();
            $json = is_array($json) ? $json : [];
            $text = $json['choices'][0]['message']['content'] ?? $json['choices'][0]['text'] ?? null;

            return $this->extractText($text);
        } catch (\Throwable $e) {
            $this->logFailure($restaurant, $ai, $e->getMessage());

            return null;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $catalog
     * @param  array{provider: string, model: string, base_url: string, api_key: string, timeout: int, connect_timeout: int, max_output_tokens: int, reasoning_effort: string, max_attempts: int, retry_delay_ms: int}  $ai
     */
    private function askGemini(Restaurant $restaurant, array $catalog, array $ai): ?string
    {
        $endpoint = $ai['base_url'].'/v1beta/models/'.rawurlencode($ai['model']).':generateContent';
        $url = $endpoint.'?key='.rawurlencode($ai['api_key']);

        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $this->systemPrompt()]],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $this->userPrompt($catalog)]],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.4,
                'maxOutputTokens' => max(700, $ai['max_output_tokens']),
            ],
        ];

        try {
            $response = Http::connectTimeout($ai['connect_timeout'])
                ->timeout($this->requestTimeout($ai))
                ->acceptJson()
                ->post($url, $payload);

            if (! $response->successful()) {
                $this->logFailure($restaurant, $ai, 'status '.$response->status());

                return null;
            }

            $json = $response->json();
            $json = is_array($json) ? $json : [];
            $text = $json['candidates'][0]['content']['parts'][0]['text'] ?? null;

            return $this->extractText($text);
        } catch (\Throwable $e) {
            $this->logFailure($restaurant, $ai, $e->getMessage());

            return null;
        }
    }

    private function systemPrompt(): string
    {
        return implode("\n", [
            'Eres un estratega de menús para restaurantes.',
            'Diseñas combos atractivos y rentables combinando productos complementarios (plato fuerte + bebida, acompañamiento o postre).',
            'Respondes SIEMPRE con un arreglo JSON válido, sin texto adicional, sin markdown y sin explicaciones.',
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $catalog
     */
    private function userPrompt(array $catalog): string
    {
        return implode("\n", [
            'Productos disponibles del restaurante (JSON):',
            json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            '',
            'Genera entre 3 y 4 combos. Reglas obligatorias:',
            '- Cada combo combina al menos 2 productos complementarios (ej. plato fuerte + bebida o acompañamiento/postre).',
            '- Usa SOLO los "product_id" de la lista anterior.',
            '- No repitas el mismo "product_id" dentro de un combo.',
            '- "quantity" debe ser un entero entre 1 y 20.',
            '- El precio del combo debe ser entre 10% y 20% menor que la suma de los precios individuales (suma de precio × cantidad).',
            '- El nombre y la descripción deben ser cortos, en español y atractivos para el cliente.',
            '',
            'Devuelve SOLO un arreglo JSON con este formato exacto:',
            '[{"name":"Combo ...","description":"...","items":[{"product_id":1,"quantity":1}],"price":34000}]',
        ]);
    }

    /**
     * Valida estrictamente las propuestas crudas de la IA.
     *
     * @param  Collection<int, Product>  $products
     * @param  array<int, mixed>  $raw
     * @return array<int, array{name: string, description: ?string, price: int, items: array<int, array{product_id: int, quantity: int, name: string}>, normal_total: float, savings: float, savings_percent: int}>
     */
    private function normalizeProposals(Collection $products, array $raw): array
    {
        $byId = $products->keyBy('id');
        $proposals = [];
        $seen = [];

        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $name = trim((string) ($entry['name'] ?? $entry['nombre'] ?? ''));

            if ($name === '') {
                continue;
            }

            $name = Str::limit($name, 120, '');
            $description = trim((string) ($entry['description'] ?? $entry['descripcion'] ?? ''));
            $description = $description !== '' ? Str::limit($description, 1000, '') : null;

            $items = $entry['items'] ?? $entry['productos'] ?? [];
            $items = is_array($items) ? $items : [];

            $normalizedItems = [];
            $normalTotal = 0.0;
            $ids = [];

            foreach ($items as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $productId = (int) ($row['product_id'] ?? $row['id'] ?? 0);
                $quantity = (int) ($row['quantity'] ?? $row['cantidad'] ?? 0);
                $product = $byId->get($productId);

                if (! $product instanceof Product) {
                    continue; // product_id ajeno al restaurante
                }

                if (! $product->isOrderable()) {
                    continue;
                }

                if ($quantity < self::MIN_QUANTITY || $quantity > self::MAX_QUANTITY) {
                    continue;
                }

                if (isset($normalizedItems[$productId])) {
                    continue; // producto repetido dentro del combo
                }

                $normalizedItems[$productId] = [
                    'product_id' => $productId,
                    'quantity' => $quantity,
                    'name' => (string) $product->name,
                ];
                $normalTotal += (float) $product->price * $quantity;
                $ids[] = $productId;
            }

            if (count($normalizedItems) < 2 || $normalTotal <= 0) {
                continue;
            }

            $signature = $this->signature($ids);

            if (isset($seen[$signature])) {
                continue;
            }

            $seen[$signature] = true;

            $price = $this->priceFor($entry['price'] ?? $entry['precio'] ?? null, $normalTotal);
            $savings = round($normalTotal - $price, 2);

            $proposals[] = [
                'name' => $name,
                'description' => $description,
                'price' => $price,
                'items' => array_values($normalizedItems),
                'normal_total' => round($normalTotal, 2),
                'savings' => $savings,
                'savings_percent' => $normalTotal > 0 ? (int) round($savings / $normalTotal * 100) : 0,
            ];
        }

        return $proposals;
    }

    /**
     * Precio final del combo: respeta el descuento entre 10% y 20% sobre la
     * suma individual. Si la IA propone un precio fuera de rango se ajusta al
     * límite más cercano para no romper el margen.
     */
    private function priceFor(mixed $raw, float $normal): int
    {
        if ($normal <= 0) {
            return 0;
        }

        $min = (int) ceil($normal * (1 - self::MAX_DISCOUNT));
        $max = (int) floor($normal * (1 - self::MIN_DISCOUNT));
        $price = is_numeric($raw) && (float) $raw > 0
            ? (int) round((float) $raw)
            : (int) round($normal * (1 - self::DEFAULT_DISCOUNT));

        $price = max($min, min($max, $price));

        return max(1, $price);
    }

    /**
     * @return array{drinks: array<int, Product>, desserts: array<int, Product>, mains: array<int, Product>}
     */
    private function classify(Collection $products): array
    {
        $drinks = [];
        $desserts = [];
        $mains = [];

        foreach ($products as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            $haystack = Str::lower(Str::ascii(
                trim((string) ($product->category?->name ?? '')).' '.$product->name
            ));

            if ($this->matches($haystack, ['bebida', 'drink', 'jugo', 'refresco', 'limonada', 'gaseosa', 'agua', 'cerveza', 'cafe', 'batido', 'malteada'])) {
                $drinks[] = $product;
            } elseif ($this->matches($haystack, ['postre', 'dessert', 'torta', 'helado', 'dulce', 'flan', 'mousse', 'brownie'])) {
                $desserts[] = $product;
            } else {
                $mains[] = $product;
            }
        }

        return ['drinks' => $drinks, 'desserts' => $desserts, 'mains' => $mains];
    }

    /**
     * @param  array<int, Product>  $companions
     */
    private function pickCompanion(array $companions, Product $main, int $offset): ?Product
    {
        $count = count($companions);

        if ($count === 0) {
            return null;
        }

        for ($i = 0; $i < $count; $i++) {
            $candidate = $companions[($offset + $i) % $count];

            if ($candidate instanceof Product && (int) $candidate->id !== (int) $main->id) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $needles
     */
    private function matches(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function signature(array $ids): string
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return implode('-', $ids);
    }

    /**
     * @param  array<int, array<string, mixed>>  $primary
     * @param  array<int, array<string, mixed>>  $secondary
     * @return array<int, array<string, mixed>>
     */
    private function mergeUnique(array $primary, array $secondary): array
    {
        $merged = $primary;
        $seen = [];

        foreach ($primary as $proposal) {
            $seen[$this->signature(array_map(
                static fn (array $item): int => (int) $item['product_id'],
                $proposal['items'] ?? []
            ))] = true;
        }

        foreach ($secondary as $proposal) {
            $signature = $this->signature(array_map(
                static fn (array $item): int => (int) $item['product_id'],
                $proposal['items'] ?? []
            ));

            if (isset($seen[$signature])) {
                continue;
            }

            $seen[$signature] = true;
            $merged[] = $proposal;
        }

        return $merged;
    }

    private function extractText(mixed $content): ?string
    {
        if (is_string($content)) {
            $content = trim($content);

            return $content === '' ? null : $content;
        }

        if (is_array($content)) {
            $parts = [];

            foreach ($content as $part) {
                if (is_string($part) && trim($part) !== '') {
                    $parts[] = trim($part);
                } elseif (is_array($part) && is_string($part['text'] ?? null) && trim($part['text']) !== '') {
                    $parts[] = trim($part['text']);
                }
            }

            return $parts === [] ? null : implode("\n", $parts);
        }

        return null;
    }

    /**
     * @return array<int, mixed>
     */
    private function decodeJson(?string $text): array
    {
        if ($text === null) {
            return [];
        }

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
        if (isset($decoded['combos']) && is_array($decoded['combos'])) {
            return array_values($decoded['combos']);
        }

        return array_values($decoded);
    }

    /**
     * @param  array{provider: string, model: string, base_url: string, api_key: string, timeout: int, connect_timeout: int, max_output_tokens: int, reasoning_effort: string, max_attempts: int, retry_delay_ms: int}  $ai
     */
    private function requestTimeout(array $ai): int
    {
        return max(10, (int) $ai['timeout']);
    }

    /**
     * @param  array{provider: string, model: string, api_key: string}  $ai
     */
    private function logFailure(Restaurant $restaurant, array $ai, string $reason): void
    {
        Log::warning('ComboAiSuggestionService: fallo al consultar la IA, se usa respaldo determinista', [
            'restaurant_id' => $restaurant->getKey(),
            'provider' => $ai['provider'] ?? '',
            'model' => $ai['model'] ?? '',
            'used_ai' => false,
            'reason' => str_replace((string) ($ai['api_key'] ?? ''), '[redacted]', $reason),
        ]);
    }

    /**
     * @return array{provider: string, model: string, base_url: string, api_key: string, timeout: int, connect_timeout: int, max_output_tokens: int, reasoning_effort: string, max_attempts: int, retry_delay_ms: int}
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
            'timeout' => max(1, (int) ($config['timeout'] ?? $defaults['timeout'] ?? 15)),
            'connect_timeout' => max(1, (int) ($config['connect_timeout'] ?? $defaults['connect_timeout'] ?? 5)),
            'max_output_tokens' => max(64, (int) ($config['max_output_tokens'] ?? 500)),
            'reasoning_effort' => trim((string) ($config['reasoning_effort'] ?? '')),
            'max_attempts' => max(1, (int) ($config['max_attempts'] ?? 2)),
            'retry_delay_ms' => max(0, (int) ($config['retry_delay_ms'] ?? 250)),
        ];
    }
}
