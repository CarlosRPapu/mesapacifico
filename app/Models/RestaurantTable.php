<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RestaurantTable extends Model
{
    protected $fillable = [
        'restaurant_id',
        'name',
        'code',
        'token',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function tableSessions()
    {
        return $this->hasMany(TableSession::class)->latest('id');
    }

    public function activeSession()
    {
        return $this->hasOne(TableSession::class)->where('status', TableSession::STATUS_OPEN)->latestOfMany();
    }

    public function orderRounds()
    {
        return $this->hasMany(OrderRound::class);
    }

    public function smartLink()
    {
        return $this->hasOne(SmartLink::class, 'restaurant_table_id');
    }
}
