<?php

namespace App\Services;

use App\Models\Restaurant;

/**
 * Aplica el paso del tiempo a los tenants: suspende (sin borrar datos) los
 * restaurantes cuyo `expires_at` venció, respetando los días de gracia.
 */
class RestaurantExpirationService
{
    /**
     * @return int Cantidad de restaurantes suspendidos en esta pasada.
     */
    public function suspendExpired(?\DateTimeInterface $at = null): int
    {
        $count = 0;

        Restaurant::query()
            ->whereNotNull('expires_at')
            ->where(function ($query) {
                $query->whereNull('service_status')->orWhere('service_status', '!=', 'suspended');
            })
            ->chunkById(100, function ($restaurants) use (&$count, $at): void {
                foreach ($restaurants as $restaurant) {
                    if ($restaurant->isExpired($at)) {
                        $restaurant->update(['service_status' => 'suspended']);
                        $count++;
                    }
                }
            });

        return $count;
    }
}
