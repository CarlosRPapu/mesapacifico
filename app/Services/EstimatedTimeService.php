<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Zone;

class EstimatedTimeService
{
    public const ORDER_TYPE_DELIVERY = 'delivery';

    public const ORDER_TYPE_DINE_IN = 'dine_in';

    public const DEFAULT_BASE_PREP_MINUTES = 15;

    public const DEFAULT_ZONE_MINUTES = 0;

    public const DEFAULT_EXTRA_MINUTES = 0;

    public const LOAD_MINUTES_PER_ACTIVE_ORDER = 2;

    public const LOAD_MAX_MINUTES = 30;

    public const LOAD_MINUTES_PER_ORDER_CONFIG_KEY = 'load_minutes_per_active_order';

    public const LOAD_MAX_MINUTES_CONFIG_KEY = 'load_max_minutes';

    public const TERMINAL_STATUSES = [
        'entregado',
        'cancelado',
        'cancelled',
        'canceled',
        'rechazado',
        'expirado',
        'finalizado',
        'completado',
        'delivered',
        'completed',
        'paid',
    ];

    public function estimate(Order $order, int $extraMinutes = self::DEFAULT_EXTRA_MINUTES, ?Zone $zoneOverride = null, ?string $forceOrderType = null): array
    {
        $order->loadMissing(['restaurant', 'zone']);

        $restaurant = $order->restaurant;
        $orderType = $forceOrderType !== null
            ? $this->normalizeOrderType($forceOrderType)
            : $this->normalizeOrderType($order->order_type);

        $isDelivery = $orderType === self::ORDER_TYPE_DELIVERY;
        $isDineIn = $orderType === self::ORDER_TYPE_DINE_IN;

        $basePrepMinutes = $this->basePrepMinutes($restaurant);
        $zoneMinutes = 0;
        $activeOrders = 0;
        $loadMinutes = 0;
        $zone = null;

        if ($isDelivery) {
            $zone = $zoneOverride ?? $order->zone;
            $zoneMinutes = $this->zoneMinutes($zone, $order);
            $activeOrders = $this->countActiveOrders($restaurant, $order->getKey());
            $loadMinutes = $this->loadMinutes($activeOrders);
        }

        $extraMinutes = max(0, $extraMinutes);
        $totalMinutes = max(0, $basePrepMinutes + $zoneMinutes + $loadMinutes + $extraMinutes);

        $deliveryPaused = $isDelivery && (bool) ($restaurant?->deliveryPausedNow() ?? false);

        return [
            'order_type' => $orderType,
            'is_delivery' => $isDelivery,
            'is_dine_in' => $isDineIn,
            'available' => ! $deliveryPaused,
            'delivery_paused' => $deliveryPaused,
            'base_prep_minutes' => $basePrepMinutes,
            'zone_minutes' => $zoneMinutes,
            'zone' => $isDelivery ? $this->zoneName($zone) : null,
            'zone_id' => $isDelivery ? $order->zone_id : null,
            'load_minutes' => $loadMinutes,
            'active_orders' => $activeOrders,
            'extra_minutes' => $extraMinutes,
            'total_minutes' => $totalMinutes,
            'estimated_minutes' => $totalMinutes,
            'estimated_at' => now()->addMinutes($totalMinutes)->toIso8601String(),
            'restaurant_id' => $restaurant?->getKey(),
            'restaurant_table_id' => $order->restaurant_table_id,
        ];
    }

    public function estimateDelivery(Order $order, int $extraMinutes = 0, ?Zone $zoneOverride = null): array
    {
        return $this->estimate($order, $extraMinutes, $zoneOverride, self::ORDER_TYPE_DELIVERY);
    }

    public function estimateDineIn(Order $order, int $extraMinutes = 0): array
    {
        return $this->estimate($order, $extraMinutes, null, self::ORDER_TYPE_DINE_IN);
    }

    public function countActiveOrders(?Restaurant $restaurant, int|string|null $excludeOrderId = null): int
    {
        if ($restaurant === null) {
            return 0;
        }

        try {
            $relation = $restaurant->orders();
            $query = $relation
                ->whereNotNull('status')
                ->whereNotIn('status', self::TERMINAL_STATUSES);

            if ($excludeOrderId !== null) {
                $query->where($relation->getRelated()->getQualifiedKeyName(), '!=', $excludeOrderId);
            }

            return (int) $query->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function basePrepMinutes(?Restaurant $restaurant): int
    {
        $value = $restaurant?->base_prep_minutes;

        if ($value === null || $value === '') {
            $configured = $this->config('services.estimated_time.default_base_prep_minutes');

            if (is_numeric($configured)) {
                return max(0, (int) $configured);
            }

            return self::DEFAULT_BASE_PREP_MINUTES;
        }

        if (! is_numeric($value)) {
            return self::DEFAULT_BASE_PREP_MINUTES;
        }

        return max(0, (int) $value);
    }

    private function zoneMinutes(?Zone $zone, Order $order): int
    {
        if ($zone === null && $order->zone_id !== null) {
            try {
                $order->loadMissing('zone');
                $zone = $order->zone;
            } catch (\Throwable $e) {
                $zone = null;
            }
        }

        if ($zone === null) {
            return self::DEFAULT_ZONE_MINUTES;
        }

        $minutes = $zone->estimated_minutes;

        if (! is_numeric($minutes)) {
            return self::DEFAULT_ZONE_MINUTES;
        }

        return max(0, (int) $minutes);
    }

    private function zoneName(?Zone $zone): ?string
    {
        if ($zone === null) {
            return null;
        }

        $name = $zone->name;

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    private function loadMinutes(int $activeOrders): int
    {
        $activeOrders = max(0, $activeOrders);

        $perOrder = $this->config('services.estimated_time.'.self::LOAD_MINUTES_PER_ORDER_CONFIG_KEY);
        $perOrder = is_numeric($perOrder) ? (float) $perOrder : (float) self::LOAD_MINUTES_PER_ACTIVE_ORDER;

        $max = $this->config('services.estimated_time.'.self::LOAD_MAX_MINUTES_CONFIG_KEY);
        $max = is_numeric($max) ? (int) $max : self::LOAD_MAX_MINUTES;

        return min(max(0, $max), (int) round($activeOrders * max(0, $perOrder)));
    }

    private function normalizeOrderType(?string $orderType): string
    {
        $type = strtolower(trim((string) $orderType));

        return match ($type) {
            'dine_in', 'dine-in', 'dinein', 'table', 'local', 'in_house', 'salon' => self::ORDER_TYPE_DINE_IN,
            'delivery', 'deliver', 'envio', 'envío', 'a_domicilio', 'domicilio' => self::ORDER_TYPE_DELIVERY,
            default => $type,
        };
    }

    private function config(string $key): mixed
    {
        if (function_exists('config')) {
            return config($key);
        }

        return null;
    }
}
