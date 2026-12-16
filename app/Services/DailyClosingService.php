<?php

namespace App\Services;

use App\Models\Restaurant;
use Carbon\Carbon;

/**
 * Calcula el cierre de caja de un día para un restaurante.
 *
 * Solo suma como "vendido" los pedidos confirmados o entregados; los pedidos
 * en revisión (pending) y los cancelados se reportan por separado para que el
 * cierre sea claro y no infle el total.
 */
class DailyClosingService
{
    /** Estados que cuentan como pedido confirmado/entregado. */
    public const SOLD_STATUSES = ['accepted', 'preparing', 'ready', 'delivered', 'paid'];

    /**
     * @return array{date:string,total_sold:float,cash:float,transfer:float,other:float,delivery_fees:float,confirmed:int,cancelled:int,review:int,orders_total:int}
     */
    public function forDate(Restaurant $restaurant, Carbon $date): array
    {
        $day = $date->copy()->startOfDay();

        $base = fn () => $restaurant->orders()
            ->whereIn('order_type', ['dine_in', 'delivery'])
            ->whereDate('created_at', $day->toDateString());

        $sold = fn () => $base()->whereIn('status', self::SOLD_STATUSES);

        $byMethod = function (string $method) use ($sold): float {
            return (float) $sold()
                ->where(function ($query) use ($method) {
                    $query->where('payment_method', $method)
                        ->orWhere(function ($fallback) use ($method) {
                            $fallback->whereNull('payment_method')
                                ->where('notes', 'like', '%Pago: '.$method.'%');
                        });
                })
                ->sum('total');
        };

        $cash = $byMethod('efectivo');
        $transfer = $byMethod('transferencia');
        $totalSold = (float) $sold()->sum('total');
        $deliveryFees = (float) $sold()->where('order_type', 'delivery')->sum('delivery_fee');

        $counts = $base()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $confirmed = (int) collect(self::SOLD_STATUSES)
            ->sum(fn (string $status) => (int) ($counts[$status] ?? 0));

        return [
            'date' => $day->toDateString(),
            'total_sold' => $totalSold,
            'cash' => $cash,
            'transfer' => $transfer,
            'other' => max(0.0, $totalSold - $cash - $transfer),
            'delivery_fees' => $deliveryFees,
            'confirmed' => $confirmed,
            'cancelled' => (int) ($counts['cancelled'] ?? 0),
            'review' => (int) ($counts['pending'] ?? 0),
            'orders_total' => (int) $counts->sum(),
        ];
    }
}
