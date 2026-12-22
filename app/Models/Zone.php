<?php

namespace App\Models;

use App\Services\PublicMenuCache;
use Illuminate\Database\Eloquent\Model;

class Zone extends Model
{
    protected $fillable = [
        'restaurant_id',
        'name',
        'delivery_fee',
        'estimated_minutes',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'delivery_fee' => 'decimal:2',
            'estimated_minutes' => 'integer',
            'active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn (Zone $zone) => PublicMenuCache::forget((int) $zone->restaurant_id));
        static::deleted(fn (Zone $zone) => PublicMenuCache::forget((int) $zone->restaurant_id));
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }
}
