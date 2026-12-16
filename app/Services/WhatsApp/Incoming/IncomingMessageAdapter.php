<?php

namespace App\Services\WhatsApp\Incoming;

interface IncomingMessageAdapter
{
    public function provider(): string;

    public function supports(array $payload): bool;

    public function normalize(array $payload): ?IncomingMessage;
}
