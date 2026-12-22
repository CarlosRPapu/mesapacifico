<?php

namespace App\Services\WhatsApp\Drivers;

use App\Models\Restaurant;
use App\Services\WhatsApp\Contracts\WhatsAppDriver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class EvolutionDriver implements WhatsAppDriver
{
    public function name(): string
    {
        return 'evolution';
    }

    public function send(string $to, string $message, Restaurant $restaurant, array $config): array
    {
        $candidates = $this->resolveInstanceCandidates($restaurant, $config);
        $result = null;

        foreach ($candidates as $index => $candidate) {
            $result = $this->sendTo($to, $message, $restaurant, $config, true, $candidate);

            if ((bool) ($result['success'] ?? false)) {
                return $result;
            }

            if (! $this->isUnknownInstanceFailure($result)) {
                return $result;
            }

            $next = $candidates[$index + 1] ?? null;

            if ($next !== null) {
                Log::warning('EvolutionDriver: la instancia no existe, se probará una alternativa', [
                    'restaurant_id' => $restaurant->getKey(),
                    'failed_instance' => $candidate,
                    'next_instance' => $next,
                ]);
            }
        }

        return $result ?? $this->failure('missing_instance', 'Falta la instancia de Evolution API.');
    }

    public function sendTyping(string $to, Restaurant $restaurant, array $config): array
    {
        $candidates = $this->resolveInstanceCandidates($restaurant, $config);
        $result = null;

        foreach ($candidates as $index => $candidate) {
            $result = $this->sendTypingTo($to, $restaurant, $config, $candidate);

            if ((bool) ($result['success'] ?? false)) {
                return $result;
            }

            if (! $this->isUnknownInstanceFailure($result)) {
                return $result;
            }

            $next = $candidates[$index + 1] ?? null;

            if ($next !== null) {
                Log::warning('EvolutionDriver: la instancia no existe al mostrar escritura, se probará una alternativa', [
                    'restaurant_id' => $restaurant->getKey(),
                    'failed_instance' => $candidate,
                    'next_instance' => $next,
                ]);
            }
        }

        return $result ?? $this->failure('missing_instance', 'Falta la instancia de Evolution API.');
    }

    private function sendTypingTo(string $to, Restaurant $restaurant, array $config, ?string $forcedInstance = null): array
    {
        $to = trim($to);

        if ($to === '') {
            return $this->failure('missing_recipient', 'No se encontró número de destino.');
        }

        $baseUrl = rtrim($this->stringValue($config, ['base_url', 'api_url', 'url', 'evolution_url', 'host'], $this->env('EVOLUTION_API_URL', $this->env('EVOLUTION_BASE_URL', 'http://localhost:8080'))), '/');
        $instance = $forcedInstance ?? $this->resolveInstance($restaurant, $config);
        $apiKey = $this->stringValue($config, ['api_key', 'apikey', 'apiKey', 'key', 'token', 'auth_token', 'instance_token'], $this->env('EVOLUTION_API_KEY', $this->env('EVOLUTION_APIKEY', '')));
        $timeout = min(max(1, $this->intValue($config, ['timeout', 'timeout_seconds'], 10)), 3);
        $delayMs = max(0, $this->intValue($config, ['typing_delay_ms', 'presence_delay_ms'], 2000));

        if ($baseUrl === '') {
            return $this->failure('missing_base_url', 'Falta la URL base de Evolution API.');
        }

        if ($instance === '') {
            return $this->failure('missing_instance', 'Falta la instancia de Evolution API.');
        }

        $url = $baseUrl.'/chat/sendPresence/'.rawurlencode($instance);
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        if ($apiKey !== '') {
            $headers['apikey'] = $apiKey;
            $headers['Authorization'] = 'Bearer '.$apiKey;
        }

        $payload = [
            'number' => $to,
            'presence' => 'composing',
            'delay' => $delayMs,
        ];

        try {
            $response = Http::withHeaders($headers)
                ->timeout($timeout)
                ->acceptJson()
                ->post($url, $payload);

            $json = $response->json();
            $json = is_array($json) ? $json : [];

            if (! $response->successful() || (isset($json['error']) && $json['error'])) {
                Log::warning('EvolutionDriver: Evolution API respondió con error al mostrar escritura', [
                    'restaurant_id' => $restaurant->getKey(),
                    'instance' => $instance,
                    'status' => $response->status(),
                    'to' => $to,
                    'body' => substr((string) $response->body(), 0, 2000),
                ]);

                return $this->failure('provider_error', $this->errorMessage($json, 'Evolution API respondió con error.', $response->status()), $json, $response->status());
            }

            return [
                'driver' => $this->name(),
                'success' => true,
                'delivered' => false,
                'status' => 'composing',
                'message_id' => null,
                'wa_me_link' => null,
                'raw' => $json,
            ];
        } catch (\Throwable $e) {
            Log::warning('EvolutionDriver: fallo al mostrar escritura', [
                'restaurant_id' => $restaurant->getKey(),
                'instance' => $instance,
                'to' => $to,
                'error' => $e->getMessage(),
            ]);

            return $this->failure('provider_exception', $e->getMessage());
        }
    }

    private function sendTo(string $to, string $message, Restaurant $restaurant, array $config, bool $allowLidResolution, ?string $forcedInstance = null): array
    {
        $to = trim($to);

        if ($to === '') {
            return $this->failure('missing_recipient', 'No se encontró número de destino.');
        }

        $baseUrl = rtrim($this->stringValue($config, ['base_url', 'api_url', 'url', 'evolution_url', 'host'], $this->env('EVOLUTION_API_URL', $this->env('EVOLUTION_BASE_URL', 'http://localhost:8080'))), '/');
        $instance = $forcedInstance ?? $this->resolveInstance($restaurant, $config);
        $apiKey = $this->stringValue($config, ['api_key', 'apikey', 'apiKey', 'key', 'token', 'auth_token', 'instance_token'], $this->env('EVOLUTION_API_KEY', $this->env('EVOLUTION_APIKEY', '')));
        $timeout = $this->intValue($config, ['timeout', 'timeout_seconds'], 10);
        $delayMs = $this->intValue($config, ['delay_ms', 'delay'], 0);

        if ($baseUrl === '') {
            return $this->failure('missing_base_url', 'Falta la URL base de Evolution API.');
        }

        if ($instance === '') {
            return $this->failure('missing_instance', 'Falta la instancia de Evolution API.');
        }

        $url = $baseUrl.'/message/sendText/'.rawurlencode($instance);
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        if ($apiKey !== '') {
            $headers['apikey'] = $apiKey;
            $headers['Authorization'] = 'Bearer '.$apiKey;
        }

        $payload = [
            'number' => $to,
            'text' => $message,
            'delay' => $delayMs,
            'linkPreview' => false,
            'previewUrl' => false,
        ];

        Log::info('EvolutionDriver: enviando mensaje', [
            'restaurant_id' => $restaurant->getKey(),
            'instance' => $instance,
            'base_url' => $baseUrl,
            'to' => $to,
            'recipient_type' => $this->recipientType($to),
            'has_api_key' => $apiKey !== '',
        ]);

        try {
            $response = Http::withHeaders($headers)
                ->timeout($timeout)
                ->acceptJson()
                ->post($url, $payload);

            $json = $response->json();
            $json = is_array($json) ? $json : [];

            if (! $response->successful()) {
                Log::warning('EvolutionDriver: respuesta de error de Evolution API', [
                    'restaurant_id' => $restaurant->getKey(),
                    'instance' => $instance,
                    'status' => $response->status(),
                    'to' => $to,
                    'body' => substr((string) $response->body(), 0, 2000),
                ]);

                $failure = $this->failure('provider_error', $this->errorMessage($json, 'Evolution API respondió con error.', $response->status()), $json, $response->status());

                if ($this->isUnknownInstanceFailure($failure)) {
                    return $failure;
                }

                $resolved = $allowLidResolution
                    ? $this->resolveLidRecipient($baseUrl, $instance, $to, $headers, $timeout, $restaurant)
                    : null;

                if ($resolved !== null) {
                    return $this->sendTo($resolved, $message, $restaurant, $config, false, $instance);
                }

                return $failure;
            }

            if (isset($json['error']) && $json['error']) {
                Log::warning('EvolutionDriver: Evolution API devolvió un error en el cuerpo', [
                    'restaurant_id' => $restaurant->getKey(),
                    'instance' => $instance,
                    'status' => $response->status(),
                    'to' => $to,
                    'body' => substr((string) $response->body(), 0, 2000),
                ]);

                $failure = $this->failure('provider_error', $this->errorMessage($json, 'Evolution API devolvió error.'), $json, $response->status());

                if ($this->isUnknownInstanceFailure($failure)) {
                    return $failure;
                }

                $resolved = $allowLidResolution
                    ? $this->resolveLidRecipient($baseUrl, $instance, $to, $headers, $timeout, $restaurant)
                    : null;

                if ($resolved !== null) {
                    return $this->sendTo($resolved, $message, $restaurant, $config, false, $instance);
                }

                return $failure;
            }

            $messageId = $this->extractMessageId($json);

            Log::info('EvolutionDriver: mensaje enviado', [
                'restaurant_id' => $restaurant->getKey(),
                'instance' => $instance,
                'status' => $response->status(),
                'to' => $to,
                'recipient_type' => $this->recipientType($to),
                'message_id' => $messageId,
            ]);

            return [
                'driver' => $this->name(),
                'success' => true,
                'delivered' => true,
                'status' => 'sent',
                'message_id' => $messageId,
                'wa_me_link' => null,
                'raw' => $json,
            ];
        } catch (\Throwable $e) {
            Log::error('EvolutionDriver: fallo al enviar mensaje', [
                'restaurant_id' => $restaurant->getKey(),
                'instance' => $instance,
                'to' => $to,
                'error' => $e->getMessage(),
            ]);

            return $this->failure('provider_exception', $e->getMessage());
        }
    }

    private function resolveLidRecipient(string $baseUrl, string $instance, string $to, array $headers, int $timeout, Restaurant $restaurant): ?string
    {
        if (! $this->isLidRecipient($to)) {
            return null;
        }

        $url = $baseUrl.'/chat/findContacts/'.rawurlencode($instance);

        Log::info('EvolutionDriver: intentando resolver @lid a través de contactos de Evolution', [
            'restaurant_id' => $restaurant->getKey(),
            'instance' => $instance,
            'lid' => $to,
        ]);

        try {
            $response = Http::withHeaders($headers)
                ->timeout(min(max(1, $timeout), 5))
                ->acceptJson()
                ->post($url, ['where' => ['remoteJid' => $to]]);

            if (! $response->successful()) {
                Log::info('EvolutionDriver: Evolution no devolvió contactos para resolver el @lid', [
                    'restaurant_id' => $restaurant->getKey(),
                    'instance' => $instance,
                    'lid' => $to,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $json = $response->json();
            $json = is_array($json) ? $json : [];
            $contacts = $json['contacts'] ?? $json['data'] ?? $json['records'] ?? $json;

            if (! is_array($contacts)) {
                return null;
            }

            if (isset($contacts['remoteJid']) || isset($contacts['jid'])) {
                $contacts = [$contacts];
            }

            foreach ($contacts as $contact) {
                if (! is_array($contact)) {
                    continue;
                }

                foreach (['remoteJidAlt', 'remoteJid', 'jid', 'phoneNumber', 'number'] as $key) {
                    $candidate = $contact[$key] ?? null;

                    if (! is_string($candidate)) {
                        continue;
                    }

                    $recipient = $this->normalizeAlternateRecipient($candidate);

                    if ($recipient !== null) {
                        Log::info('EvolutionDriver: @lid resuelto a destinatario alternativo', [
                            'restaurant_id' => $restaurant->getKey(),
                            'instance' => $instance,
                            'lid' => $to,
                            'resolved_to' => $recipient,
                        ]);

                        return $recipient;
                    }
                }
            }

            Log::warning('EvolutionDriver: no se encontró un número alternativo para el @lid', [
                'restaurant_id' => $restaurant->getKey(),
                'instance' => $instance,
                'lid' => $to,
            ]);

            return null;
        } catch (\Throwable $e) {
            Log::warning('EvolutionDriver: fallo al resolver @lid en Evolution', [
                'restaurant_id' => $restaurant->getKey(),
                'instance' => $instance,
                'lid' => $to,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function normalizeAlternateRecipient(string $candidate): ?string
    {
        $candidate = strtolower(trim($candidate));

        if ($candidate === '' || $this->isLidRecipient($candidate)) {
            return null;
        }

        $jid = preg_replace('/:\d+@/', '@', $candidate) ?? $candidate;

        if (preg_match('/^\d+@(?:s\.whatsapp\.net|c\.us)$/', $jid)) {
            return $jid;
        }

        $digits = preg_replace('/\D+/', '', $candidate) ?? '';

        return strlen($digits) >= 7 ? $digits : null;
    }

    private function isLidRecipient(string $to): bool
    {
        return str_ends_with(strtolower(trim($to)), '@lid');
    }

    private function recipientType(string $to): string
    {
        $to = strtolower(trim($to));

        if (str_ends_with($to, '@lid')) {
            return 'lid';
        }

        return str_contains($to, '@') ? 'jid' : 'phone';
    }

    /**
     * @return array<int, string>
     */
    private function resolveInstanceCandidates(Restaurant $restaurant, array $config): array
    {
        $instances = [];
        $keys = ['event_instance', 'instance_name', 'instanceName', 'instance', 'session_name', 'session', 'sender_instance', 'instance_id'];
        $scopes = [$config];

        foreach (['evolution', 'whatsapp', 'provider', 'default'] as $nested) {
            if (isset($config[$nested]) && is_array($config[$nested])) {
                $scopes[] = $config[$nested];
            }
        }

        foreach ($scopes as $scope) {
            foreach ($keys as $key) {
                $this->appendInstance($instances, $scope[$key] ?? null);
            }
        }

        try {
            foreach ($restaurant->whatsappSessions()->get() as $session) {
                $state = strtolower(trim((string) ($session->state ?? '')));

                if (in_array($state, ['open', 'connected', 'active', 'authenticated', 'connected_account', 'online'], true)) {
                    $this->appendInstance($instances, $session->phone ?? null);
                }
            }
        } catch (\Throwable $e) {
            Log::debug('EvolutionDriver: no se pudieron leer whatsappSessions', ['error' => $e->getMessage()]);
        }

        $this->appendInstance($instances, $this->env('EVOLUTION_INSTANCE', ''));

        $key = $restaurant->getKey();
        $this->appendInstance($instances, $key !== null ? 'restaurant_'.$key : 'restaurant');

        return $instances;
    }

    private function resolveInstance(Restaurant $restaurant, array $config): string
    {
        return $this->resolveInstanceCandidates($restaurant, $config)[0] ?? 'restaurant';
    }

    private function appendInstance(array &$instances, mixed $value): void
    {
        if (! is_scalar($value)) {
            return;
        }

        $value = trim((string) $value);

        if ($value !== '' && ! in_array($value, $instances, true)) {
            $instances[] = $value;
        }
    }

    private function isUnknownInstanceFailure(array $result): bool
    {
        if (($result['error_code'] ?? null) !== 'provider_error') {
            return false;
        }

        if ((int) ($result['http_status'] ?? 0) === 404) {
            return true;
        }

        $error = strtolower((string) ($result['error'] ?? ''));
        $raw = strtolower((string) json_encode($result['raw'] ?? []));

        return str_contains($error, 'instance does not exist')
            || str_contains($error, 'instance not found')
            || str_contains($raw, 'instance does not exist')
            || str_contains($raw, 'instance not found');
    }

    private function extractMessageId(array $json): ?string
    {
        $candidates = [
            $json['key']['id'] ?? null,
            $json['id'] ?? null,
            $json['messageId'] ?? null,
            $json['message_id'] ?? null,
            $json['messages'][0]['id'] ?? null,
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
        $message = $json['message'] ?? $json['error'] ?? $json['response']['message'] ?? null;

        if (is_array($message)) {
            $message = implode('; ', array_map('strval', $message));
        }

        $message = is_string($message) && $message !== '' ? $message : $fallback;

        return $httpStatus !== null ? $message.' (HTTP '.$httpStatus.')' : $message;
    }

    private function failure(string $code, string $message, ?array $raw = null, ?int $httpStatus = null): array
    {
        return [
            'driver' => $this->name(),
            'success' => false,
            'delivered' => false,
            'status' => 'failed',
            'error_code' => $code,
            'error' => $message,
            'http_status' => $httpStatus,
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

            foreach (['evolution', 'whatsapp', 'provider', 'default'] as $nested) {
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
