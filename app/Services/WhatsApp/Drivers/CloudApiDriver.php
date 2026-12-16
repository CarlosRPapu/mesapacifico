<?php

namespace App\Services\WhatsApp\Drivers;

use App\Models\Restaurant;
use App\Services\WhatsApp\Contracts\WhatsAppDriver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CloudApiDriver implements WhatsAppDriver
{
    public function name(): string
    {
        return 'cloud_api';
    }

    public function send(string $to, string $message, Restaurant $restaurant, array $config): array
    {
        $to = trim($to);

        if ($to === '') {
            return $this->failure('missing_recipient', 'No se encontró número de destino.');
        }

        $apiBaseUrl = rtrim($this->stringValue($config, ['api_base_url', 'graph_url'], 'https://graph.facebook.com'), '/');
        $version = trim($this->stringValue($config, ['api_version', 'version', 'graph_version'], $this->env('WHATSAPP_CLOUD_API_VERSION', 'v21.0')), '/');
        $phoneNumberId = $this->stringValue($config, ['phone_number_id', 'phoneNumberId', 'phone_id', 'sender_id', 'from'], $this->env('WHATSAPP_CLOUD_PHONE_NUMBER_ID', $this->env('WHATSAPP_PHONE_NUMBER_ID', '')));
        $accessToken = $this->stringValue($config, ['access_token', 'cloud_access_token', 'wa_access_token', 'meta_access_token', 'app_access_token', 'bearer_token', 'auth_token', 'token'], $this->env('WHATSAPP_CLOUD_ACCESS_TOKEN', $this->env('WHATSAPP_ACCESS_TOKEN', $this->env('WHATSAPP_CLOUD_TOKEN', ''))));
        $timeout = $this->intValue($config, ['timeout', 'timeout_seconds'], 10);
        $previewUrl = (bool) ($config['preview_url'] ?? false);

        if ($phoneNumberId === '') {
            return $this->failure('missing_phone_number_id', 'Falta phone_number_id de WhatsApp Cloud API.');
        }

        if ($accessToken === '') {
            return $this->failure('missing_access_token', 'Falta access_token de WhatsApp Cloud API.');
        }

        $url = $apiBaseUrl.'/'.$version.'/'.rawurlencode($phoneNumberId).'/messages';

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => [
                'preview_url' => $previewUrl,
                'body' => $message,
            ],
        ];

        try {
            $response = Http::withToken($accessToken)
                ->withHeaders(['Content-Type' => 'application/json', 'Accept' => 'application/json'])
                ->timeout($timeout)
                ->acceptJson()
                ->post($url, $payload);

            $json = $response->json();
            $json = is_array($json) ? $json : [];

            if (! $response->successful() || isset($json['error'])) {
                return $this->failure('provider_error', $this->errorMessage($json, 'WhatsApp Cloud API respondió con error.', $response->status()), $json);
            }

            return [
                'driver' => $this->name(),
                'success' => true,
                'delivered' => true,
                'status' => 'sent',
                'message_id' => $this->extractMessageId($json),
                'wa_me_link' => null,
                'raw' => $json,
            ];
        } catch (\Throwable $e) {
            Log::warning('CloudApiDriver: fallo al enviar mensaje', [
                'restaurant_id' => $restaurant->getKey(),
                'phone_number_id' => $phoneNumberId,
                'error' => $e->getMessage(),
            ]);

            return $this->failure('provider_exception', $e->getMessage());
        }
    }

    private function extractMessageId(array $json): ?string
    {
        $candidates = [
            $json['messages'][0]['id'] ?? null,
            $json['id'] ?? null,
            $json['message_id'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }

            if (is_numeric($candidate)) {
                return (string) $candidate;
            }
        }

        return null;
    }

    private function errorMessage(array $json, string $fallback, ?int $httpStatus = null): string
    {
        $message = $json['error']['message'] ?? $json['message'] ?? null;

        if (is_array($message)) {
            $message = implode('; ', array_map('strval', $message));
        }

        $message = is_string($message) && $message !== '' ? $message : $fallback;

        return $httpStatus !== null ? $message.' (HTTP '.$httpStatus.')' : $message;
    }

    private function failure(string $code, string $message, ?array $raw = null): array
    {
        return [
            'driver' => $this->name(),
            'success' => false,
            'delivered' => false,
            'status' => 'failed',
            'error_code' => $code,
            'error' => $message,
            'message_id' => null,
            'wa_me_link' => null,
            'raw' => $raw,
        ];
    }

    private function stringValue(array $config, array $keys, string $default = ''): string
    {
        foreach ($keys as $key) {
            if (isset($config[$key]) && is_scalar($config[$key]) && trim((string) $config[$key]) !== '') {
                return trim((string) $config[$key]);
            }

            foreach (['cloud_api', 'cloud', 'meta', 'whatsapp', 'provider', 'default'] as $nested) {
                if (isset($config[$nested][$key]) && is_scalar($config[$nested][$key]) && trim((string) $config[$nested][$key]) !== '') {
                    return trim((string) $config[$nested][$key]);
                }
            }
        }

        return $default;
    }

    private function intValue(array $config, array $keys, int $default): int
    {
        foreach ($keys as $key) {
            if (isset($config[$key]) && is_numeric($config[$key])) {
                return (int) $config[$key];
            }
        }

        return $default;
    }

    private function env(string $key, string $default = ''): string
    {
        $value = getenv($key);

        if ($value === false || $value === null || $value === '') {
            $value = function_exists('env') ? env($key, $default) : $default;
        }

        return is_scalar($value) && (string) $value !== '' ? (string) $value : $default;
    }
}
