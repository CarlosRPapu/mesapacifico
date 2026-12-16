<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TenantEvent extends Model
{
    protected $fillable = [
        'business_id',
        'restaurant_id',
        'user_id',
        'type',
        'description',
        'meta',
    ];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function record(
        Business $business,
        string $type,
        string $description,
        array $meta = [],
        ?User $actor = null,
    ): self {
        return static::query()->create([
            'business_id' => $business->getKey(),
            'restaurant_id' => $business->restaurant?->getKey(),
            'user_id' => $actor?->getKey() ?? auth()->id(),
            'type' => $type,
            'description' => $description,
            'meta' => $meta === [] ? null : $meta,
        ]);
    }
}
