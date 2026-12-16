<?php

namespace App\Services\WhatsApp\Drivers;

use App\Models\Restaurant;
use App\Services\WhatsApp\Contracts\WhatsAppDriver;

class WaMeLinkDriver implements WhatsAppDriver
{
    public function name(): string
    {
        return 'wa_me';
    }

    public function send(string $to, string $message, Restaurant $restaurant, array $config): array
    {
        $digits = $this->normalizePhone($to);
        $query = http_build_query(['text' => $message]);
        $base = rtrim($this->stringValue($config, ['wa_me_base_url', 'wa_me_url', 'link_base_url'], 'https://wa.me'), '/');
        $link = $digits !== null
            ? $base.'/'.$digits.'?'.$query
            : $base.'/?'.$query;

        return [
            'driver' => $this->name(),
            'success' => true,
            'delivered' => false,
            'status' => 'link_generated',
            'message_id' => null,
            'wa_me_link' => $link,
            'requires_manual_action' => true,
            'raw' => null,
        ];
    }

    public function link(string $to, string $message): string
    {
        $digits = $this->normalizePhone($to);
        $query = http_build_query(['text' => $message]);

        return $digits !== null
            ? 'https://wa.me/'.$digits.'?'.$query
            : 'https://wa.me/?'.$query;
    }

    private function normalizePhone(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone);

        if ($digits === null || $digits === '') {
            return null;
        }

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return $digits === '' ? null : $digits;
    }

    private function stringValue(array $config, array $keys, string $default = ''): string
    {
        foreach ($keys as $key) {
            if (isset($config[$key]) && is_scalar($config[$key]) && trim((string) $config[$key]) !== '') {
                return trim((string) $config[$key]);
            }
        }

        return $default;
    }
}
