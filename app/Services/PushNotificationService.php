<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderRound;
use App\Models\PushSubscription;
use App\Models\Restaurant;
use App\Models\User;
use App\Notifications\BusinessPushNotification;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PushNotificationService
{
    private const DEDUPE_SECONDS = 30;

    public function __construct(private PushDeliveryRecorder $recorder) {}

    public function isConfigured(): bool
    {
        return filled(config('webpush.vapid.public_key'))
            && filled(config('webpush.vapid.private_key'));
    }

    /**
     * @return array<string, mixed>
     */
    public function statusFor(User $user): array
    {
        /** @var Collection<int, PushSubscription> $subscriptions */
        $subscriptions = PushSubscription::query()
            ->forUser($user)
            ->orderByDesc('id')
            ->get();

        $lastSuccess = $subscriptions
            ->map(fn (PushSubscription $subscription) => $subscription->last_success_at)
            ->filter()
            ->sortByDesc(fn ($date) => $date->getTimestamp())
            ->first();

        $lastFailure = $subscriptions
            ->map(fn (PushSubscription $subscription) => $subscription->last_failure_at)
            ->filter()
            ->sortByDesc(fn ($date) => $date->getTimestamp())
            ->first();

        $lastError = $subscriptions
            ->first(fn (PushSubscription $subscription) => filled($subscription->last_error))
            ?->last_error;

        return [
            'configured' => $this->isConfigured(),
            'publicKey' => $this->isConfigured() ? (string) config('webpush.vapid.public_key') : null,
            'subscriptionCount' => $subscriptions->count(),
            'hasSubscription' => $subscriptions->isNotEmpty(),
            'subscriptions' => $subscriptions->map(fn (PushSubscription $subscription): array => [
                'id' => $subscription->id,
                'endpoint' => $subscription->endpoint,
                'role' => $subscription->role,
                'tenant_id' => $subscription->tenant_id,
                'created_at' => $subscription->created_at?->toIso8601String(),
                'last_success_at' => $subscription->last_success_at?->toIso8601String(),
                'last_failure_at' => $subscription->last_failure_at?->toIso8601String(),
                'last_error' => $subscription->last_error,
                'active' => $this->isActive($subscription),
            ])->values()->all(),
            'last_success_at' => $lastSuccess?->toIso8601String(),
            'last_failure_at' => $lastFailure?->toIso8601String(),
            'last_error' => $lastError,
        ];
    }

    public function notifyOrderCreated(Order $order): void
    {
        $this->runAfterCommit(function () use ($order): void {
            try {
                $restaurant = $order->restaurant ?? Restaurant::query()->find($order->restaurant_id);

                if (! $restaurant instanceof Restaurant) {
                    return;
                }

                $tableName = $order->table?->name;
                $title = $tableName ? 'Nuevo pedido · '.$tableName : 'Nuevo pedido a domicilio';
                $body = $order->order_number.' · $'.number_format((float) $order->total, 0, ',', '.');

                $this->dispatchToRoles(
                    $restaurant,
                    ['owner', 'cashier'],
                    'order:new:'.$order->id,
                    'order.created',
                    $title,
                    $body,
                    route('restaurant.operations.orders'),
                    'order-new-'.$order->id,
                    [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                    ],
                );
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    public function notifyRoundCreated(OrderRound $round): void
    {
        $this->runAfterCommit(function () use ($round): void {
            try {
                $order = $round->order;
                $restaurant = $round->restaurant ?? $order?->restaurant;

                if (! $order instanceof Order || ! $restaurant instanceof Restaurant) {
                    return;
                }

                $tableName = $round->table?->name ?? 'Mesa';
                $title = 'Nueva comanda · '.$tableName;
                $body = 'Ronda #'.$round->round_number.' · '.$order->order_number;

                $this->dispatchToRoles(
                    $restaurant,
                    ['kitchen'],
                    'round:new:'.$round->id,
                    'round.created',
                    $title,
                    $body,
                    route('restaurant.kds.index'),
                    'round-new-'.$round->id,
                    [
                        'round_id' => $round->id,
                        'order_id' => $order->id,
                        'table_id' => $round->restaurant_table_id,
                    ],
                );
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    public function notifyOrderReady(Order $order): void
    {
        $this->runAfterCommit(function () use ($order): void {
            try {
                $restaurant = $order->restaurant ?? Restaurant::query()->find($order->restaurant_id);

                if (! $restaurant instanceof Restaurant) {
                    return;
                }

                $isDelivery = (string) $order->order_type === 'delivery';
                $roles = $isDelivery ? ['delivery'] : ['waiter'];
                $tableName = $order->table?->name;
                $title = $tableName ? 'Pedido listo · '.$tableName : 'Pedido listo · '.$order->order_number;
                $body = $isDelivery
                    ? 'El pedido '.$order->order_number.' está listo para entregar.'
                    : 'El pedido '.$order->order_number.' está listo para servir.';

                $this->dispatchToRoles(
                    $restaurant,
                    $roles,
                    'order:ready:'.$order->id,
                    'order.ready',
                    $title,
                    $body,
                    route('restaurant.operations.orders'),
                    'order-ready-'.$order->id,
                    [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'order_type' => $order->order_type,
                    ],
                );
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * @return array{sent:int, failed:int, errors:array<int, string>, exception:bool}
     */
    public function sendTest(User $user): array
    {
        if (! $this->isConfigured()) {
            return [
                'sent' => 0,
                'failed' => 0,
                'errors' => ['Las notificaciones push no están configuradas.'],
                'exception' => false,
            ];
        }

        $exception = false;
        $entries = [];

        $this->recorder->begin();

        try {
            $user->notify(new BusinessPushNotification(
                'Prueba de notificación',
                'Los avisos de pedidos funcionan en este dispositivo.',
                route('restaurant.operations.orders'),
                'push-test-'.$user->id,
                [
                    'event' => 'push_test',
                    'user_id' => $user->id,
                ],
            ));
        } catch (\Throwable $e) {
            $exception = true;
            report($e);
        } finally {
            $entries = $this->recorder->finish();
        }

        $sent = count(array_filter($entries, fn (array $entry): bool => (bool) $entry['success']));
        $failed = count($entries) - $sent;
        $errors = collect($entries)
            ->reject(fn (array $entry): bool => (bool) $entry['success'])
            ->pluck('reason')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($exception) {
            $errors[] = 'No se pudo completar el envío de prueba.';
            $errors = array_values(array_unique($errors));
        }

        if ($entries === [] && ! $exception) {
            $errors[] = 'No se recibió confirmación del servicio push.';
        }

        return [
            'sent' => $sent,
            'failed' => $failed,
            'errors' => $errors,
            'exception' => $exception,
        ];
    }

    private function dispatchToRoles(
        Restaurant $restaurant,
        array $roles,
        string $eventKey,
        string $event,
        string $title,
        string $body,
        string $url,
        string $tag,
        array $data = [],
    ): int {
        if (! $this->isConfigured()) {
            return 0;
        }

        $tenantId = $restaurant->business_id;

        if ($tenantId === null) {
            return 0;
        }

        $users = User::query()
            ->where('business_id', $tenantId)
            ->where('active', true)
            ->whereIn('role', $roles)
            ->get();

        $sent = 0;

        foreach ($users as $user) {
            if (! $user->pushSubscriptions()->exists()) {
                continue;
            }

            $cacheKey = 'push:event:'.sha1($eventKey).':'.$user->id;

            if (! Cache::add($cacheKey, true, now()->addSeconds(self::DEDUPE_SECONDS))) {
                continue;
            }

            try {
                $user->notify(new BusinessPushNotification(
                    $title,
                    $body,
                    $url,
                    $tag,
                    array_merge($data, ['event' => $event]),
                ));
                $sent++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    private function isActive(PushSubscription $subscription): bool
    {
        if ($subscription->last_failure_at === null) {
            return true;
        }

        return $subscription->last_success_at !== null
            && $subscription->last_success_at->greaterThanOrEqualTo($subscription->last_failure_at);
    }

    private function runAfterCommit(Closure $callback): void
    {
        if (app()->runningUnitTests() || DB::transactionLevel() === 0) {
            $callback();

            return;
        }

        DB::afterCommit($callback);
    }
}
