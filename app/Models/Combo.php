<?php

namespace App\Models;

use App\Services\PublicMenuCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un combo es un paquete de productos a precio fijo.
 *
 * El precio se cobra a nivel de combo (no se recalcula desde los componentes),
 * pero la disponibilidad sí depende de cada componente: si un producto se
 * agota o no alcanza el stock requerido, el combo deja de ser pedible.
 */
class Combo extends Model
{
    protected $fillable = [
        'restaurant_id',
        'name',
        'description',
        'price',
        'image_path',
        'is_active',
        'starts_on',
        'ends_on',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_active' => 'boolean',
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn (Combo $combo) => PublicMenuCache::forget((int) $combo->restaurant_id));
        static::deleted(fn (Combo $combo) => PublicMenuCache::forget((int) $combo->restaurant_id));
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function items()
    {
        return $this->hasMany(ComboItem::class);
    }

    public function products()
    {
        return $this->belongsToMany(Product::class, 'combo_items')
            ->withPivot('quantity')
            ->withTimestamps();
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Indica si el combo está vigente (activo y dentro de su ventana de fechas
     * opcional). No comprueba stock de componentes; para eso está isOrderable().
     */
    public function isWithinValidity(?\DateTimeInterface $at = null): bool
    {
        if (! (bool) $this->is_active) {
            return false;
        }

        $restaurant = $this->relationLoaded('restaurant') ? $this->restaurant : null;
        $timezone = $restaurant instanceof Restaurant
            ? $restaurant->timezoneName()
            : (string) config('app.timezone', 'UTC');
        $now = $at === null
            ? Carbon::now($timezone)
            : Carbon::instance($at)->setTimezone($timezone);
        $today = $now->toDateString();

        if ($this->starts_on !== null && $today < $this->starts_on->toDateString()) {
            return false;
        }

        if ($this->ends_on !== null && $today > $this->ends_on->toDateString()) {
            return false;
        }

        return true;
    }

    /**
     * Un combo solo es pedible cuando está vigente, tiene componentes y todos
     * sus productos existen, pertenecen al mismo restaurante, están disponibles
     * y tienen stock suficiente para la cantidad requerida por una unidad.
     */
    public function isOrderable(): bool
    {
        if (! $this->isWithinValidity()) {
            return false;
        }

        $items = $this->relationLoaded('items')
            ? $this->items
            : $this->items()->with('product')->get();

        if ($items->isEmpty()) {
            return false;
        }

        foreach ($items as $item) {
            $product = $item->product;

            if (! $product instanceof Product) {
                return false;
            }

            if ((int) $product->restaurant_id !== (int) $this->restaurant_id) {
                return false;
            }

            if (! $product->isOrderable()) {
                return false;
            }

            $required = max(1, (int) $item->quantity);

            if ($product->stock !== null && (int) $product->stock < $required) {
                return false;
            }
        }

        return true;
    }

    /**
     * Snapshot determinista de los componentes, usado para preservar el
     * inventario y el historial aunque el dueño edite o desactive el combo.
     *
     * @return array<int, array{product_id: int, product_name: string, quantity: int}>
     */
    public function componentSnapshot(): array
    {
        $items = $this->relationLoaded('items')
            ? $this->items
            : $this->items()->with('product')->get();

        return $items
            ->filter(fn (ComboItem $item): bool => $item->product instanceof Product)
            ->map(fn (ComboItem $item): array => [
                'product_id' => (int) $item->product_id,
                'product_name' => (string) $item->product->name,
                'quantity' => max(1, (int) $item->quantity),
            ])
            ->values()
            ->all();
    }

    /**
     * Cantidad total de cada producto necesaria para una unidad de combo.
     *
     * @return array<int, int>
     */
    public function componentQuantities(): array
    {
        $quantities = [];

        foreach ($this->componentSnapshot() as $component) {
            $productId = (int) $component['product_id'];
            $quantities[$productId] = ($quantities[$productId] ?? 0) + (int) $component['quantity'];
        }

        return $quantities;
    }
}
