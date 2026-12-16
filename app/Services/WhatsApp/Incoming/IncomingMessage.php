<?php

namespace App\Services\WhatsApp\Incoming;

final class IncomingMessage
{
    public function __construct(
        public readonly string $provider,
        public readonly ?string $event,
        public readonly ?string $messageId,
        public readonly bool $fromMe,
        public readonly string $phone,
        public readonly ?string $remoteJid,
        public readonly ?string $instance,
        public readonly ?string $messageType,
        public readonly string $text,
        public readonly ?string $pushName,
        public readonly array $raw,
        public readonly ?string $destinationJid = null,
        public readonly array $media = [],
        public readonly array $location = [],
    ) {
    }
}
