<?php

namespace App\Services;

use App\Models\Restaurant;

class OrderEtaService
{
    /** @param array<int,array{prep_minutes:int,quantity:int}> $items */
    public function estimate(Restaurant $restaurant, array $items): array
    {
        $base = collect($items)->max(fn ($i) => (int) $i['prep_minutes']) ?: 10;
        $quantityPenalty = collect($items)->max(fn ($i) => max(0, (int) $i['quantity'] - 1) * 2) ?: 0;
        $active = $restaurant->orders()->whereIn('status', ['accepted', 'preparing'])->count(); // accepted solo cubre pedidos antiguos anteriores a UX V6
        $load = min(15, $active * 2);
        $mid = $base + $quantityPenalty + $load;

        return ['min' => max(5, (int) floor($mid * 0.85)), 'max' => max(8, (int) ceil($mid * 1.15))];
    }
}
