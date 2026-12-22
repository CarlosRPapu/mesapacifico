<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Recordatorio pendiente para clientes que recibieron el resumen de su pedido
 * por WhatsApp pero todavía no respondieron *SÍ* para confirmarlo.
 */
class WhatsAppConfirmationReminder extends Model
{
    protected $table = 'whatsapp_confirmation_reminders';

    protected $fillable = [
        'restaurant_id',
        'recipient',
        'fingerprint',
        'remind_at',
        'status',
        'attempts',
        'sent_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'restaurant_id' => 'integer',
            'remind_at' => 'datetime',
            'attempts' => 'integer',
            'sent_at' => 'datetime',
        ];
    }
}
