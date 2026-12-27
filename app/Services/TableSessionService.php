<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderRound;
use App\Models\OrderRoundItem;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\TableSession;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TableSessionService
{
    public const ORIGINS = ['qr', 'nfc', 'direct'];

    public function __construct(
        private OrderCreationService $orders,
        private PaymentProofService $paymentProofs,
    ) {}

    public function normalizeOrigin(?string $origin): string
    {
        $origin = strtolower(trim((string) $origin));

        return in_array($origin, self::ORIGINS, true) ? $origin : 'direct';
    }

    public function openOrJoin(RestaurantTable $table, string $origin = 'direct'): TableSession
    {
        $origin = $this->normalizeOrigin($origin);

        return DB::transaction(function () use ($table, $origin): TableSession {
            RestaurantTable::query()->whereKey($table->id)->lockForUpdate()->first();

            return $this->openOrJoinLocked($table, $origin);
        });
    }

    private function openOrJoinLocked(RestaurantTable $table, string $origin, ?string $sessionToken = null): TableSession
    {
        $query = TableSession::query()
            ->where('restaurant_id', $table->restaurant_id)
            ->where('restaurant_table_id', $table->id)
            ->where('status', TableSession::STATUS_OPEN);

        if ($sessionToken !== null && trim($sessionToken) !== '') {
            $matched = (clone $query)->where('token', trim($sessionToken))->lockForUpdate()->first();

            if ($matched instanceof TableSession) {
                $matched->update(['last_activity_at' => now()]);

                return $matched;
            }
        }

        $session = $query->latest('id')->lockForUpdate()->first();

        if ($session instanceof TableSession) {
            $session->update(['last_activity_at' => now()]);

            return $session;
        }

        return TableSession::query()->create([
            'restaurant_id' => $table->restaurant_id,
            'restaurant_table_id' => $table->id,
            'token' => (string) Str::uuid(),
            'status' => TableSession::STATUS_OPEN,
            'origin' => $origin,
            'opened_at' => now(),
            'last_activity_at' => now(),
        ]);
    }

    public function findRoundByKey(string $idempotencyKey): ?OrderRound
    {
        $idempotencyKey = trim($idempotencyKey);

        if ($idempotencyKey === '') {
            return null;
        }

        return OrderRound::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    /**
     * Crea una ronda incremental (comanda) y su pedido asociado dentro de una
     * única transacción. Cada envío conserva sus propios ítems y nunca reimprime
     * ni sobrescribe rondas anteriores de la mesa.
     *
     * @return array{round: OrderRound, order: Order, created: bool}
     */
    public function submitRound(RestaurantTable $table, array $data, string $idempotencyKey, array $options = []): array
    {
        $idempotencyKey = trim($idempotencyKey);

        if ($idempotencyKey === '') {
            throw ValidationException::withMessages([
                'idempotency_key' => 'No se pudo registrar la comanda de forma segura. Recarga la página e inténtalo de nuevo.',
            ]);
        }

        $existing = $this->findRoundByKey($idempotencyKey);

        if ($existing instanceof OrderRound) {
            if ((int) $existing->restaurant_table_id !== (int) $table->id) {
                throw ValidationException::withMessages([
                    'idempotency_key' => 'La clave de envío ya fue utilizada en otra mesa. Recarga la página e inténtalo de nuevo.',
                ]);
            }

            return $this->resultForExisting($existing);
        }

        $origin = $this->normalizeOrigin($options['origin'] ?? ($data['origin'] ?? 'direct'));
        $dinerAlias = trim((string) ($options['diner_alias'] ?? ($data['diner_alias'] ?? '')));
        $guestToken = trim((string) ($options['guest_token'] ?? ($data['guest_token'] ?? '')));
        $sessionToken = trim((string) ($options['session_token'] ?? ($data['session_token'] ?? '')));
        $confirmedBy = isset($options['confirmed_by']) && (int) $options['confirmed_by'] > 0
            ? (int) $options['confirmed_by']
            : null;

        try {
            $result = DB::transaction(function () use ($table, $data, $idempotencyKey, $origin, $dinerAlias, $guestToken, $sessionToken, $confirmedBy): array {
                $freshTable = RestaurantTable::query()
                    ->with('restaurant')
                    ->whereKey($table->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $restaurant = $freshTable->restaurant;

                if (! $restaurant instanceof Restaurant) {
                    throw ValidationException::withMessages([
                        'restaurant' => 'La mesa no pertenece a un restaurante válido.',
                    ]);
                }

                $lockedExisting = OrderRound::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($lockedExisting instanceof OrderRound) {
                    if ((int) $lockedExisting->restaurant_table_id !== (int) $freshTable->id) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => 'La clave de envío ya fue utilizada en otra mesa. Recarga la página e inténtalo de nuevo.',
                        ]);
                    }

                    return $this->resultForExisting($lockedExisting);
                }

                $session = $this->openOrJoinLocked($freshTable, $origin, $sessionToken !== '' ? $sessionToken : null);

                $roundNumber = ((int) OrderRound::query()
                    ->where('table_session_id', $session->id)
                    ->max('round_number')) + 1;

                $orderData = [
                    'items' => $data['items'] ?? [],
                    'notes' => $data['notes'] ?? null,
                    'payment_method' => $data['payment_method'] ?? null,
                    'cash_amount' => $data['cash_amount'] ?? null,
                    'payment_proof_path' => $data['payment_proof_path'] ?? null,
                    'payment_proof_name' => $data['payment_proof_name'] ?? null,
                    'customer_phone' => $data['customer_phone'] ?? null,
                ];

                $orderKey = 'round:'.$session->id.':'.substr($idempotencyKey, 0, 80);

                $order = $this->orders->createDineIn($restaurant, $freshTable, $orderData, [
                    'idempotency_key' => $orderKey,
                    'source' => 'web',
                    'notify_push' => false,
                    'note' => 'Comanda de mesa '.$freshTable->name.' · Ronda #'.$roundNumber,
                    'customer_name' => $dinerAlias !== '' ? $dinerAlias : null,
                ]);

                $requiresConfirmation = $restaurant->requiresOrderConfirmation();

                $round = OrderRound::query()->create([
                    'restaurant_id' => $restaurant->id,
                    'restaurant_table_id' => $freshTable->id,
                    'table_session_id' => $session->id,
                    'order_id' => $order->id,
                    'round_number' => $roundNumber,
                    'status' => OrderRound::STATUS_PENDING,
                    'origin' => $origin,
                    'diner_alias' => $dinerAlias !== '' ? $dinerAlias : null,
                    'guest_token' => $guestToken !== '' ? $guestToken : null,
                    'idempotency_key' => $idempotencyKey,
                    'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                    'subtotal' => $order->subtotal,
                    'discount_total' => $order->discount_total,
                    'total' => $order->total,
                    'requires_confirmation' => $requiresConfirmation,
                    'confirmed_at' => (! $requiresConfirmation || $confirmedBy !== null) ? now() : null,
                    'confirmed_by' => $confirmedBy,
                ]);

                $order->loadMissing('items');

                foreach ($order->items as $item) {
                    OrderRoundItem::query()->create([
                        'order_round_id' => $round->id,
                        'order_item_id' => $item->id,
                        'product_id' => $item->product_id,
                        'combo_id' => $item->combo_id,
                        'item_type' => $item->item_type ?: ($item->combo_id ? 'combo' : 'product'),
                        'product_name' => $item->product_name,
                        'quantity' => $item->quantity,
                        'unit_price' => $item->unit_price,
                        'subtotal' => $item->subtotal,
                        'discount_total' => $item->discount_total,
                        'notes' => $item->notes,
                        'modifiers' => null,
                        'metadata' => $item->metadata,
                    ]);
                }

                $session->update(['last_activity_at' => now()]);

                $round->load(['items', 'order.items', 'table', 'session']);
                $order->loadMissing(['items', 'table', 'restaurant', 'zone']);

                return [
                    'round' => $round,
                    'order' => $order,
                    'created' => true,
                ];
            });

            if (($result['created'] ?? false) && isset($result['round']) && $result['round'] instanceof OrderRound) {
                try {
                    app(PushNotificationService::class)->notifyRoundCreated($result['round']);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            return $result;
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                $existing = $this->findRoundByKey($idempotencyKey);

                if ($existing instanceof OrderRound && (int) $existing->restaurant_table_id === (int) $table->id) {
                    $this->paymentProofs->delete($data['payment_proof_path'] ?? null);

                    return $this->resultForExisting($existing);
                }
            }

            throw $e;
        }
    }

    private function resultForExisting(OrderRound $round): array
    {
        $round->load(['items', 'order.items', 'table', 'session']);
        $order = $round->order;

        if ($order instanceof Order) {
            $order->loadMissing(['items', 'table', 'restaurant', 'zone']);
        }

        return [
            'round' => $round,
            'order' => $order,
            'created' => false,
        ];
    }

    private function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        $message = strtolower($e->getMessage());

        return $sqlState === '23000'
            || $driverCode === 1062
            || str_contains($message, 'unique')
            || str_contains($message, 'duplicate');
    }

    public function activeRounds(TableSession $session)
    {
        return OrderRound::query()
            ->with(['items', 'table', 'order'])
            ->where('table_session_id', $session->id)
            ->whereIn('status', OrderRound::ACTIVE_STATUSES)
            ->orderBy('round_number')
            ->get();
    }

    /**
     * Cuenta consolidada de la sesión: todas las rondas no canceladas con sus
     * ítems y el total acumulado para el cierre de mesa.
     *
     * @return array{session: TableSession, rounds: \Illuminate\Support\Collection, rounds_count: int, active_rounds_count: int, subtotal: float, discount_total: float, total: float}
     */
    public function accountForSession(TableSession $session): array
    {
        $rounds = OrderRound::query()
            ->with(['items', 'table', 'session'])
            ->where('table_session_id', $session->id)
            ->where('status', '!=', OrderRound::STATUS_CANCELLED)
            ->orderBy('round_number')
            ->get();

        return [
            'session' => $session,
            'rounds' => $rounds,
            'rounds_count' => $rounds->count(),
            'active_rounds_count' => $rounds->whereIn('status', OrderRound::ACTIVE_STATUSES)->count(),
            'subtotal' => round((float) $rounds->sum('subtotal'), 2),
            'discount_total' => round((float) $rounds->sum('discount_total'), 2),
            'total' => round((float) $rounds->sum('total'), 2),
        ];
    }

    public function accountForTable(RestaurantTable $table): array
    {
        $session = $this->openOrJoin($table, 'direct');

        return $this->accountForSession($session);
    }

    public function currentSessionForTable(RestaurantTable $table): TableSession
    {
        return $this->openOrJoin($table, 'direct');
    }
}
