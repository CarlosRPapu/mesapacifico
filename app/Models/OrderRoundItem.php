<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderRoundItem extends Model
{
    protected $fillable = [
        'order_round_id',
        'order_item_id',
        'product_id',
        'combo_id',
        'item_type',
        'product_name',
        'quantity',
        'unit_price',
        'subtotal',
        'discount_total',
        'notes',
        'modifiers',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'modifiers' => 'array',
            'metadata' => 'array',
        ];
    }

    public function round()
    {
        return $this->belongsTo(OrderRound::class, 'order_round_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function combo()
    {
        return $this->belongsTo(Combo::class);
    }

    public function modifierText(): string
    {
        $modifiers = $this->modifiers;

        if (! is_array($modifiers) || $modifiers === []) {
            return '';
        }

        return implode(', ', array_map(static function ($modifier): string {
            return is_scalar($modifier) ? (string) $modifier : json_encode($modifier);
        }, $modifiers));
    }
}
