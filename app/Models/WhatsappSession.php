<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappSession extends Model
{
    protected $fillable = [
        'restaurant_id',
        'phone',
        'state',
        'cart_data',
        'last_message_id',
        'last_interaction_at',
    ];

    protected function casts(): array
    {
        return [
            'cart_data' => 'array',
            'last_interaction_at' => 'datetime',
        ];
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }
}
