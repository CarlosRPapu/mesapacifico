<?php

namespace App\Services;

use App\Models\Order;

class OrderStatusTransitionService
{
    private const TRANSITIONS = [
        'pending' => ['preparing', 'cancelled'],
        'accepted' => ['preparing', 'ready', 'cancelled'],
        'preparing' => ['ready', 'cancelled'],
        'ready' => ['delivered', 'paid'],
        'delivered' => ['paid'],
        'paid' => [],
        'cancelled' => [],
    ];

    private const ROLE_ALLOWED = [
        'owner' => ['preparing', 'ready', 'delivered', 'paid', 'cancelled'],
        'cashier' => ['preparing', 'ready', 'delivered', 'paid', 'cancelled'],
        'waiter' => ['preparing', 'ready', 'delivered'],
        'kitchen' => ['preparing', 'ready', 'cancelled'],
        'delivery' => ['delivered'],
    ];

    private const TIMESTAMP_FIELDS = [
        'preparing' => 'preparing_at',
        'ready' => 'ready_at',
        'delivered' => 'delivered_at',
        'paid' => 'paid_at',
        'cancelled' => 'cancelled_at',
    ];

    public static function requestableStatuses(): array
    {
        return ['preparing', 'ready', 'delivered', 'paid', 'cancelled'];
    }

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function isAllowedForRole(string $role, string $status): bool
    {
        return in_array($status, self::ROLE_ALLOWED[$role] ?? [], true);
    }

    public static function allowedStatuses(string $from, string $role): array
    {
        return array_values(array_filter(
            self::TRANSITIONS[$from] ?? [],
            fn (string $status): bool => self::isAllowedForRole($role, $status),
        ));
    }

    public static function apply(Order $order, string $status, ?int $estimatedMinutes = null): void
    {
        $updates = ['status' => $status];

        if ($estimatedMinutes !== null) {
            $updates['estimated_minutes'] = $estimatedMinutes;
        }

        if ($status === 'preparing' && ! $order->preparing_at) {
            $updates['preparing_at'] = now();
        }

        if ($status === 'ready' && ! $order->preparing_at) {
            $updates['preparing_at'] = $order->accepted_at ?? now();
        }

        $timestampField = self::TIMESTAMP_FIELDS[$status] ?? null;

        if ($timestampField !== null && ! $order->{$timestampField}) {
            $updates[$timestampField] = now();
        }

        $wasReady = (string) $order->status === 'ready';

        $order->update($updates);

        if ($status === 'ready' && ! $wasReady) {
            app(PushNotificationService::class)->notifyOrderReady($order);
        }
    }
}
