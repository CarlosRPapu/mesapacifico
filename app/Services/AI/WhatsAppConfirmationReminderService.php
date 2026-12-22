<?php

namespace App\Services\AI;

use App\Jobs\SendWhatsAppConfirmationReminder;
use App\Models\Restaurant;
use App\Models\WhatsAppConfirmationReminder;
use App\Services\WhatsAppNotificationService;
use Illuminate\Support\Facades\Log;

/**
 * Gestiona el aviso que se envía 30 segundos después del resumen de pedido si
 * el cliente todavía no confirma con *SÍ*, para evitar que piense que el pedido
 * ya quedó registrado.
 */
class WhatsAppConfirmationReminderService
{
    public const DEFAULT_DELAY_SECONDS = 30;

    public function __construct(
        private WhatsAppConversationStore $store,
        private WhatsAppNotificationService $whatsapp,
    ) {}

    public function scheduleIfAwaitingConfirmation(Restaurant $restaurant, string $recipient, int $delaySeconds = self::DEFAULT_DELAY_SECONDS): ?WhatsAppConfirmationReminder
    {
        $recipient = trim($recipient);

        if ($recipient === '') {
            return null;
        }

        $state = $this->store->get((int) $restaurant->id, $recipient);
        $draft = is_array($state['draft'] ?? null) ? $state['draft'] : [];

        if (! $this->isAwaitingConfirmation($draft)) {
            return null;
        }

        $fingerprint = $this->fingerprint($draft);
        $remindAt = now()->addSeconds(max(1, $delaySeconds));
        $existing = WhatsAppConfirmationReminder::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('recipient', $recipient)
            ->first();

        if ($existing instanceof WhatsAppConfirmationReminder) {
            if ($existing->fingerprint === $fingerprint && in_array($existing->status, ['pending', 'sent', 'processing'], true)) {
                return $existing;
            }

            $existing->forceFill([
                'fingerprint' => $fingerprint,
                'remind_at' => $remindAt,
                'status' => 'pending',
                'attempts' => 0,
                'sent_at' => null,
                'last_error' => null,
            ])->save();

            $reminder = $existing;
        } else {
            $reminder = WhatsAppConfirmationReminder::query()->create([
                'restaurant_id' => $restaurant->id,
                'recipient' => $recipient,
                'fingerprint' => $fingerprint,
                'remind_at' => $remindAt,
                'status' => 'pending',
                'attempts' => 0,
                'sent_at' => null,
                'last_error' => null,
            ]);
        }

        $backgroundLaunched = $this->launchBackgroundProcessor($reminder);

        try {
            SendWhatsAppConfirmationReminder::dispatch((int) $reminder->id)->delay($reminder->remind_at);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp: no se pudo encolar el recordatorio de confirmación; queda a cargo del scheduler.', [
                'restaurant_id' => $restaurant->id,
                'reminder_id' => $reminder->id,
                'error' => $e->getMessage(),
            ]);
        }

        if (! $backgroundLaunched) {
            $this->scheduleAfterResponseProcessing($reminder);
        }

        return $reminder;
    }

    /** @var array<int, resource> */
    private array $backgroundProcesses = [];

    private function launchBackgroundProcessor(WhatsAppConfirmationReminder $reminder): bool
    {
        if (app()->runningUnitTests()
            || ! function_exists('proc_open')
            || ! (bool) config('services.whatsapp.reminder_background', true)) {
            return false;
        }

        $php = $this->phpBinary();
        $artisan = base_path('artisan');

        if ($php === '' || ! is_file($artisan)) {
            return false;
        }

        $nullDevice = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $logPath = storage_path('logs/whatsapp-reminders-background.log');
        $descriptors = [
            0 => ['file', $nullDevice, 'r'],
            1 => ['file', $logPath, 'a'],
            2 => ['file', $logPath, 'a'],
        ];

        $command = [
            $php,
            $artisan,
            'whatsapp:send-confirmation-reminders',
            '--reminder='.(int) $reminder->id,
            '--wait',
        ];

        try {
            $process = @proc_open($command, $descriptors, $pipes, base_path(), null, ['bypass_shell' => true]);

            if (! is_resource($process)) {
                return false;
            }

            $this->backgroundProcesses[] = $process;

            return true;
        } catch (\Throwable $e) {
            Log::warning('WhatsApp: no se pudo lanzar el proceso del recordatorio de confirmación.', [
                'reminder_id' => $reminder->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function scheduleAfterResponseProcessing(WhatsAppConfirmationReminder $reminder): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $reminderId = (int) $reminder->id;
        $remindAtMs = $reminder->remind_at?->getTimestampMs() ?? now()->getTimestampMs();

        app()->terminating(function () use ($reminderId, $remindAtMs): void {
            @set_time_limit(120);
            @ignore_user_abort(true);

            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                @litespeed_finish_request();
            }

            $targetMs = min($remindAtMs, now()->addSeconds(120)->getTimestampMs());

            while (($remainingMs = $targetMs - now()->getTimestampMs()) > 0) {
                usleep((int) min($remainingMs, 1000) * 1000);
            }

            $this->processReminder($reminderId);
        });
    }

    private function phpBinary(): string
    {
        $configured = trim((string) config('services.whatsapp.reminder_php_binary', ''));

        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }

        $binary = PHP_BINARY;
        $basename = strtolower(basename($binary));

        if ($binary !== '' && is_file($binary)) {
            if (in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
                return $binary;
            }

            if (str_contains($basename, 'php')
                && ! str_contains($basename, 'fpm')
                && ! str_contains($basename, 'cgi')) {
                return $binary;
            }
        }

        $candidates = [
            PHP_BINDIR.DIRECTORY_SEPARATOR.'php',
            PHP_BINDIR.DIRECTORY_SEPARATOR.'php'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
            '/usr/local/bin/php',
            '/usr/bin/php',
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return 'php';
    }

    public function cancel(int|Restaurant $restaurant, string $recipient): void
    {
        $restaurantId = $restaurant instanceof Restaurant ? (int) $restaurant->id : $restaurant;
        $recipient = trim($recipient);

        if ($recipient === '') {
            return;
        }

        WhatsAppConfirmationReminder::query()
            ->where('restaurant_id', $restaurantId)
            ->where('recipient', $recipient)
            ->where('status', 'pending')
            ->update([
                'status' => 'cancelled',
                'updated_at' => now(),
            ]);
    }

    /**
     * @return array{processed: int, sent: int, cancelled: int, failed: int}
     */
    public function processDue(int $limit = 50): array
    {
        $counts = [
            'processed' => 0,
            'sent' => 0,
            'cancelled' => 0,
            'failed' => 0,
        ];

        $due = WhatsAppConfirmationReminder::query()
            ->where('status', 'pending')
            ->where('remind_at', '<=', now())
            ->orderBy('remind_at')
            ->limit(max(1, $limit))
            ->get();

        foreach ($due as $reminder) {
            $outcome = $this->processReminder((int) $reminder->id);

            if ($outcome === null) {
                continue;
            }

            $counts['processed']++;

            if (isset($counts[$outcome])) {
                $counts[$outcome]++;
            }
        }

        return $counts;
    }

    /**
     * Procesa un recordatorio concreto reclamándolo de forma atómica para que
     * el scheduler y la cola no lo envíen dos veces.
     *
     * @return 'sent'|'cancelled'|'failed'|null
     */
    public function processReminder(int $reminderId): ?string
    {
        $reminder = WhatsAppConfirmationReminder::query()->find($reminderId);

        if (! $reminder instanceof WhatsAppConfirmationReminder || $reminder->status !== 'pending') {
            return null;
        }

        if ($reminder->remind_at !== null && $reminder->remind_at->isFuture()) {
            return null;
        }

        $claimed = WhatsAppConfirmationReminder::query()
            ->whereKey($reminder->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'processing',
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            return null;
        }

        $reminder->refresh();
        $restaurant = Restaurant::query()->find($reminder->restaurant_id);

        if (! $restaurant instanceof Restaurant
            || ! $restaurant->whatsappBotEnabled()
            || ! $restaurant->isServiceActive()) {
            $this->mark($reminder, 'cancelled');

            return 'cancelled';
        }

        if ($this->store->inHumanTakeover($restaurant->id, $reminder->recipient)) {
            $this->mark($reminder, 'cancelled');

            return 'cancelled';
        }

        $state = $this->store->get((int) $restaurant->id, $reminder->recipient);
        $draft = is_array($state['draft'] ?? null) ? $state['draft'] : [];

        if (! $this->isAwaitingConfirmation($draft) || $this->fingerprint($draft) !== $reminder->fingerprint) {
            $this->mark($reminder, 'cancelled');

            return 'cancelled';
        }

        $message = $this->reminderText($draft);
        $result = $this->whatsapp->send($restaurant, $reminder->recipient, $message, [
            'event' => 'whatsapp_confirmation_reminder',
            'restaurant_id' => $restaurant->id,
            'channel' => 'whatsapp',
            'source' => 'whatsapp_ai_confirmation_reminder',
        ]);

        $delivered = (bool) ($result['success'] ?? false) && empty($result['requires_manual_action']);

        if ($delivered) {
            $reminder->forceFill([
                'status' => 'sent',
                'sent_at' => now(),
                'attempts' => (int) $reminder->attempts + 1,
                'last_error' => null,
            ])->save();

            $this->store->appendTurn((int) $restaurant->id, $reminder->recipient, 'assistant', $message);

            return 'sent';
        }

        $error = (string) ($result['error'] ?? 'No se pudo enviar el recordatorio.');
        $reminder->forceFill([
            'status' => 'failed',
            'attempts' => (int) $reminder->attempts + 1,
            'last_error' => mb_substr($error, 0, 500),
        ])->save();

        Log::warning('WhatsApp: no se pudo enviar el recordatorio de confirmación.', [
            'restaurant_id' => $restaurant->id,
            'recipient' => $reminder->recipient,
            'error' => $error,
        ]);

        return 'failed';
    }

    public function isAwaitingConfirmation(array $draft): bool
    {
        if (($draft['status'] ?? null) !== 'awaiting_confirmation') {
            return false;
        }

        if (empty($draft['confirmation_required'])) {
            return false;
        }

        if (! empty($draft['last_order'])) {
            return false;
        }

        if (($draft['items'] ?? []) === []) {
            return false;
        }

        if (! empty($draft['needs_human']) || ! empty($draft['needs_review'])) {
            return false;
        }

        if (! empty($draft['pending_clarification']) || ! empty($draft['pending_item_confirmation'])) {
            return false;
        }

        $method = strtolower(trim((string) ($draft['payment_method'] ?? '')));
        $proofsEnabled = ($draft['payment_proofs_enabled'] ?? true) !== false;

        if ($proofsEnabled && in_array($method, ['transferencia', 'billetera', 'nequi', 'daviplata', 'bre_b'], true)) {
            return false;
        }

        return true;
    }

    public function fingerprint(array $draft): string
    {
        $items = [];

        foreach (is_array($draft['items'] ?? null) ? $draft['items'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $items[] = [
                'product_id' => $item['product_id'] ?? null,
                'combo_id' => $item['combo_id'] ?? null,
                'name' => $item['name'] ?? null,
                'quantity' => (int) ($item['quantity'] ?? 0),
                'subtotal' => round((float) ($item['subtotal'] ?? 0), 2),
            ];
        }

        $data = [
            'order_type' => $draft['order_type'] ?? null,
            'items' => $items,
            'subtotal' => round((float) ($draft['subtotal'] ?? 0), 2),
            'discount_total' => round((float) ($draft['discount_total'] ?? 0), 2),
            'delivery_fee' => round((float) ($draft['delivery_fee'] ?? 0), 2),
            'total' => round((float) ($draft['total'] ?? 0), 2),
            'zone_id' => $draft['zone_id'] ?? null,
            'customer_name' => (string) ($draft['customer_name'] ?? ''),
            'customer_phone' => (string) ($draft['customer_phone'] ?? ''),
            'customer_address' => (string) ($draft['customer_address'] ?? ''),
            'payment_method' => $draft['payment_method'] ?? null,
            'notes' => (string) ($draft['notes'] ?? ''),
            'delivery_latitude' => $draft['delivery_latitude'] ?? null,
            'delivery_longitude' => $draft['delivery_longitude'] ?? null,
        ];

        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    private function reminderText(array $draft): string
    {
        $blocks = [
            '*⏰ TU PEDIDO AÚN NO ESTÁ CONFIRMADO*',
            '────────────',
            "Todavía no recibimos tu *SÍ*, así que tu pedido sigue en pausa y aún no entra a cocina.\n\n*📋 Resumen rápido*",
        ];

        $productLines = [];

        foreach (is_array($draft['items'] ?? null) ? $draft['items'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $productLines[] = '• '.(int) ($item['quantity'] ?? 0)
                .' x '.(string) ($item['name'] ?? '')
                .' — $'.number_format((float) ($item['subtotal'] ?? 0), 0, ',', '.');
        }

        if ($productLines !== []) {
            $blocks[] = implode("\n", $productLines);
        }

        $blocks[] = '*Total: $'.number_format((float) ($draft['total'] ?? 0), 0, ',', '.').'*';
        $blocks[] = "👉 Responde *SÍ* para confirmar tu pedido.\nSi quieres cambiar algo, responde *NO* o escríbeme el cambio.";

        return implode("\n\n", $blocks);
    }

    private function mark(WhatsAppConfirmationReminder $reminder, string $status): void
    {
        $reminder->forceFill([
            'status' => $status,
            'updated_at' => now(),
        ])->save();
    }
}
