<?php

namespace App\Models;

use App\Services\PublicMenuCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $fillable = [
        'restaurant_id',
        'category_id',
        'name',
        'description',
        'price',
        'image_path',
        'prep_minutes',
        'available',
        'is_available',
        'is_sold_out',
        'stock',
        'featured',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'available' => 'boolean',
            'is_available' => 'boolean',
            'is_sold_out' => 'boolean',
            'stock' => 'integer',
            'featured' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Product $product) {
            // `available` y `is_available` deben moverse siempre juntos. Si una
            // escritura trae ambos con valores opuestos, gana "no disponible"
            // para que el plato nunca quede visible/ordenable por descuido.
            $availabilityDirty = $product->isDirty('is_available') || $product->isDirty('available');

            if ($availabilityDirty) {
                $available = true;

                if ($product->isDirty('is_available') && ! (bool) $product->is_available) {
                    $available = false;
                }

                if ($product->isDirty('available') && ! (bool) $product->available) {
                    $available = false;
                }

                $product->is_available = $available;
                $product->available = $available;
            }

            if ($product->stock !== null && (int) $product->stock <= 0) {
                $product->is_sold_out = true;
                $product->is_available = false;
                $product->available = false;
            }

            if ($product->is_sold_out) {
                $product->is_available = false;
                $product->available = false;
            }
        });

        static::saved(fn (Product $product) => PublicMenuCache::forget((int) $product->restaurant_id));
        static::deleted(fn (Product $product) => PublicMenuCache::forget((int) $product->restaurant_id));
    }

    /**
     * Canonical "can be ordered" filter shared by the public menu, the public
     * order flow and the WhatsApp assistant. Reading every availability field
     * avoids discrepancies when a write bypasses the model events.
     */
    public function scopeOrderable(Builder $query): Builder
    {
        return $query
            ->where('is_available', true)
            ->where('is_sold_out', false)
            ->where(function (Builder $nested) {
                $nested->whereNull('stock')->orWhere('stock', '>', 0);
            });
    }

    public function isOrderable(): bool
    {
        return (bool) $this->is_available
            && ! (bool) $this->is_sold_out
            && ($this->stock === null || (int) $this->stock > 0);
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }
}
