<?php

namespace App\Services\AI;

final class WhatsAppAiDisclosure
{
    public const MARKER = 'inteligencia artificial';

    public static function line(): string
    {
        return '🤖 Soy un asistente virtual con inteligencia artificial (IA). Mis respuestas son automáticas.';
    }

    public static function contains(string $text): bool
    {
        return stripos($text, self::MARKER) !== false;
    }

    public static function ensure(string $text): string
    {
        if (trim($text) === '' || self::contains($text)) {
            return $text;
        }

        return self::line()."\n\n".$text;
    }
}
