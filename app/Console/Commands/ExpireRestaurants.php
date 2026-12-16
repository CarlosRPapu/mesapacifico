<?php

namespace App\Console\Commands;

use App\Services\RestaurantExpirationService;
use Illuminate\Console\Command;

class ExpireRestaurants extends Command
{
    protected $signature = 'restaurants:expire';

    protected $description = 'Suspende los restaurantes cuyo servicio venció (respetando días de gracia).';

    public function handle(RestaurantExpirationService $expiration): int
    {
        $count = $expiration->suspendExpired();

        $this->info("Restaurantes suspendidos por vencimiento: {$count}");

        return self::SUCCESS;
    }
}
