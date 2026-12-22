<?php

namespace App\Models;

use App\Services\PublicMenuCache;
use Illuminate\Database\Eloquent\Model;

class ComboItem extends Model
{
    protected $fillable = [
        'combo_id',
        'product_id',
        'quantity',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        $forget = function (ComboItem $item): void {
            $restaurantId = $item->combo?->restaurant_id;

            if ($restaurantId) {
                PublicMenuCache::forget((int) $restaurantId);
            }
        };

        static::saved($forget);
        static::deleted($forget);
    }

    public function combo()
    {
        return $this->belongsTo(Combo::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
