<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Plan;
use App\Models\Restaurant;
use App\Models\TenantEvent;
use App\Models\User;
use App\Services\WhatsApp\EvolutionInstanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Alta de un restaurante (tenant) en un solo paso desde el panel root.
 */
class TenantProvisioningService
{
    public const CYCLES = ['pilot', 'monthly', 'quarterly', 'semiannual'];

    public function __construct(
        private EvolutionInstanceService $evolution,
        private RestaurantSetupService $setup,
    ) {}

    /**
     * @param  array{restaurant_name: string, owner_name: string, owner_email: string, owner_password: string, owner_phone?: ?string, plan_slug: string, cycle: string, pin?: ?string}  $data
     * @return array{restaurant: Restaurant, owner: User, pin: string, evolution: ?array}
     */
    public function provision(array $data): array
    {
        $plan = Plan::query()->where('slug', $data['plan_slug'])->where('active', true)->first();

        if (! $plan instanceof Plan) {
            throw ValidationException::withMessages([
                'plan_slug' => 'El plan seleccionado no está disponible.',
            ]);
        }

        $cycle = in_array($data['cycle'] ?? '', self::CYCLES, true) ? $data['cycle'] : 'monthly';
        $days = $plan->daysFor($cycle);
        $pin = $this->normalizePin($data['pin'] ?? null);
        $phone = trim((string) ($data['owner_phone'] ?? '')) ?: null;

        $reviewUrl = trim((string) ($data['google_review_url'] ?? ''));

        $result = DB::transaction(function () use ($data, $plan, $cycle, $days, $pin, $phone, $reviewUrl): array {
            $business = Business::query()->create([
                'name' => $data['restaurant_name'],
                'slug' => Business::uniqueSlug($data['restaurant_name']),
                'type' => 'restaurant',
                'google_review_url' => $reviewUrl !== '' ? $reviewUrl : null,
                'active' => true,
            ]);

            $restaurant = $business->restaurant()->create([
                'description' => '',
                'phone' => $phone,
                'whatsapp' => $phone,
                'whatsapp_provider' => 'evolution',
                'whatsapp_config' => $this->defaultConfig(),
                'status' => 'open',
                'plan_id' => $plan->id,
                'billing_cycle' => $cycle,
                'expires_at' => today()->addDays($days),
                'trial_ends_at' => $cycle === 'pilot' ? today()->addDays($days)->endOfDay() : null,
                'service_status' => $cycle === 'pilot' ? 'pilot' : 'active',
                'currency' => 'COP',
                'timezone' => 'America/Bogota',
                'grace_days' => 0,
            ]);

            $owner = User::query()->create([
                'business_id' => $business->id,
                'name' => $data['owner_name'],
                'email' => $data['owner_email'],
                'password' => $data['owner_password'],
                'pin_hash' => Hash::make($pin),
                'role' => User::ROLE_OWNER,
                'active' => true,
            ]);

            // Deja el restaurante listo para operar o hacer demo: mesas con
            // NFC/QR, horario estándar, zona de domicilio y medios de pago.
            $this->setup->initialize($restaurant);

            if ($reviewUrl !== '') {
                $business->smartLinks()->create([
                    'restaurant_id' => $restaurant->id,
                    'type' => 'review',
                    'code' => Str::lower(Str::random(12)),
                    'destination_url' => $reviewUrl,
                    'active' => true,
                ]);
            }

            return [$restaurant, $owner];
        });

        [$restaurant, $owner] = $result;

        if ($restaurant->business !== null) {
            TenantEvent::record(
                $restaurant->business,
                'created',
                'Negocio creado con el plan '.$plan->name.' ('.$cycle.').',
                ['plan' => $plan->slug, 'cycle' => $cycle, 'expires_at' => $restaurant->expires_at?->toDateString()],
            );
        }

        $evolution = null;

        if ($plan->whatsappAiBotEnabled()) {
            $evolution = $this->evolution->create($restaurant->refresh());
        }

        return [
            'restaurant' => $restaurant->refresh(),
            'owner' => $owner,
            'pin' => $pin,
            'evolution' => $evolution,
        ];
    }

    /**
     * Renueva un ciclo sumando sus días y reactivando el servicio.
     *
     * @return array{amount: float, days: int, expires_at: \Illuminate\Support\Carbon, plan: Plan}
     */
    public function renew(Restaurant $restaurant, string $cycle): array
    {
        $plan = $restaurant->plan ?? Plan::query()->where('slug', 'normal')->firstOrFail();
        $cycle = in_array($cycle, self::CYCLES, true) ? $cycle : 'monthly';
        $days = $plan->daysFor($cycle) ?: 30;

        $base = $restaurant->expires_at !== null && $restaurant->expires_at->copy()->endOfDay()->isFuture()
            ? $restaurant->expires_at->copy()->startOfDay()
            : today();

        $expiresAt = $base->copy()->addDays($days);

        $restaurant->update([
            'plan_id' => $plan->id,
            'billing_cycle' => $cycle,
            'expires_at' => $expiresAt,
            'trial_ends_at' => null,
            'service_status' => 'active',
        ]);

        if ($restaurant->business !== null) {
            $restaurant->business->update(['active' => true]);

            $restaurant->business->payments()->create([
                'amount' => $plan->priceFor($cycle),
                'method' => 'manual',
                'reference' => 'renewal:'.$cycle,
                'paid_at' => now(),
            ]);

            TenantEvent::record(
                $restaurant->business,
                'plan_renewed',
                'Suscripción renovada +'.$days.' días ('.$cycle.'). Vence '.$expiresAt->format('d/m/Y').'.',
                ['plan' => $plan->slug, 'cycle' => $cycle, 'days' => $days, 'amount' => $plan->priceFor($cycle)],
            );
        }

        return [
            'amount' => $plan->priceFor($cycle),
            'days' => $days,
            'expires_at' => $expiresAt,
            'plan' => $plan,
        ];
    }

    public function suspend(Restaurant $restaurant): void
    {
        $restaurant->update(['service_status' => 'suspended']);

        if ($restaurant->business !== null) {
            TenantEvent::record($restaurant->business, 'suspended', 'El negocio fue suspendido manualmente.');
        }
    }

    public function activate(Restaurant $restaurant): void
    {
        $restaurant->update(['service_status' => 'active']);

        if ($restaurant->business !== null) {
            $restaurant->business->update(['active' => true]);
            TenantEvent::record($restaurant->business, 'activated', 'El negocio fue reactivado.');
        }
    }

    /**
     * Configuración por defecto del tenant: pagos, estados y plantillas.
     */
    public function defaultConfig(): array
    {
        return [
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'accepts_transfer' => true,
            'accepts_cash' => true,
            'payment_methods' => ['transferencia', 'efectivo'],
            'order_statuses' => [
                ['slug' => 'pending', 'name' => 'Pendiente'],
                ['slug' => 'preparing', 'name' => 'Preparando'],
                ['slug' => 'ready', 'name' => 'Listo'],
                ['slug' => 'delivered', 'name' => 'Entregado'],
                ['slug' => 'cancelled', 'name' => 'Cancelado'],
            ],
            'notification_templates' => [
                'order_created' => 'Hola {cliente}, recibimos tu pedido {pedido}.',
                'order_status' => 'Tu pedido {pedido} cambió a {estado}.',
                'payment_received' => 'Confirmamos el pago de tu pedido {pedido}.',
            ],
        ];
    }

    private function normalizePin(?string $pin): string
    {
        $pin = trim((string) $pin);

        return preg_match('/^\d{4}$/', $pin) === 1 ? $pin : str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }
}
