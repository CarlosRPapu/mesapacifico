<?php

namespace App\Services;

use App\Models\Combo;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Zone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Caché de datos de la carta pública por restaurante.
 *
 * Solo guarda consultas base (sin promociones vigentes ni disponibilidad
 * calculada por request), de modo que la capa pública decora cada respuesta
 * con el contexto actual del restaurante.
 */
class PublicMenuCache
{
    public const TTL = 300;

    public const SECTIONS = ['categories', 'products', 'zones', 'combos'];

    public static function categories(Restaurant $restaurant): Collection
    {
        return self::remember($restaurant->id, 'categories', fn () => $restaurant->categories()
            ->where('active', true)
            ->with(['products' => fn ($query) => $query->orderable()->orderBy('sort_order')])
            ->get());
    }

    public static function products(Restaurant $restaurant): Collection
    {
        return self::remember($restaurant->id, 'products', fn () => Product::where('restaurant_id', $restaurant->id)
            ->with('category')
            ->orderable()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get());
    }

    public static function zones(Restaurant $restaurant): Collection
    {
        return self::remember($restaurant->id, 'zones', fn () => Zone::where('restaurant_id', $restaurant->id)
            ->where('active', true)
            ->orderBy('name')
            ->get());
    }

    public static function combos(Restaurant $restaurant): Collection
    {
        return self::remember($restaurant->id, 'combos', fn () => Combo::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('is_active', true)
            ->with(['items.product', 'restaurant'])
            ->orderBy('name')
            ->get()
            ->filter(fn (Combo $combo) => $combo->isOrderable())
            ->values());
    }

    public static function forget(int $restaurantId): void
    {
        foreach (self::SECTIONS as $section) {
            Cache::forget(self::key($restaurantId, $section));
        }
    }

    public static function key(int $restaurantId, string $section): string
    {
        return "public_menu:{$restaurantId}:{$section}";
    }

    private static function remember(int $restaurantId, string $section, \Closure $callback): Collection
    {
        return Cache::remember(self::key($restaurantId, $section), self::TTL, $callback);
    }
}
