<?php

namespace App\Services\WhatsApp\Contracts;

use App\Models\Restaurant;

interface WhatsAppDriver
{
    public function name(): string;

    public function send(string $to, string $message, Restaurant $restaurant, array $config): array;
}
