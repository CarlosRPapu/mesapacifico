<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TableSession extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'restaurant_id',
        'restaurant_table_id',
        'token',
        'status',
        'origin',
        'opened_at',
        'closed_at',
        'last_activity_at',
    ];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function table()
    {
        return $this->belongsTo(RestaurantTable::class, 'restaurant_table_id');
    }

    public function rounds()
    {
        return $this->hasMany(OrderRound::class)->orderBy('round_number');
    }

    public function isOpen(): bool
    {
        return (string) $this->status === self::STATUS_OPEN;
    }
}
