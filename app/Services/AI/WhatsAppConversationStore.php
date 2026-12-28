<?php

namespace App\Services\AI;

use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Persistencia de la conversación de WhatsApp y del borrador de pedido.
 *
 * Usa caché con TTL de varias horas para que el cliente pueda salir del chat y
 * retomar el pedido más tarde sin perder los datos ya capturados.
 */
class WhatsAppConversationStore
{
    private const DEFAULT_TTL_MINUTES = 360;

    private const MAX_TURNS = 24;

    private const HUMAN_TAKEOVER_SECONDS = 300;

    private const BOT_MESSAGE_TTL_SECONDS = 600;

    public function get(int $restaurantId, string $recipient): array
    {
        $cached = Cache::get($this->key($restaurantId, $recipient));

        if (! is_array($cached)) {
            return $this->emptyState();
        }

        return $this->normalizeState($cached);
    }

    public function put(int $restaurantId, string $recipient, array $state): void
    {
        $state = $this->normalizeState($state);
        $state['updated_at'] = now()->toIso8601String();

        Cache::put($this->key($restaurantId, $recipient), $state, $this->ttl());
    }

    public function appendTurn(int $restaurantId, string $recipient, string $role, string $content): array
    {
        $state = $this->get($restaurantId, $recipient);
        $state['turns'][] = [
            'role' => $role === 'assistant' ? 'assistant' : 'user',
            'content' => $content,
            'at' => now()->toIso8601String(),
        ];

        $state['turns'] = array_slice($state['turns'], -self::MAX_TURNS);
        $this->put($restaurantId, $recipient, $state);

        return $state;
    }

    public function forget(int $restaurantId, string $recipient): void
    {
        Cache::forget($this->key($restaurantId, $recipient));
        Cache::forget($this->takeoverKey($restaurantId, $recipient));
    }

    public function markHumanTakeover(int $restaurantId, string $recipient, ?int $seconds = null): string
    {
        $seconds = max(1, $seconds ?? self::HUMAN_TAKEOVER_SECONDS);
        $until = now()->addSeconds($seconds);

        Cache::put($this->takeoverKey($restaurantId, $recipient), $until->toIso8601String(), $seconds);

        return $until->toIso8601String();
    }

    public function humanTakeoverUntil(int $restaurantId, string $recipient): ?Carbon
    {
        $value = Cache::get($this->takeoverKey($restaurantId, $recipient));

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function inHumanTakeover(int $restaurantId, string $recipient): bool
    {
        $until = $this->humanTakeoverUntil($restaurantId, $recipient);

        if ($until !== null && $until->isFuture()) {
            return true;
        }

        $state = $this->get($restaurantId, $recipient);
        $phone = $this->conversationPhone($state);

        if ($phone === '') {
            return false;
        }

        foreach ($this->phoneAliases($phone) as $alias) {
            $until = $this->humanTakeoverUntil($restaurantId, $alias);

            if ($until !== null && $until->isFuture()) {
                return true;
            }
        }

        return false;
    }

    public function clearHumanTakeover(int $restaurantId, string $recipient): void
    {
        Cache::forget($this->takeoverKey($restaurantId, $recipient));
    }

    private function conversationPhone(array $state): string
    {
        $draft = is_array($state['draft'] ?? null) ? $state['draft'] : [];
        $lastOrder = is_array($draft['last_order'] ?? null) ? $draft['last_order'] : [];
        $phone = (string) ($lastOrder['customer_phone'] ?? $draft['customer_phone'] ?? '');

        if (trim($phone) === '' && isset($lastOrder['id'])) {
            $phone = (string) Order::query()
                ->whereKey((int) $lastOrder['id'])
                ->value('customer_phone');
        }

        return preg_replace('/\D+/', '', $phone) ?? '';
    }

    /**
     * @return array<int, string>
     */
    private function phoneAliases(string $phone): array
    {
        $aliases = [$phone];

        if (strlen($phone) > 10) {
            $aliases[] = substr($phone, -10);
        }

        return array_values(array_unique(array_filter($aliases)));
    }

    public function markBotMessage(int $restaurantId, ?string $messageId): void
    {
        $messageId = trim((string) $messageId);

        if ($messageId === '') {
            return;
        }

        Cache::put($this->botMessageKey($restaurantId, $messageId), true, self::BOT_MESSAGE_TTL_SECONDS);
    }

    public function isBotMessage(int $restaurantId, ?string $messageId): bool
    {
        $messageId = trim((string) $messageId);

        if ($messageId === '') {
            return false;
        }

        return (bool) Cache::get($this->botMessageKey($restaurantId, $messageId), false);
    }

    public function ttl(): int
    {
        $minutes = (int) config('services.ai.conversation_ttl_minutes', self::DEFAULT_TTL_MINUTES);
        $minutes = max(60, $minutes);

        return $minutes * 60;
    }

    public function emptyState(): array
    {
        return [
            'turns' => [],
            'draft' => $this->emptyDraft(),
            'updated_at' => null,
        ];
    }

    public function emptyDraft(): array
    {
        return [
            'status' => 'idle',
            'order_type' => null,
            'items' => [],
            'zone_id' => null,
            'customer_name' => null,
            'customer_phone' => null,
            'customer_address' => null,
            'awaiting_name' => false,
            'customer_name_auto' => false,
            'customer_phone_auto' => false,
            'customer_phone_is_whatsapp' => false,
            'customer_address_auto' => false,
            'recipient_is_other' => false,
            'confirmation_required' => false,
            'confirmation_choice_required' => false,
            'delivery_latitude' => null,
            'delivery_longitude' => null,
            'delivery_reference' => null,
            'payment_method' => null,
            'payment_reference' => null,
            'payment_proof_requested' => false,
            'payment_proof' => null,
            'cash_change' => null,
            'cash_requested' => false,
            'notes' => null,
            'needs_review' => false,
            'needs_human' => false,
            'review_reason' => null,
            'review_customer_message' => null,
            'pending_clarification' => null,
            'clarification_attempts' => 0,
            'pending_item_confirmation' => null,
            'subtotal' => 0.0,
            'discount_total' => 0.0,
            'promotion_id' => null,
            'promotion_label' => null,
            'promotion_hint' => null,
            'delivery_fee' => 0.0,
            'total' => 0.0,
            'idempotency_key' => null,
            'last_order' => null,
            'last_item_change' => null,
            'last_error' => null,
        ];
    }

    private function normalizeState(array $state): array
    {
        $empty = $this->emptyState();

        $turns = is_array($state['turns'] ?? null) ? $state['turns'] : [];
        $turns = array_values(array_filter($turns, fn ($turn) => is_array($turn) && isset($turn['content'])));
        $turns = array_slice($turns, -self::MAX_TURNS);

        $draft = is_array($state['draft'] ?? null) ? $state['draft'] : [];
        $draft = array_merge($empty['draft'], $draft);

        if (! is_array($draft['items'])) {
            $draft['items'] = [];
        }

        $draft['items'] = array_values(array_filter(
            $draft['items'],
            fn ($item) => is_array($item)
                && ((isset($item['product_id']) && $item['product_id'] !== null)
                    || (isset($item['combo_id']) && $item['combo_id'] !== null)),
        ));

        return [
            'turns' => $turns,
            'draft' => $draft,
            'updated_at' => $state['updated_at'] ?? null,
        ];
    }

    private function key(int $restaurantId, string $recipient): string
    {
        $normalized = strtolower(trim($recipient));

        return 'whatsapp-ai-conversation:'.$restaurantId.':'.sha1($normalized);
    }

    private function takeoverKey(int $restaurantId, string $recipient): string
    {
        $normalized = strtolower(trim($recipient));

        return 'whatsapp-ai-human-takeover:'.$restaurantId.':'.sha1($normalized);
    }

    private function botMessageKey(int $restaurantId, string $messageId): string
    {
        return 'whatsapp-ai-bot-message:'.$restaurantId.':'.sha1(trim($messageId));
    }
}
