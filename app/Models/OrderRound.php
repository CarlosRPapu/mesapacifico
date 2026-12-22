<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderRound extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PRINTED = 'printed';

    public const STATUS_PREPARING = 'preparing';

    public const STATUS_READY = 'ready';

    public const STATUS_SERVED = 'served';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PRINTED,
        self::STATUS_PREPARING,
        self::STATUS_READY,
        self::STATUS_SERVED,
        self::STATUS_CANCELLED,
    ];

    public const ACTIVE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PRINTED,
        self::STATUS_PREPARING,
        self::STATUS_READY,
    ];

    protected $fillable = [
        'restaurant_id',
        'restaurant_table_id',
        'table_session_id',
        'order_id',
        'round_number',
        'status',
        'origin',
        'diner_alias',
        'guest_token',
        'idempotency_key',
        'notes',
        'subtotal',
        'discount_total',
        'total',
        'requires_confirmation',
        'confirmed_at',
        'confirmed_by',
        'printed_at',
        'ready_at',
        'served_at',
        'cancelled_at',
        'print_count',
    ];

    protected function casts(): array
    {
        return [
            'round_number' => 'integer',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'total' => 'decimal:2',
            'requires_confirmation' => 'boolean',
            'confirmed_at' => 'datetime',
            'confirmed_by' => 'integer',
            'printed_at' => 'datetime',
            'ready_at' => 'datetime',
            'served_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'print_count' => 'integer',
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

    public function session()
    {
        return $this->belongsTo(TableSession::class, 'table_session_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function items()
    {
        return $this->hasMany(OrderRoundItem::class);
    }

    public function confirmer()
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function roundLabel(): string
    {
        return 'R'.max(1, (int) $this->round_number);
    }

    public function fullLabel(): string
    {
        return 'Ronda #'.max(1, (int) $this->round_number);
    }

    public function statusLabel(): string
    {
        return match ((string) $this->status) {
            self::STATUS_PENDING => $this->requires_confirmation && $this->confirmed_at === null
                ? 'Por confirmar'
                : 'Pendiente',
            self::STATUS_PRINTED => 'Impresa',
            self::STATUS_PREPARING => 'En preparación',
            self::STATUS_READY => 'Lista',
            self::STATUS_SERVED => 'Servida',
            self::STATUS_CANCELLED => 'Cancelada',
            default => ucfirst((string) $this->status),
        };
    }

    public function originLabel(): string
    {
        return match (strtolower((string) $this->origin)) {
            'qr' => 'QR',
            'nfc' => 'NFC',
            default => 'Directo',
        };
    }

    public function isActive(): bool
    {
        return in_array((string) $this->status, self::ACTIVE_STATUSES, true);
    }

    public function isAwaitingConfirmation(): bool
    {
        return (bool) $this->requires_confirmation && $this->confirmed_at === null;
    }
}
