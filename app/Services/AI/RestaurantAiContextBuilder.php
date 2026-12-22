<?php

namespace App\Services\AI;

use App\Models\Combo;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\Zone;
use App\Services\OrderPricingService;
use App\Services\PaymentMethodsService;

class RestaurantAiContextBuilder
{
    public function __construct(
        private PaymentMethodsService $payments,
        private OrderPricingService $pricing,
    ) {}

    public function build(Restaurant $restaurant): array
    {
        $restaurant->loadMissing('business');

        $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];
        $business = $restaurant->business;

        $products = Product::query()
            ->with('category:id,name')
            ->where('restaurant_id', $restaurant->id)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'category_id', 'name', 'description', 'price', 'prep_minutes', 'available', 'is_available', 'is_sold_out', 'stock'])
            ->map(fn (Product $product) => [
                'nombre' => $product->name,
                'descripcion' => trim((string) $product->description) ?: null,
                'categoria' => $product->category?->name,
                'precio' => (float) $product->price,
                'preparacion_min' => $product->prep_minutes !== null ? (int) $product->prep_minutes : null,
                'disponible' => $product->isOrderable(),
            ])
            ->values()
            ->all();

        $promotions = $this->pricing->activePromotions($restaurant)
            ->map(fn (Promotion $promotion) => [
                'id' => (int) $promotion->id,
                'etiqueta' => (string) $promotion->name,
                'tipo' => (string) $promotion->discount_type,
                'valor' => (float) $promotion->discount_value,
                'valor_texto' => $promotion->discountLabel(),
                'alcance' => (string) $promotion->scope,
                'aplica_a' => $promotion->scopeLabel(),
                'minimo' => max(1, (int) $promotion->min_quantity),
                'vigencia' => $promotion->scheduleLabel(),
            ])
            ->values()
            ->all();

        $combos = Combo::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('is_active', true)
            ->with(['items.product', 'restaurant'])
            ->orderBy('name')
            ->get()
            ->filter(fn (Combo $combo): bool => $combo->isOrderable())
            ->map(fn (Combo $combo) => [
                'id' => (int) $combo->id,
                'nombre' => (string) $combo->name,
                'descripcion' => trim((string) $combo->description) ?: null,
                'precio' => (float) $combo->price,
                'componentes' => collect($combo->componentSnapshot())
                    ->map(fn (array $component): string => $component['quantity'].'x '.$component['product_name'])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();

        $zones = Zone::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['name', 'delivery_fee', 'estimated_minutes'])
            ->map(fn (Zone $zone) => [
                'zona' => $zone->name,
                'costo' => (float) $zone->delivery_fee,
                'demora_min' => (int) $zone->estimated_minutes,
            ])
            ->values()
            ->all();

        $availability = $restaurant->ordersAvailability();
        $deliveryPaused = $restaurant->deliveryPausedNow();

        $contact = array_filter([
            'whatsapp' => trim((string) ($restaurant->whatsapp ?? '')),
            'telefono' => trim((string) ($restaurant->phone ?? '')),
            'encargado' => trim((string) ($config['manager_phone'] ?? '')),
        ], static fn (string $value): bool => $value !== '');

        return [
            'restaurante' => trim((string) ($business?->name ?? 'Restaurante')),
            'contacto' => $contact,
            'direccion' => $this->firstConfigString($config, ['address', 'direccion', 'restaurant_address']) ?: $restaurant->address,
            'estado' => (string) $restaurant->status,
            'horarios' => $this->hours($config),
            'horario_semanal' => $restaurant->openingHoursLabels(),
            'pedidos_estado' => $availability['state'],
            'pedidos_aceptados' => $availability['state'] === 'open',
            'mensaje_disponibilidad' => $availability['notice'] ?? $availability['message'],
            'proxima_apertura' => $availability['next_open'],
            'domicilio' => [
                'pausado' => $deliveryPaused,
                'disponible' => $restaurant->deliveryAvailableNow(),
                'zonas' => $deliveryPaused ? [] : $zones,
            ],
            'metodos_pago' => $this->paymentMethods($restaurant),
            'menu_digital' => $this->menuUrl($restaurant),
            'promociones' => $promotions,
            'combos' => $combos,
            'productos_disponibles' => $products,
        ];
    }

    private function hours(array $config): mixed
    {
        foreach (['horarios', 'horario', 'hours', 'schedule', 'opening_hours', 'business_hours'] as $key) {
            $value = $config[$key] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }

            if (is_array($value) && $value !== []) {
                return $value;
            }
        }

        return null;
    }

    private function paymentMethods(Restaurant $restaurant): array
    {
        $methods = [];

        foreach ($this->payments->enabled($restaurant) as $method) {
            $entry = [
                'metodo' => $method['key'],
                'nombre' => $method['label'],
            ];

            if ($method['digital']) {
                if ($method['titular'] !== '') {
                    $entry['titular'] = $method['titular'];
                }

                if ($method['entidad'] !== '') {
                    $entry['entidad'] = $method['entidad'];
                }

                if ($method['llave'] !== '') {
                    $entry['llave'] = $method['llave'];
                }

                if ($method['numero'] !== '') {
                    $entry['numero'] = $method['numero'];
                }

                if ($method['instruccion'] !== '') {
                    $entry['instruccion'] = $method['instruccion'];
                }
            }

            $methods[] = $entry;
        }

        return $methods;
    }

    private function firstConfigString(array $config, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $config[$key] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }

    private function menuUrl(Restaurant $restaurant): ?string
    {
        $slug = trim((string) ($restaurant->business?->slug ?? ''));

        if ($slug === '') {
            return null;
        }

        try {
            $path = route('order.flow.delivery.show', ['restaurant' => $restaurant->id], false);
            $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];
            $base = $this->firstConfigString($config, ['menu_url', 'public_url', 'app_url', 'menu_base_url']);

            if ($base === null) {
                $base = trim((string) config('app.url'));
            }

            if ($base === '') {
                return route('public.menu', ['slug' => $slug]);
            }

            return rtrim($base, '/').$path;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
