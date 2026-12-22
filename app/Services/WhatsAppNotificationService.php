<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Restaurant;
use App\Services\AI\WhatsAppConversationStore;
use App\Services\WhatsApp\Drivers\CloudApiDriver;
use App\Services\WhatsApp\Drivers\EvolutionDriver;
use App\Services\WhatsApp\Drivers\WaMeLinkDriver;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WhatsAppNotificationService
{
    public const PROVIDER_EVOLUTION = 'evolution';

    public const PROVIDER_CLOUD_API = 'cloud_api';

    public const PROVIDER_WA_ME = 'wa_me';

    public const ORDER_STATUS_PENDING = 'pending';

    public const ORDER_STATUS_ACCEPTED = 'accepted';

    public const ORDER_STATUS_PREPARING = 'preparing';

    public const ORDER_STATUS_READY = 'ready';

    public const ORDER_STATUS_DELIVERED = 'delivered';

    public const ORDER_STATUS_PAID = 'paid';

    public const ORDER_STATUS_CANCELLED = 'cancelled';

    public const ORDER_STATUSES = [
        self::ORDER_STATUS_PENDING,
        self::ORDER_STATUS_ACCEPTED,
        self::ORDER_STATUS_PREPARING,
        self::ORDER_STATUS_READY,
        self::ORDER_STATUS_DELIVERED,
        self::ORDER_STATUS_PAID,
        self::ORDER_STATUS_CANCELLED,
    ];

    public const STATUS_CONFIRMADO = 'confirmado';

    public const STATUS_PREPARANDO = 'preparando';

    public const STATUS_EN_CAMINO = 'en_camino';

    public const STATUS_ENTREGADO = 'entregado';

    public const NOTIFIABLE_STATUSES = [
        self::STATUS_CONFIRMADO,
        self::STATUS_PREPARANDO,
        self::STATUS_EN_CAMINO,
        self::STATUS_ENTREGADO,
    ];

    public const STATUS_MAP = [
        'pending' => self::ORDER_STATUS_PENDING,
        'pendiente' => self::ORDER_STATUS_PENDING,
        'new' => self::ORDER_STATUS_PENDING,
        'nuevo' => self::ORDER_STATUS_PENDING,
        'accepted' => self::STATUS_CONFIRMADO,
        'accept' => self::STATUS_CONFIRMADO,
        'aceptado' => self::STATUS_CONFIRMADO,
        'confirmed' => self::STATUS_CONFIRMADO,
        'confirmado' => self::STATUS_CONFIRMADO,
        'confirmada' => self::STATUS_CONFIRMADO,
        'preparing' => self::STATUS_PREPARANDO,
        'preparando' => self::STATUS_PREPARANDO,
        'in_preparation' => self::STATUS_PREPARANDO,
        'en_preparacion' => self::STATUS_PREPARANDO,
        'ready' => self::ORDER_STATUS_READY,
        'listo' => self::ORDER_STATUS_READY,
        'lista' => self::ORDER_STATUS_READY,
        'prepared' => self::ORDER_STATUS_READY,
        'en_camino' => self::STATUS_EN_CAMINO,
        'en-camino' => self::STATUS_EN_CAMINO,
        'on_the_way' => self::STATUS_EN_CAMINO,
        'out_for_delivery' => self::STATUS_EN_CAMINO,
        'out-for-delivery' => self::STATUS_EN_CAMINO,
        'shipped' => self::STATUS_EN_CAMINO,
        'en_transito' => self::STATUS_EN_CAMINO,
        'en_transit' => self::STATUS_EN_CAMINO,
        'dispatched' => self::STATUS_EN_CAMINO,
        'delivered' => self::STATUS_ENTREGADO,
        'delivery_completed' => self::STATUS_ENTREGADO,
        'entregado' => self::STATUS_ENTREGADO,
        'entregada' => self::STATUS_ENTREGADO,
        'paid' => self::ORDER_STATUS_PAID,
        'pagado' => self::ORDER_STATUS_PAID,
        'pagada' => self::ORDER_STATUS_PAID,
        'cancelled' => self::ORDER_STATUS_CANCELLED,
        'cancelado' => self::ORDER_STATUS_CANCELLED,
        'cancelada' => self::ORDER_STATUS_CANCELLED,
        'canceled' => self::ORDER_STATUS_CANCELLED,
        'cancelled_order' => self::ORDER_STATUS_CANCELLED,
    ];

    public const EVENT_STATUS_CHANGE = 'status_change';

    public const EVENT_DELAY = 'demora';

    private const PROVIDER_ALIASES = [
        'evolution' => self::PROVIDER_EVOLUTION,
        'evolution_api' => self::PROVIDER_EVOLUTION,
        'evolution-api' => self::PROVIDER_EVOLUTION,
        'evolutionapi' => self::PROVIDER_EVOLUTION,
        'baileys' => self::PROVIDER_EVOLUTION,
        'cloud' => self::PROVIDER_CLOUD_API,
        'cloud_api' => self::PROVIDER_CLOUD_API,
        'cloud-api' => self::PROVIDER_CLOUD_API,
        'cloudapi' => self::PROVIDER_CLOUD_API,
        'meta' => self::PROVIDER_CLOUD_API,
        'meta_cloud' => self::PROVIDER_CLOUD_API,
        'whatsapp_cloud' => self::PROVIDER_CLOUD_API,
        'whatsapp_business' => self::PROVIDER_CLOUD_API,
        'waba' => self::PROVIDER_CLOUD_API,
        'official' => self::PROVIDER_CLOUD_API,
        'wa_me' => self::PROVIDER_WA_ME,
        'wa.me' => self::PROVIDER_WA_ME,
        'wa-me' => self::PROVIDER_WA_ME,
        'wame' => self::PROVIDER_WA_ME,
        'wa' => self::PROVIDER_WA_ME,
        'link' => self::PROVIDER_WA_ME,
        'wa_link' => self::PROVIDER_WA_ME,
        'wa-link' => self::PROVIDER_WA_ME,
        'manual' => self::PROVIDER_WA_ME,
    ];

    private const SENSITIVE_KEYS = [
        'api_key',
        'apikey',
        'apikey_token',
        'key',
        'token',
        'access_token',
        'auth_token',
        'bearer_token',
        'instance_token',
        'secret',
        'api_secret',
        'app_secret',
        'client_secret',
        'webhook_secret',
        'password',
    ];

    private const DECRYPT_PREFIXES = ['enc:', 'encrypted:'];

    public function __construct(
        private ?EvolutionDriver $evolutionDriver = null,
        private ?CloudApiDriver $cloudApiDriver = null,
        private ?WaMeLinkDriver $waMeLinkDriver = null,
        private ?EstimatedTimeService $estimatedTimeService = null,
    ) {
        $this->evolutionDriver ??= new EvolutionDriver;
        $this->cloudApiDriver ??= new CloudApiDriver;
        $this->waMeLinkDriver ??= new WaMeLinkDriver;
        $this->estimatedTimeService ??= new EstimatedTimeService;
    }

    public function notifyStatusChange(Order $order, ?string $status = null): array
    {
        $order->loadMissing(['restaurant', 'zone', 'table']);

        $restaurant = $order->restaurant;
        $status = $this->normalizeStatus($status ?? (string) $order->getAttribute('status'));
        $status = $this->canonicalStatus($status);
        $phone = $this->customerPhone($order);
        $message = $this->buildStatusMessage($order, $status, $restaurant);

        return $this->send($restaurant, $phone, $message, [
            'event' => self::EVENT_STATUS_CHANGE,
            'status' => $status,
            'source' => $this->orderSource($order),
            'order_id' => $order->getKey(),
            'order_number' => $order->order_number,
            'order_type' => $order->order_type,
        ]);
    }

    /**
     * Notifica al cliente que su pedido de delivery fue recibido y está
     * pendiente de validación por parte del restaurante.
     */
    public function notifyOrderReceived(Order $order): array
    {
        $order->loadMissing(['restaurant', 'zone', 'table']);

        $restaurant = $order->restaurant;
        $phone = $this->customerPhone($order);
        $message = $this->buildOrderReceivedMessage($order, $restaurant);

        return $this->send($restaurant, $phone, $message, [
            'event' => 'order_received',
            'status' => self::ORDER_STATUS_PENDING,
            'source' => $this->orderSource($order),
            'order_id' => $order->getKey(),
            'order_number' => $order->order_number,
            'order_type' => $order->order_type,
        ]);
    }

    public function notifyDelay(Order $order, ?int $extraMinutes = null, ?string $reason = null): array
    {
        $order->loadMissing(['restaurant', 'zone', 'table']);

        $restaurant = $order->restaurant;
        $phone = $this->customerPhone($order);
        $message = $this->buildDelayMessage($order, $extraMinutes, $reason, $restaurant);

        return $this->send($restaurant, $phone, $message, [
            'event' => self::EVENT_DELAY,
            'status' => self::EVENT_DELAY,
            'source' => $this->orderSource($order),
            'order_id' => $order->getKey(),
            'order_number' => $order->order_number,
            'order_type' => $order->order_type,
            'extra_minutes' => $extraMinutes,
            'reason' => $reason,
        ]);
    }

    public function notifyStatusChangeIfApplicable(Order $order): ?array
    {
        $status = $this->canonicalStatus($this->normalizeStatus((string) $order->getAttribute('status')));

        if (! in_array($status, self::NOTIFIABLE_STATUSES, true)) {
            return null;
        }

        return $this->notifyStatusChange($order, $status);
    }

    public function send(?Restaurant $restaurant, ?string $to, string $message, array $context = []): array
    {
        if ($restaurant === null) {
            return $this->finalResult(false, null, $context, [], [], 'missing_restaurant', 'No se encontró el restaurante.');
        }

        $config = $this->restaurantConfig($restaurant);
        $eventInstance = $context['event_instance'] ?? null;

        if (is_string($eventInstance) && trim($eventInstance) !== '') {
            $config['event_instance'] = trim($eventInstance);
        }

        $chain = $this->resolveChain($restaurant, $config);
        $primary = $chain[0] ?? self::PROVIDER_EVOLUTION;
        $recipient = $this->normalizePhone($to, $config);
        $attempts = [];

        foreach ($chain as $driverName) {
            $driver = $this->drivers()[$driverName] ?? null;

            if ($driver === null) {
                $attempts[] = ['driver' => $driverName, 'success' => false, 'status' => 'failed', 'error_code' => 'unknown_driver', 'error' => 'Driver no registrado.'];

                continue;
            }

            try {
                $result = $driver->send($recipient ?? '', $message, $restaurant, $config);
            } catch (\Throwable $e) {
                Log::warning('WhatsAppNotificationService: driver lanzó excepción', [
                    'restaurant_id' => $restaurant->getKey(),
                    'driver' => $driverName,
                    'error' => $e->getMessage(),
                ]);

                $result = ['driver' => $driverName, 'success' => false, 'delivered' => false, 'status' => 'failed', 'error_code' => 'provider_exception', 'error' => $e->getMessage()];
            }

            $result = is_array($result) ? $result : ['success' => false, 'status' => 'failed', 'error' => 'Respuesta inválida del driver.'];
            $result['driver'] = $result['driver'] ?? $driverName;
            $attempts[] = $result;

            if ($result['success'] ?? false) {
                $usedFallback = $driverName !== $primary;

                try {
                    app(WhatsAppConversationStore::class)->markBotMessage(
                        $restaurant->getKey(),
                        isset($result['message_id']) ? (string) $result['message_id'] : null,
                    );
                } catch (\Throwable $e) {
                    Log::warning('WhatsAppNotificationService: no se pudo registrar el mensaje del bot', [
                        'restaurant_id' => $restaurant->getKey(),
                        'error' => $e->getMessage(),
                    ]);
                }

                return $this->finalResult(
                    true,
                    $driverName,
                    $context,
                    $chain,
                    $attempts,
                    null,
                    null,
                    [
                        'delivered' => (bool) ($result['delivered'] ?? false),
                        'status' => $result['status'] ?? 'sent',
                        'message_id' => $result['message_id'] ?? null,
                        'wa_me_link' => $result['wa_me_link'] ?? null,
                        'requires_manual_action' => (bool) ($result['requires_manual_action'] ?? false),
                        'fallback_used' => $usedFallback,
                        'fallback' => $usedFallback,
                        'primary_driver' => $primary,
                        'raw' => $result['raw'] ?? null,
                    ],
                );
            }
        }

        $lastError = null;

        foreach (array_reverse($attempts) as $attempt) {
            if (! empty($attempt['error'])) {
                $lastError = $attempt['error'];
                break;
            }
        }

        return $this->finalResult(false, null, $context, $chain, $attempts, 'provider_failed', $lastError ?? 'No se pudo enviar el mensaje por ningún driver.', [
            'fallback_used' => count($chain) > 1,
            'fallback' => count($chain) > 1,
            'fallback_failed' => count($chain) > 1,
            'primary_driver' => $primary,
        ]);
    }

    public function sendTypingIndicator(?Restaurant $restaurant, ?string $to, array $context = []): array
    {
        if ($restaurant === null) {
            return ['driver' => null, 'success' => false, 'status' => 'failed', 'error_code' => 'missing_restaurant', 'error' => 'No se encontró el restaurante.'];
        }

        $config = $this->restaurantConfig($restaurant);
        $eventInstance = $context['event_instance'] ?? null;

        if (is_string($eventInstance) && trim($eventInstance) !== '') {
            $config['event_instance'] = trim($eventInstance);
        }

        $recipient = $this->normalizePhone($to, $config);

        if ($recipient === null) {
            return ['driver' => null, 'success' => false, 'status' => 'failed', 'error_code' => 'missing_recipient', 'error' => 'No se encontró número de destino.'];
        }

        $attempts = [];

        foreach ($this->resolveChain($restaurant, $config) as $driverName) {
            $driver = $this->drivers()[$driverName] ?? null;

            if ($driver === null || ! method_exists($driver, 'sendTyping')) {
                $attempts[] = ['driver' => $driverName, 'success' => false, 'status' => 'unsupported', 'error_code' => 'typing_unsupported', 'error' => 'El driver no admite indicador de escritura.'];

                continue;
            }

            try {
                $result = $driver->sendTyping($recipient, $restaurant, $config);
            } catch (\Throwable $e) {
                Log::warning('WhatsAppNotificationService: el driver lanzó excepción al mostrar escritura', [
                    'restaurant_id' => $restaurant->getKey(),
                    'driver' => $driverName,
                    'error' => $e->getMessage(),
                ]);

                $result = ['driver' => $driverName, 'success' => false, 'status' => 'failed', 'error_code' => 'provider_exception', 'error' => $e->getMessage()];
            }

            $result = is_array($result) ? $result : ['success' => false, 'status' => 'failed', 'error' => 'Respuesta inválida del driver.'];
            $result['driver'] = $result['driver'] ?? $driverName;
            $attempts[] = $result;

            if ($result['success'] ?? false) {
                return $result;
            }
        }

        $last = $attempts[count($attempts) - 1] ?? [];

        return [
            'driver' => $last['driver'] ?? null,
            'success' => false,
            'status' => $last['status'] ?? 'failed',
            'error_code' => $last['error_code'] ?? 'typing_failed',
            'error' => $last['error'] ?? 'No se pudo mostrar el indicador de escritura.',
            'attempts' => $attempts,
        ];
    }

    public function listen(): void
    {
        Order::created(function (Order $order): void {
            if (! $this->automaticNotificationsEnabled()) {
                return;
            }

            if ((string) $order->status !== self::ORDER_STATUS_PENDING) {
                return;
            }

            // Los pedidos generados por el asistente de WhatsApp ya reciben su
            // confirmación en la misma respuesta del webhook.
            if ($this->isWhatsAppOrder($order)) {
                return;
            }

            if (trim((string) $order->customer_phone) === '') {
                return;
            }

            $this->runAfterCommit(function () use ($order): void {
                try {
                    $result = app(self::class)->notifyOrderReceived($order);
                    $order->setAttribute('__notification', $result);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        });

        Order::updated(function (Order $order): void {
            if (! $this->automaticNotificationsEnabled()) {
                return;
            }

            if (! $order->wasChanged('status')) {
                return;
            }

            $status = $order->status;
            $canonical = $this->canonicalStatus((string) $status);

            if (! in_array($canonical, self::ORDER_STATUSES, true) && ! in_array($canonical, self::NOTIFIABLE_STATUSES, true)) {
                return;
            }

            if (trim((string) $order->customer_phone) === '') {
                return;
            }

            $this->runAfterCommit(function () use ($order, $status): void {
                try {
                    app(self::class)->notifyStatusChange($order, $status);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        });
    }

    private function automaticNotificationsEnabled(): bool
    {
        return (bool) config('services.whatsapp.auto_notify', true);
    }

    private function runAfterCommit(callable $callback): void
    {
        if (app()->runningUnitTests() || DB::transactionLevel() === 0) {
            $callback();

            return;
        }

        DB::afterCommit($callback);
    }

    public static function register(): void
    {
        if (function_exists('app')) {
            app(self::class)->listen();

            return;
        }

        (new self)->listen();
    }

    public function restaurantConfig(Restaurant $restaurant): array
    {
        $global = $this->globalConfig();
        $configured = [];

        try {
            $attribute = $restaurant->getAttribute('whatsapp_config');

            if (is_array($attribute)) {
                $configured = $attribute;
            } elseif (is_string($attribute) && trim($attribute) !== '') {
                $configured = $this->decodeConfigString($attribute);
            }
        } catch (\Throwable $e) {
            $configured = [];
        }

        if ($configured === []) {
            try {
                $raw = $restaurant->getRawOriginal('whatsapp_config');

                if (is_array($raw)) {
                    $configured = $raw;
                } elseif (is_string($raw) && trim($raw) !== '') {
                    $configured = $this->decodeConfigString($raw);
                }
            } catch (\Throwable $e) {
                $configured = [];
            }
        }

        $merged = array_merge($global, $configured);
        $merged = $this->decryptConfigArray($merged);

        $whatsapp = $restaurant->getAttribute('whatsapp');

        if (is_string($whatsapp) && trim($whatsapp) !== '') {
            $merged['sender_phone'] = $merged['sender_phone'] ?? $whatsapp;
        }

        $provider = $restaurant->getAttribute('whatsapp_provider');

        if (is_string($provider) && trim($provider) !== '') {
            $merged['provider'] = $merged['provider'] ?? $provider;
            $merged['__restaurant_provider'] = $provider;
        }

        return $merged;
    }

    public function restaurantProvider(Restaurant $restaurant): string
    {
        $config = $this->restaurantConfig($restaurant);
        $provider = $restaurant->getAttribute('whatsapp_provider');

        if (! is_string($provider) || trim($provider) === '') {
            $provider = is_string($config['provider'] ?? null) ? $config['provider'] : null;
        }

        if (! is_string($provider) || trim($provider) === '') {
            $provider = $this->envString('WHATSAPP_PROVIDER', self::PROVIDER_EVOLUTION);
        }

        return $this->normalizeProvider($provider ?? self::PROVIDER_EVOLUTION);
    }

    public function normalizePhone(?string $phone, array $config = []): ?string
    {
        if ($phone === null) {
            return null;
        }

        $trimmed = trim($phone);

        if ($trimmed === '') {
            return null;
        }

        $jid = strtolower(preg_replace('/:\d+@/', '@', $trimmed) ?? $trimmed);

        if (preg_match('/^\d+@(?:lid|s\.whatsapp\.net|c\.us)$/', $jid)) {
            return $jid;
        }

        $hadPlus = str_starts_with($trimmed, '+');
        $hadInternationalPrefix = str_starts_with((preg_replace('/\s+/', '', $trimmed) ?? ''), '00');

        $digits = preg_replace('/\D+/', '', $trimmed);

        if ($digits === null || $digits === '') {
            return null;
        }

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $hadInternationalPrefix = true;
        }

        if ($digits === '') {
            return null;
        }

        $countryCode = '';

        foreach (['default_country_code', 'country_code', 'phone_country_code', 'dial_code'] as $key) {
            if (isset($config[$key]) && is_scalar($config[$key])) {
                $countryCode = preg_replace('/\D+/', '', (string) $config[$key]) ?? '';
                break;
            }
        }

        if ($countryCode === '') {
            $countryCode = preg_replace('/\D+/', '', $this->envString('WHATSAPP_DEFAULT_COUNTRY_CODE', $this->envString('WHATSAPP_COUNTRY_CODE', ''))) ?? '';
        }

        if (
            $countryCode !== ''
            && ! $hadPlus
            && ! $hadInternationalPrefix
            && ! str_starts_with($digits, $countryCode)
            && strlen($digits) <= 10
        ) {
            $digits = $countryCode.$digits;
        }

        return $digits;
    }

    public function drivers(): array
    {
        return [
            self::PROVIDER_EVOLUTION => $this->evolutionDriver ?? new EvolutionDriver,
            self::PROVIDER_CLOUD_API => $this->cloudApiDriver ?? new CloudApiDriver,
            self::PROVIDER_WA_ME => $this->waMeLinkDriver ?? new WaMeLinkDriver,
        ];
    }

    private function buildStatusMessage(Order $order, string $status, ?Restaurant $restaurant): string
    {
        $orderNumber = trim((string) ($order->order_number ?? ''));
        $orderNumber = $orderNumber !== '' ? $orderNumber : '#'.$order->getKey();
        $restaurantName = $this->restaurantName($restaurant);
        $customerName = trim((string) ($order->customer_name ?? ''));
        $greeting = $customerName !== '' ? 'Hola '.$customerName.', ' : 'Hola, ';
        $label = $this->statusLabel($status);
        $eta = $this->statusEtaText($order, $status);

        $body = match ($status) {
            self::ORDER_STATUS_PENDING => 'tu pedido '.$orderNumber.' fue recibido y está en espera de validación por '.$restaurantName.'.'.$eta,
            self::STATUS_CONFIRMADO => 'tu pedido '.$orderNumber.' fue confirmado por '.$restaurantName.'.'.$eta,
            self::STATUS_PREPARANDO => 'tu pedido '.$orderNumber.' está en preparación.'.$eta,
            self::ORDER_STATUS_READY => 'tu pedido '.$orderNumber.' está listo.'.$eta,
            self::STATUS_EN_CAMINO => 'tu pedido '.$orderNumber.' va en camino.'.$eta,
            self::STATUS_ENTREGADO => 'tu pedido '.$orderNumber.' fue entregado. ¡Gracias por tu compra!',
            self::ORDER_STATUS_PAID => 'tu pedido '.$orderNumber.' fue marcado como pagado.',
            self::ORDER_STATUS_CANCELLED => 'tu pedido '.$orderNumber.' fue cancelado por '.$restaurantName.'.',
            default => 'tu pedido '.$orderNumber.' cambió de estado a '.$label.'.'.$eta,
        };

        $message = $greeting.$body;
        $message .= "\nCódigo: ".$orderNumber." · Estado: ".$label.'.';
        $message .= "\nSeguimiento: ".$this->trackingUrl($order);

        if ($this->isWebOrder($order) && in_array($status, [self::STATUS_CONFIRMADO, self::STATUS_PREPARANDO], true)) {
            $payment = $this->paymentInstructions($restaurant);

            if ($payment !== null && trim($payment) !== '') {
                $message .= "\n\n".$payment;
            }
        }

        return $message;
    }

    private function statusEtaText(Order $order, string $status): string
    {
        $isDelivery = strtolower((string) ($order->order_type ?? '')) === 'delivery';
        $minutes = $this->statusEtaMinutes($order, $status, $isDelivery);

        return match ($status) {
            self::ORDER_STATUS_PENDING,
            self::STATUS_CONFIRMADO => $minutes !== null ? ' Tiempo estimado: ~'.$minutes.' min.' : '',
            self::STATUS_PREPARANDO => $minutes !== null ? ' Tiempo estimado de preparación: ~'.$minutes.' min.' : '',
            self::ORDER_STATUS_READY => $isDelivery
                ? ($minutes !== null ? ' Tiempo estimado de entrega: ~'.$minutes.' min.' : '')
                : ' Puedes retirarlo ahora.',
            self::STATUS_EN_CAMINO => $minutes !== null ? ' Tiempo estimado de llegada: ~'.$minutes.' min.' : '',
            self::STATUS_ENTREGADO,
            self::ORDER_STATUS_PAID,
            self::ORDER_STATUS_CANCELLED => '',
            default => $minutes !== null ? ' Tiempo estimado: ~'.$minutes.' min.' : '',
        };
    }

    private function statusEtaMinutes(Order $order, string $status, bool $isDelivery): ?int
    {
        $total = $this->orderEstimatedMinutes($order);

        if ($total === null) {
            return null;
        }

        return match ($status) {
            self::ORDER_STATUS_PENDING,
            self::STATUS_CONFIRMADO => $total,
            self::STATUS_PREPARANDO => max(1, (int) ceil($total / 2)),
            self::ORDER_STATUS_READY => $isDelivery ? max(1, (int) ceil($total / 4)) : null,
            self::STATUS_EN_CAMINO => max(1, (int) ceil($total / 4)),
            self::STATUS_ENTREGADO,
            self::ORDER_STATUS_PAID,
            self::ORDER_STATUS_CANCELLED => null,
            default => $total,
        };
    }

    private function orderEstimatedMinutes(Order $order): ?int
    {
        $minutes = $order->estimated_minutes;

        if (! is_numeric($minutes)) {
            try {
                $minutes = $this->estimatedTimeService?->estimate($order)['estimated_minutes'] ?? null;
            } catch (\Throwable $e) {
                $minutes = null;
            }
        }

        if (! is_numeric($minutes)) {
            return null;
        }

        return max(0, (int) $minutes);
    }

    private function statusLabel(string $status): string
    {
        $key = strtolower(trim($status));
        $key = str_replace('-', '_', $key);
        $key = self::STATUS_MAP[$key] ?? $key;

        return match ($key) {
            self::ORDER_STATUS_PENDING => 'en espera de validación',
            self::STATUS_CONFIRMADO => 'confirmado',
            self::STATUS_PREPARANDO => 'en preparación',
            self::ORDER_STATUS_READY => 'listo',
            self::STATUS_EN_CAMINO => 'en camino',
            self::STATUS_ENTREGADO => 'entregado',
            self::ORDER_STATUS_PAID => 'pagado',
            self::ORDER_STATUS_CANCELLED => 'cancelado',
            default => $key,
        };
    }

    private function buildOrderReceivedMessage(Order $order, ?Restaurant $restaurant): string
    {
        $orderNumber = trim((string) ($order->order_number ?? ''));
        $orderNumber = $orderNumber !== '' ? $orderNumber : '#'.$order->getKey();
        $customerName = trim((string) ($order->customer_name ?? ''));
        $greeting = $customerName !== '' ? '¡Hola '.$customerName.'! ' : '¡Hola! ';
        $restaurantName = $this->restaurantName($restaurant);
        $total = number_format((float) $order->total, 2, ',', '.');
        $trackingUrl = $this->trackingUrl($order);

        $lines = [
            $greeting.'Recibimos tu pedido '.$orderNumber.' por $'.$total.' en '.$restaurantName.'.',
            $this->isWebOrder($order)
                ? 'Estamos validando disponibilidad y te enviaremos los datos de pago en breve.'
                : 'Estamos validando disponibilidad y te confirmaremos a la brevedad.',
            'Estado: pendiente de validación.',
            'Seguimiento: '.$trackingUrl,
        ];

        return implode("\n", $lines);
    }

    private function paymentInstructions(?Restaurant $restaurant): ?string
    {
        if ($restaurant === null) {
            return null;
        }

        try {
            $config = $this->restaurantConfig($restaurant);
        } catch (\Throwable $e) {
            $config = [];
        }

        $alias = $this->firstConfigString($config, [
            'payment_alias', 'transfer_alias', 'account_alias', 'alias',
            'mercadopago_alias', 'mp_alias',
        ]);
        $cbu = $this->firstConfigString($config, [
            'payment_cbu', 'transfer_cbu', 'account_cbu', 'payment_cvu', 'transfer_cvu',
            'cbu', 'cvu',
        ]);
        $holder = $this->firstConfigString($config, [
            'account_holder', 'account_holder_name', 'payment_holder', 'holder_name',
            'bank_account_holder', 'titular',
        ]);
        $bank = $this->firstConfigString($config, [
            'bank_name', 'payment_bank', 'bank', 'banco',
        ]);
        $custom = $this->firstConfigString($config, [
            'payment_instructions', 'payment_note', 'transfer_instructions', 'payment_details',
        ]);

        $lines = [];

        if ($alias !== null) {
            $lines[] = '• Llave / Alias: '.$alias;
        }

        if ($cbu !== null) {
            $lines[] = '• Número / Cuenta: '.$cbu;
        }

        if ($holder !== null) {
            $lines[] = '• Titular: '.$holder;
        }

        if ($bank !== null) {
            $lines[] = '• Entidad / Billetera: '.$bank;
        }

        if ($custom !== null) {
            $lines[] = $custom;
        }

        if ($lines === []) {
            return 'Para confirmar el pago, transfiere el total y envía por aquí la foto o captura del comprobante.';
        }

        return "Datos de pago:\n".implode("\n", $lines)."\nEnvía por aquí la foto o captura del comprobante para validar tu pedido.";
    }

    private function firstConfigString(array $config, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $config[$key] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }

            foreach (['payment', 'transfer', 'bank_account', 'whatsapp', 'evolution'] as $nested) {
                $nestedValue = $config[$nested][$key] ?? null;

                if (is_scalar($nestedValue) && trim((string) $nestedValue) !== '') {
                    return trim((string) $nestedValue);
                }
            }
        }

        return null;
    }

    private function trackingUrl(Order $order): string
    {
        $code = trim((string) ($order->order_number ?? ''));

        if ($code === '') {
            $code = (string) $order->getKey();
        }

        $path = '/pedido/'.rawurlencode($code);
        $base = $this->publicBaseUrl($order->restaurant);

        return rtrim($base, '/').$path;
    }

    private function publicBaseUrl(?Restaurant $restaurant): string
    {
        $config = [];

        if ($restaurant !== null) {
            try {
                $config = $this->restaurantConfig($restaurant);
            } catch (\Throwable $e) {
                $config = [];
            }
        }

        $base = $this->firstConfigString($config, ['public_url', 'app_url', 'menu_base_url', 'menu_url']);

        if ($base === null) {
            $base = trim((string) config('app.url'));
        }

        $base = trim((string) $base);

        if (str_contains(strtolower($base), 'host.docker.internal')) {
            $fallback = trim((string) config('app.url'));

            $base = str_contains(strtolower($fallback), 'host.docker.internal') ? 'http://localhost' : $fallback;
        }

        if ($base === '') {
            $base = 'http://localhost';
        }

        $base = preg_replace('#/(menu|pedido)(/.*)?$#i', '', $base) ?? $base;

        return rtrim($base, '/');
    }

    private function orderSource(Order $order): string
    {
        $source = strtolower(trim((string) ($order->source ?? '')));

        return match ($source) {
            'whatsapp', 'whatsapp_ai' => 'whatsapp',
            'web', 'web_delivery', 'web_dine_in' => 'web',
            default => $source,
        };
    }

    private function isWebOrder(Order $order): bool
    {
        return $this->orderSource($order) === 'web';
    }

    private function isWhatsAppOrder(Order $order): bool
    {
        return $this->orderSource($order) === 'whatsapp';
    }

    private function buildDelayMessage(Order $order, ?int $extraMinutes, ?string $reason, ?Restaurant $restaurant): string
    {
        $orderNumber = trim((string) ($order->order_number ?? ''));
        $orderNumber = $orderNumber !== '' ? $orderNumber : '#'.$order->getKey();
        $customerName = trim((string) ($order->customer_name ?? ''));
        $greeting = $customerName !== '' ? 'Hola '.$customerName.', ' : 'Hola, ';

        $extra = $extraMinutes !== null && $extraMinutes > 0 ? ' Se suman ~'.$extraMinutes.' min extra.' : '';
        $eta = null;

        if (is_numeric($order->estimated_minutes)) {
            $eta = (int) $order->estimated_minutes;
        } else {
            try {
                $eta = $this->estimatedTimeService?->estimate($order, max(0, (int) $extraMinutes))['estimated_minutes'] ?? null;
            } catch (\Throwable $e) {
                $eta = null;
            }
        }

        $etaText = $eta !== null ? ' Nuevo tiempo estimado: ~'.$eta.' min.' : '';
        $reasonText = $reason !== null && trim($reason) !== '' ? ' '.trim($reason) : '';
        $restaurantName = $this->restaurantName($restaurant);

        return $greeting.'te informamos una demora en tu pedido '.$orderNumber.' de '.$restaurantName.'.'.$extra.$etaText.$reasonText
            ."\nSeguimiento: ".$this->trackingUrl($order);
    }

    private function customerPhone(Order $order): ?string
    {
        $phone = $order->customer_phone;

        if ($phone !== null && trim((string) $phone) !== '') {
            return trim((string) $phone);
        }

        return null;
    }

    private function restaurantName(?Restaurant $restaurant): string
    {
        if ($restaurant === null) {
            return 'el restaurante';
        }

        $name = $restaurant->getAttribute('name');

        if (is_string($name) && trim($name) !== '') {
            return trim($name);
        }

        try {
            $businessName = $restaurant->business?->name;

            if (is_string($businessName) && trim($businessName) !== '') {
                return trim($businessName);
            }
        } catch (\Throwable $e) {
        }

        return 'el restaurante';
    }

    private function normalizeStatus(string $status): string
    {
        return strtolower(trim($status));
    }

    public function canonicalStatus(string $status): string
    {
        $key = $this->normalizeStatus($status);
        $key = str_replace('-', '_', $key);

        return self::STATUS_MAP[$key] ?? $key;
    }

    private function normalizeProvider(string $provider): string
    {
        $key = strtolower(trim($provider));
        $key = str_replace(' ', '_', $key);

        return self::PROVIDER_ALIASES[$key] ?? self::PROVIDER_EVOLUTION;
    }

    private function resolveChain(Restaurant $restaurant, array $config): array
    {
        $provider = $restaurant->getAttribute('whatsapp_provider');

        if (! is_string($provider) || trim($provider) === '') {
            $provider = is_string($config['provider'] ?? null) && trim($config['provider']) !== ''
                ? $config['provider']
                : (is_string($config['__restaurant_provider'] ?? null) ? $config['__restaurant_provider'] : $this->envString('WHATSAPP_PROVIDER', self::PROVIDER_EVOLUTION));
        }

        $primary = $this->normalizeProvider((string) $provider);
        $chain = [$primary];

        $fallback = $config['fallback'] ?? $config['fallback_provider'] ?? $config['fallback_driver'] ?? $this->envString('WHATSAPP_FALLBACK', null);
        $fallbackDrivers = $config['fallback_drivers'] ?? $config['fallback_chain'] ?? null;
        $noFallback = $config['no_fallback'] ?? $config['disable_fallback'] ?? false;

        $fallbackDisabled = $fallback === false
            || $noFallback === true
            || (is_string($fallback) && in_array(strtolower(trim($fallback)), ['false', '0', 'no', 'off'], true))
            || (is_string($noFallback) && in_array(strtolower(trim($noFallback)), ['true', '1', 'yes', 'on'], true));

        if (! $fallbackDisabled) {
            $names = [];

            if (is_string($fallback) && trim($fallback) !== '' && ! in_array(strtolower(trim($fallback)), ['true', '1', 'yes', 'on'], true)) {
                $names[] = $fallback;
            }

            if (is_array($fallbackDrivers)) {
                foreach ($fallbackDrivers as $name) {
                    if (is_string($name) && trim($name) !== '') {
                        $names[] = $name;
                    }
                }
            } elseif (is_string($fallbackDrivers) && trim($fallbackDrivers) !== '') {
                foreach (preg_split('/[,|]/', $fallbackDrivers) ?: [] as $name) {
                    if (trim($name) !== '') {
                        $names[] = trim($name);
                    }
                }
            }

            foreach ($names as $name) {
                $normalized = $this->normalizeProvider((string) $name);

                if (! in_array($normalized, $chain, true)) {
                    $chain[] = $normalized;
                }
            }
        }

        return $chain;
    }

    private function globalConfig(): array
    {
        $global = [];

        if (function_exists('config')) {
            $value = config('services.whatsapp', []);
            $global = is_array($value) ? $value : [];
        }

        $env = [
            'provider' => $this->envString('WHATSAPP_PROVIDER', null),
            'default_country_code' => $this->envString('WHATSAPP_DEFAULT_COUNTRY_CODE', null),
            'fallback' => $this->envString('WHATSAPP_FALLBACK', null),
            'timeout' => $this->envString('WHATSAPP_TIMEOUT', null),
            'api_base_url' => $this->envString('WHATSAPP_CLOUD_API_BASE_URL', null),
        ];

        $global = array_merge($global, array_filter($env, static fn ($v) => $v !== null && $v !== ''));

        return $global;
    }

    private function decodeConfigString(string $raw): array
    {
        $raw = trim($raw);

        if ($raw === '') {
            return [];
        }

        $candidates = [];
        $working = $raw;

        foreach (self::DECRYPT_PREFIXES as $prefix) {
            if (str_starts_with($working, $prefix)) {
                $working = substr($working, strlen($prefix));
            }
        }

        try {
            $decrypted = Crypt::decryptString($working);

            if (is_string($decrypted)) {
                $candidates[] = $decrypted;
            }
        } catch (\Throwable $e) {
        }

        try {
            $decrypted = Crypt::decryptString($raw);

            if (is_string($decrypted)) {
                $candidates[] = $decrypted;
            }
        } catch (\Throwable $e) {
        }

        $candidates[] = $raw;

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $decoded = json_decode($candidate, true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    private function decryptConfigArray(array $config): array
    {
        foreach ($config as $key => $value) {
            if (is_array($value)) {
                $config[$key] = $this->decryptConfigArray($value);

                continue;
            }

            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $config[$key] = $this->decryptSensitiveValue($value);
            }
        }

        return $config;
    }

    private function decryptSensitiveValue(mixed $value): mixed
    {
        if (! is_string($value) || trim($value) === '') {
            return $value;
        }

        $original = $value;
        $candidate = $value;

        foreach (self::DECRYPT_PREFIXES as $prefix) {
            if (str_starts_with($candidate, $prefix)) {
                $candidate = substr($candidate, strlen($prefix));
            }
        }

        foreach (array_unique([$candidate, $original]) as $attempt) {
            try {
                return Crypt::decryptString($attempt);
            } catch (\Throwable $e) {
            }
        }

        return $value;
    }

    private function finalResult(bool $success, ?string $driver, array $context, array $chain, array $attempts, ?string $errorCode, ?string $error, array $extra = []): array
    {
        return array_merge([
            'success' => $success,
            'delivered' => false,
            'driver' => $driver,
            'provider' => $driver,
            'status' => $success ? 'sent' : 'failed',
            'fallback_used' => false,
            'fallback' => false,
            'primary_driver' => $chain[0] ?? null,
            'chain' => $chain,
            'attempts' => $attempts,
            'message_id' => null,
            'wa_me_link' => null,
            'error_code' => $errorCode,
            'error' => $error,
            'context' => $context,
        ], $extra);
    }

    private function envString(string $key, ?string $default): ?string
    {
        $value = getenv($key);

        if ($value === false || $value === null || $value === '') {
            $value = function_exists('env') ? env($key, $default) : $default;
        }

        if ($value === null) {
            return $default;
        }

        return is_scalar($value) ? (string) $value : $default;
    }
}
