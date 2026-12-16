<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Relaciona un identificador de WhatsApp (teléfono o JID interno @lid) con el
 * teléfono real y el nombre del cliente, para no volver a pedir datos que ya
 * fueron capturados en conversaciones anteriores.
 */
class WhatsAppIdentity extends Model
{
    protected $table = 'whatsapp_identities';

    protected $fillable = [
        'restaurant_id',
        'jid',
        'phone',
        'push_name',
        'customer_name',
    ];

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }
}
