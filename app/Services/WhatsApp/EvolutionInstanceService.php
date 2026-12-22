<?php

namespace App\Services\WhatsApp;

use App\Models\Restaurant;
use App\Services\PlanEntitlementService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Provisioning y control de instancias de Evolution API por restaurante.
 *
 * Todas las llamadas son tolerantes a fallos: si Evolution no responde, el
 * restaurante queda creado y el error se devuelve para reintentar después.
 */
class EvolutionInstanceService
{
    private const EVENTS = [
        'MESSAGES_UPSERT',
        'CONNECTION_UPDATE',
        'QRCODE_UPDATED',
    ];

    public function instanceName(Restaurant $restaurant): string
    {
        $config = $this->config($restaurant);
        $instance = trim((string) ($config['instance'] ?? $config['instance_name'] ?? ''));

        return $instance !== '' ? $instance : 'restaurant_'.$restaurant->getKey();
    }

    public function webhookUrl(Restaurant $restaurant): string
    {
        return route('webhooks.evolution', ['instance' => $this->instanceName($restaurant)]);
    }

    /**
     * Crea la instancia (si no existe) y configura el webhook.
     *
     * @return array{ok: bool, instance: string, qr: ?string, error: ?string, state: string}
     */
    public function create(Restaurant $restaurant): array
    {
        $instance = $this->instanceName($restaurant);
        $config = $this->config($restaurant);

        $blocked = $this->planBlockForCreation($restaurant, $instance);
        if ($blocked !== null) {
            return $blocked;
        }

        $config['instance'] = $instance;

        $client = $this->client($restaurant);

        if ($client === null) {
            return $this->save($restaurant, $config, [
                'ok' => false,
                'instance' => $instance,
                'qr' => null,
                'error' => 'Falta la URL base o la API key de Evolution API.',
                'state' => 'disconnected',
            ]);
        }

        [$baseUrl, $headers, $timeout] = $client;

        try {
            $response = Http::withHeaders($headers)
                ->timeout($timeout)
                ->acceptJson()
                ->post($baseUrl.'/instance/create', [
                    'instanceName' => $instance,
                    'qrcode' => true,
                    'integration' => 'WHATSAPP-BAILEYS',
                ]);

            $json = $response->json();
            $json = is_array($json) ? $json : [];

            if (! $response->successful()) {
                $message = (string) ($json['message'] ?? $json['error'] ?? 'Evolution API respondió con error.');

                if (str_contains(strtolower($message), 'already') || str_contains(strtolower($message), 'exists')) {
                    return $this->connect($restaurant);
                }

                Log::warning('EvolutionInstance: no se pudo crear la instancia', [
                    'restaurant_id' => $restaurant->getKey(),
                    'instance' => $instance,
                    'status' => $response->status(),
                    'message' => $message,
                ]);

                return $this->save($restaurant, $config, [
                    'ok' => false,
                    'instance' => $instance,
                    'qr' => null,
                    'error' => $message,
                    'state' => 'disconnected',
                ]);
            }

            $qr = $this->extractQr($json);
            $config['connection_state'] = 'disconnected';
            $config['webhook_url'] = $this->webhookUrl($restaurant);

            if ($qr !== null) {
                $config['qr'] = $qr;
            }

            $this->sendWebhookConfig($baseUrl, $headers, $timeout, $instance);

            return $this->save($restaurant, $config, [
                'ok' => true,
                'instance' => $instance,
                'qr' => $qr,
                'error' => null,
                'state' => 'disconnected',
            ]);
        } catch (\Throwable $e) {
            Log::error('EvolutionInstance: excepción al crear instancia', [
                'restaurant_id' => $restaurant->getKey(),
                'error' => $e->getMessage(),
            ]);

            return $this->save($restaurant, $config, [
                'ok' => false,
                'instance' => $instance,
                'qr' => null,
                'error' => $e->getMessage(),
                'state' => 'disconnected',
            ]);
        }
    }

    /**
     * Solicita un QR nuevo (o el actual) para vincular el teléfono.
     *
     * @return array{ok: bool, instance: string, qr: ?string, error: ?string, state: string}
     */
    public function connect(Restaurant $restaurant): array
    {
        $instance = $this->instanceName($restaurant);
        $config = $this->config($restaurant);

        $blocked = $this->planBlockForCreation($restaurant, $instance);
        if ($blocked !== null) {
            return $blocked;
        }

        $config['instance'] = $instance;

        $client = $this->client($restaurant);

        if ($client === null) {
            return $this->save($restaurant, $config, [
                'ok' => false,
                'instance' => $instance,
                'qr' => null,
                'error' => 'Falta la URL base o la API key de Evolution API.',
                'state' => 'disconnected',
            ]);
        }

        [$baseUrl, $headers, $timeout] = $client;

        try {
            $response = Http::withHeaders($headers)
                ->timeout($timeout)
                ->acceptJson()
                ->get($baseUrl.'/instance/connect/'.rawurlencode($instance));

            $json = $response->json();
            $json = is_array($json) ? $json : [];

            if (! $response->successful()) {
                return $this->save($restaurant, $config, [
                    'ok' => false,
                    'instance' => $instance,
                    'qr' => null,
                    'error' => (string) ($json['message'] ?? 'No se pudo obtener el QR.'),
                    'state' => 'disconnected',
                ]);
            }

            $qr = $this->extractQr($json);

            if ($qr !== null) {
                $config['qr'] = $qr;
            }

            return $this->save($restaurant, $config, [
                'ok' => $qr !== null,
                'instance' => $instance,
                'qr' => $qr,
                'error' => $qr === null ? 'Evolution API no devolvió un QR.' : null,
                'state' => 'disconnected',
            ]);
        } catch (\Throwable $e) {
            return $this->save($restaurant, $config, [
                'ok' => false,
                'instance' => $instance,
                'qr' => null,
                'error' => $e->getMessage(),
                'state' => 'disconnected',
            ]);
        }
    }

    /**
     * Consulta el estado real de conexión y lo persiste.
     *
     * @return array{ok: bool, instance: string, state: string, connected: bool, error: ?string}
     */
    public function state(Restaurant $restaurant): array
    {
        $instance = $this->instanceName($restaurant);
        $config = $this->config($restaurant);
        $client = $this->client($restaurant);

        if ($client === null) {
            return [
                'ok' => false,
                'instance' => $instance,
                'state' => 'disconnected',
                'connected' => false,
                'error' => 'Falta la URL base o la API key de Evolution API.',
            ];
        }

        [$baseUrl, $headers, $timeout] = $client;

        try {
            $response = Http::withHeaders($headers)
                ->timeout($timeout)
                ->acceptJson()
                ->get($baseUrl.'/instance/connectionState/'.rawurlencode($instance));

            $json = $response->json();
            $json = is_array($json) ? $json : [];
            $state = strtolower(trim((string) (data_get($json, 'instance.state') ?? data_get($json, 'state') ?? '')));

            if (! $response->successful() || $state === '') {
                return [
                    'ok' => false,
                    'instance' => $instance,
                    'state' => 'disconnected',
                    'connected' => false,
                    'error' => (string) ($json['message'] ?? 'No se pudo verificar la conexión.'),
                ];
            }

            $config['connection_state'] = $state;
            $restaurant->update(['whatsapp_config' => $config]);

            return [
                'ok' => true,
                'instance' => $instance,
                'state' => $state,
                'connected' => in_array($state, ['open', 'connected', 'online', 'authenticated'], true),
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'instance' => $instance,
                'state' => 'disconnected',
                'connected' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Reconecta: verifica estado; si no está conectado, pide un QR nuevo.
     *
     * @return array{ok: bool, instance: string, qr: ?string, state: string, error: ?string}
     */
    public function reconnect(Restaurant $restaurant): array
    {
        $state = $this->state($restaurant);

        if ($state['connected']) {
            return [
                'ok' => true,
                'instance' => $state['instance'],
                'qr' => null,
                'state' => $state['state'],
                'error' => null,
            ];
        }

        return $this->connect($restaurant);
    }

    /**
     * @return array{ok: bool, instance: string, url: string, error: ?string}
     */
    public function configureWebhook(Restaurant $restaurant): array
    {
        $instance = $this->instanceName($restaurant);
        $url = $this->webhookUrl($restaurant);
        $client = $this->client($restaurant);

        if ($client === null) {
            return [
                'ok' => false,
                'instance' => $instance,
                'url' => $url,
                'error' => 'Falta la URL base o la API key de Evolution API.',
            ];
        }

        [$baseUrl, $headers, $timeout] = $client;

        $result = $this->sendWebhookConfig($baseUrl, $headers, $timeout, $instance);

        if ($result['ok']) {
            $config = $this->config($restaurant);
            $config['instance'] = $instance;
            $config['webhook_url'] = $url;
            $restaurant->update([
                'whatsapp_provider' => 'evolution',
                'whatsapp_config' => $config,
            ]);
        }

        return [
            'ok' => $result['ok'],
            'instance' => $instance,
            'url' => $url,
            'error' => $result['error'],
        ];
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    private function sendWebhookConfig(string $baseUrl, array $headers, int $timeout, string $instance): array
    {
        $webhook = [
            'enabled' => true,
            'url' => route('webhooks.evolution', ['instance' => $instance]),
            'events' => self::EVENTS,
            'webhookByEvents' => false,
            'webhookBase64' => false,
        ];

        try {
            $response = Http::withHeaders($headers)
                ->timeout($timeout)
                ->acceptJson()
                ->post($baseUrl.'/webhook/set/'.rawurlencode($instance), [
                    'webhook' => $webhook,
                    'url' => $webhook['url'],
                    'enabled' => true,
                    'events' => self::EVENTS,
                ]);

            if (! $response->successful()) {
                $message = (string) ($response->json('message') ?? $response->json('error') ?? 'Evolution API respondió HTTP '.$response->status().'.');

                return ['ok' => false, 'error' => $message];
            }

            return ['ok' => true, 'error' => null];
        } catch (\Throwable $e) {
            Log::warning('EvolutionInstance: no se pudo configurar el webhook', [
                'instance' => $instance,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function extractQr(array $json): ?string
    {
        foreach ([
            'qrcode.base64',
            'qrcode.code',
            'base64',
            'code',
            'qrcode',
            'data.qrcode.base64',
            'data.base64',
            'data.code',
        ] as $key) {
            $value = data_get($json, $key);

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * @return array{ok: bool, instance: string, qr: ?string, error: ?string, state: string}
     */
    private function save(Restaurant $restaurant, array $config, array $result): array
    {
        $config['webhook_url'] = $config['webhook_url'] ?? $this->webhookUrl($restaurant);
        $config['connection_state'] = $result['state'] ?? ($config['connection_state'] ?? 'disconnected');

        $instance = trim((string) ($config['instance'] ?? $this->instanceName($restaurant)));

        if ($instance !== '') {
            $list = is_array($config['instances'] ?? null) ? $config['instances'] : [];
            $names = [];

            foreach ($list as $entry) {
                $value = is_array($entry) ? ($entry['instance'] ?? $entry['name'] ?? null) : $entry;
                if (is_string($value) && trim($value) !== '') {
                    $names[] = trim($value);
                }
            }

            if (! in_array($instance, $names, true)) {
                $names[] = $instance;
            }

            $config['instances'] = array_values(array_unique($names));
        }

        $restaurant->update([
            'whatsapp_provider' => 'evolution',
            'whatsapp_config' => $config,
        ]);

        return $result;
    }

    private function planBlockForCreation(Restaurant $restaurant, string $instance): ?array
    {
        if (! $this->entitlements()->whatsappAiEnabled($restaurant)) {
            return [
                'ok' => false,
                'instance' => $instance,
                'qr' => null,
                'error' => 'El plan actual no incluye el bot de WhatsApp con IA.',
                'state' => 'disconnected',
            ];
        }

        if (! $this->entitlements()->canCreateWhatsappInstance($restaurant, $instance)) {
            $max = $this->entitlements()->maxWhatsappInstances($restaurant);
            $message = $max !== null
                ? 'Tu plan permite hasta '.$max.' instancia(s) de WhatsApp.'
                : 'Tu plan actual no permite crear más instancias de WhatsApp.';

            return [
                'ok' => false,
                'instance' => $instance,
                'qr' => null,
                'error' => $message,
                'state' => 'disconnected',
            ];
        }

        return null;
    }

    private function entitlements(): PlanEntitlementService
    {
        return app(PlanEntitlementService::class);
    }

    /**
     * @return array{0: string, 1: array<string, string>, 2: int}|null
     */
    private function client(Restaurant $restaurant): ?array
    {
        $config = $this->config($restaurant);
        $baseUrl = rtrim(trim((string) ($config['base_url'] ?? config('services.whatsapp.evolution.base_url', ''))), '/');
        $apiKey = $this->apiKey($config, $restaurant);

        if ($baseUrl === '' || $apiKey === '') {
            return null;
        }

        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'apikey' => $apiKey];

        return [$baseUrl, $headers, (int) config('services.whatsapp.timeout', 10)];
    }

    private function apiKey(array $config, Restaurant $restaurant): string
    {
        $stored = $config['api_key'] ?? null;

        if (is_string($stored) && trim($stored) !== '') {
            try {
                return Crypt::decryptString($stored);
            } catch (\Throwable $e) {
                return trim($stored);
            }
        }

        return (string) config('services.whatsapp.evolution.api_key', '');
    }

    private function config(Restaurant $restaurant): array
    {
        return is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];
    }
}
