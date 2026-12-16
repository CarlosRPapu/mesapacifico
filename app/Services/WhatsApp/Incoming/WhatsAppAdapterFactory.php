<?php

namespace App\Services\WhatsApp\Incoming;

class WhatsAppAdapterFactory
{
    public static function make(string $provider): IncomingMessageAdapter
    {
        $provider = strtolower(trim($provider));

        return match ($provider) {
            'evolution', 'evolution_api', 'evolution-api', 'evolutionapi', 'baileys' => new EvolutionApiAdapter(),
            default => new EvolutionApiAdapter(),
        };
    }
}
