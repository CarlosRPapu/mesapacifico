<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Order extends Model
{
    protected $fillable = [
        'restaurant_id',
        'restaurant_table_id',
        'zone_id',
        'order_number',
        'tracking_token',
        'order_type',
        'source',
        'status',
        'payment_status',
        'promotion_id',
        'promotion_label',
        'payment_method',
        'cash_amount',
        'payment_proof_path',
        'payment_proof_name',
        'idempotency_key',
        'customer_name',
        'customer_phone',
        'customer_address',
        'delivery_latitude',
        'delivery_longitude',
        'delivery_reference',
        'notes',
        'subtotal',
        'discount_total',
        'delivery_fee',
        'total',
        'estimated_minutes',
        'estimated_at',
        'accepted_at',
        'preparing_at',
        'ready_at',
        'delivered_at',
        'paid_at',
        'cancelled_at',
        'cancellation_reason',
        'cancelled_by',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'total' => 'decimal:2',
            'cash_amount' => 'decimal:2',
            'delivery_latitude' => 'float',
            'delivery_longitude' => 'float',
            'estimated_minutes' => 'integer',
            'estimated_at' => 'datetime',
            'accepted_at' => 'datetime',
            'preparing_at' => 'datetime',
            'ready_at' => 'datetime',
            'delivered_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancelled_by' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $order) {
            $order->tracking_token ??= (string) Str::uuid();
            $order->order_number ??= 'P' . now()->format('ymd') . '-' . strtoupper(Str::random(5));
        });
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function table()
    {
        return $this->belongsTo(RestaurantTable::class, 'restaurant_table_id');
    }

    public function zone()
    {
        return $this->belongsTo(Zone::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function histories()
    {
        return $this->hasMany(OrderStatusHistory::class)->latest();
    }

    public function cancelledBy()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Indica si el pedido tiene un comprobante esperando validación. Es el
     * mismo estado para pedidos creados por la web o por WhatsApp.
     */
    public function hasPendingPaymentProof(): bool
    {
        return trim((string) $this->payment_proof_path) !== ''
            && (string) $this->payment_status === 'pending';
    }
}
