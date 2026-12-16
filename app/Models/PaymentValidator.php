<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentValidator extends Model
{
    protected $fillable = ['restaurant_id', 'name', 'phone', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }
}
