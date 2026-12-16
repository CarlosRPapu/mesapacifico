<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id',
        'product_id',
        'combo_id',
        'item_type',
        'product_name',
        'quantity',
        'unit_price',
        'subtotal',
        'discount_total',
        'notes',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'quantity' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function combo()
    {
        return $this->belongsTo(Combo::class);
    }

    public function isCombo(): bool
    {
        return (string) $this->item_type === 'combo' || $this->combo_id !== null;
    }

    /**
     * Componentes del combo congelados al crear el pedido. Permite reponer el
     * stock exacto aunque el combo se edite o se elimine después.
     *
     * @return array<int, array{product_id: int, product_name: string, quantity: int}>
     */
    public function comboComponents(): array
    {
        $metadata = $this->metadata;

        if (! is_array($metadata)) {
            return [];
        }

        $components = $metadata['components'] ?? [];

        return is_array($components) ? $components : [];
    }
}
