<?php

namespace App\Services;

use App\Models\Restaurant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Inicializa la configuración base de un restaurante recién creado para que
 * quede listo para operar o hacer una demo sin cargar datos a mano:
 * mesas con NFC/QR, horario estándar, una zona de domicilio y medios de pago.
 *
 * Es idempotente: puede ejecutarse varias veces sin duplicar mesas, enlaces,
 * zonas ni sobrescribir ajustes que el dueño ya haya cambiado.
 */
class RestaurantSetupService
{
    public const INITIAL_TABLE_COUNT = 6;

    public const DEFAULT_OPEN_HOUR = '11:30';

    public const DEFAULT_CLOSE_HOUR = '22:00';

    public const DEFAULT_ZONE_NAME = 'Zona Urbana / Centro';

    /**
     * Ejecuta la inicialización completa dentro de una transacción.
     */
    public function initialize(Restaurant $restaurant): void
    {
        DB::transaction(function () use ($restaurant): void {
            $this->seedTables($restaurant);
            $this->seedZone($restaurant);
            $this->seedConfiguration($restaurant);
        });
    }

    /**
     * Crea las mesas base (Mesa 1..Mesa N) con su token NFC y enlace QR de menú.
     */
    public function seedTables(Restaurant $restaurant): void
    {
        $business = $restaurant->business;

        for ($i = 1; $i <= self::INITIAL_TABLE_COUNT; $i++) {
            $table = $restaurant->tables()->firstOrCreate(
                ['name' => 'Mesa '.$i],
                [
                    'code' => Str::upper(Str::random(10)),
                    'token' => (string) Str::uuid(),
                    'active' => true,
                ],
            );

            if ($business !== null && $table->smartLink()->doesntExist()) {
                $business->smartLinks()->create([
                    'restaurant_id' => $restaurant->id,
                    'restaurant_table_id' => $table->id,
                    'type' => 'menu',
                    'code' => Str::lower(Str::random(12)),
                    'active' => true,
                ]);
            }
        }
    }

    /**
     * Crea la zona de domicilio base.
     */
    public function seedZone(Restaurant $restaurant): void
    {
        $restaurant->zones()->firstOrCreate(
            ['name' => self::DEFAULT_ZONE_NAME],
            [
                'delivery_fee' => 0,
                'estimated_minutes' => 30,
                'active' => true,
            ],
        );
    }

    /**
     * Configura el horario estándar (lunes a domingo) y los medios de pago
     * básicos (Efectivo y Transferencia) sin pisar ajustes existentes.
     */
    public function seedConfiguration(Restaurant $restaurant): void
    {
        $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];
        $dirty = false;

        if (($config['opening_hours'] ?? []) === []) {
            $hours = [];

            foreach (range(1, 7) as $iso) {
                $hours[$iso] = [
                    'enabled' => true,
                    'open' => self::DEFAULT_OPEN_HOUR,
                    'close' => self::DEFAULT_CLOSE_HOUR,
                ];
            }

            $config['opening_hours'] = $hours;
            $dirty = true;
        }

        if (($config['payment_methods_config'] ?? []) === []) {
            $config['payment_methods_config'] = $this->defaultPaymentMethodsConfig();
            $config['payment_methods'] = [PaymentMethodsService::TRANSFERENCIA, PaymentMethodsService::EFECTIVO];
            $config['accepts_transfer'] = true;
            $config['accepts_cash'] = true;
            $dirty = true;
        }

        if ($dirty) {
            $restaurant->update(['whatsapp_config' => $config]);
        }
    }

    /**
     * @return array<string, array{enabled: bool, titular: string, entidad: string, llave: string, numero: string, instruccion: string}>
     */
    private function defaultPaymentMethodsConfig(): array
    {
        $enabled = [PaymentMethodsService::EFECTIVO, PaymentMethodsService::TRANSFERENCIA];
        $config = [];

        foreach (PaymentMethodsService::CATALOG as $key => $meta) {
            $config[$key] = [
                'enabled' => in_array($key, $enabled, true),
                'titular' => '',
                'entidad' => $meta['entidad'],
                'llave' => '',
                'numero' => '',
                'instruccion' => '',
            ];
        }

        return $config;
    }
}
