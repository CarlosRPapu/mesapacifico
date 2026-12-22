<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\PaymentValidator;
use App\Models\Plan;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\PaymentValidationNotifier;
use App\Services\TenantProvisioningService;
use App\Services\WhatsApp\EvolutionInstanceService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlanEntitlementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PlanSeeder::class);

        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => true,
            'services.whatsapp.fallback' => null,
        ]);

        Http::fake();
    }

    private function tenant(string $planSlug, array $restaurant = []): array
    {
        $business = Business::query()->create([
            'name' => 'Negocio '.$planSlug.' '.uniqid(),
            'slug' => 'negocio-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ]);

        $plan = Plan::where('slug', $planSlug)->firstOrFail();

        $restaurantModel = Restaurant::query()->create(array_merge([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
            'whatsapp_provider' => 'evolution',
            'whatsapp_config' => [
                'instance' => 'inst-'.uniqid(),
                'base_url' => 'https://evo.test',
                'api_key' => 'secret',
            ],
            'plan_id' => $plan->id,
            'billing_cycle' => $planSlug === 'pilot' ? 'pilot' : 'monthly',
            'expires_at' => today()->addDays(30),
            'service_status' => $planSlug === 'pilot' ? 'pilot' : 'active',
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'grace_days' => 0,
        ], $restaurant));

        $owner = User::query()->create([
            'business_id' => $business->id,
            'name' => 'Owner',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('1234'),
            'role' => User::ROLE_OWNER,
            'active' => true,
        ]);

        return [$restaurantModel, $owner, $business];
    }

    private function actingWithPin(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    private function webhookPayload(string $instance): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => $instance,
            'data' => [
                'key' => [
                    'remoteJid' => '573153403148@s.whatsapp.net',
                    'fromMe' => false,
                    'id' => 'msg-'.uniqid(),
                ],
                'pushName' => 'Cliente',
                'messageType' => 'conversation',
                'message' => ['conversation' => 'Hola, quiero pedir'],
                'instance' => $instance,
            ],
        ];
    }

    public function test_users_limit_matches_config_for_pilot_and_ia(): void
    {
        [$pilot, $pilotOwner, $pilotBusiness] = $this->tenant('pilot');
        $this->assertSame(3, $pilot->maxUsers());

        // Dueño + 1 = 2, todavía puede agregar uno más (3).
        User::query()->create([
            'business_id' => $pilotBusiness->id,
            'name' => 'Cajero',
            'email' => 'cashier-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('1234'),
            'role' => User::ROLE_CASHIER,
            'active' => true,
        ]);

        $this->actingWithPin($pilotOwner)
            ->from(route('restaurant.more'))
            ->post(route('restaurant.staff.store'), [
                'name' => 'Tercero',
                'email' => 'third-'.uniqid().'@example.com',
                'role' => 'waiter',
                'password' => 'Secreta123!',
                'pin' => '1234',
            ])
            ->assertRedirect(route('restaurant.more'))
            ->assertSessionHasNoErrors();

        $this->assertSame(3, User::where('business_id', $pilotBusiness->id)->count());

        $this->actingWithPin($pilotOwner)
            ->from(route('restaurant.more'))
            ->post(route('restaurant.staff.store'), [
                'name' => 'Cuarto',
                'email' => 'fourth-'.uniqid().'@example.com',
                'role' => 'waiter',
                'password' => 'Secreta123!',
                'pin' => '1234',
            ])
            ->assertSessionHasErrors('plan');

        $this->assertSame(3, User::where('business_id', $pilotBusiness->id)->count());

        [$ia, $iaOwner, $iaBusiness] = $this->tenant('ia');
        $this->assertSame(5, $ia->maxUsers());

        foreach (range(1, 4) as $i) {
            User::query()->create([
                'business_id' => $iaBusiness->id,
                'name' => 'Staff '.$i,
                'email' => 'ia-staff-'.$i.'-'.uniqid().'@example.com',
                'password' => 'secret-password',
                'pin_hash' => Hash::make('1234'),
                'role' => User::ROLE_WAITER,
                'active' => true,
            ]);
        }

        $this->assertFalse($ia->fresh()->canAddUser());
        $this->actingWithPin($iaOwner)
            ->from(route('restaurant.more'))
            ->post(route('restaurant.staff.store'), [
                'name' => 'Sexto',
                'email' => 'sixth-'.uniqid().'@example.com',
                'role' => 'waiter',
                'password' => 'Secreta123!',
                'pin' => '1234',
            ])
            ->assertSessionHasErrors('plan');
    }

    public function test_whatsapp_ai_bot_is_blocked_for_normal_and_expired_pilot_trial(): void
    {
        [$normal] = $this->tenant('normal');
        $this->assertFalse($normal->whatsappBotEnabled());

        [$ia] = $this->tenant('ia');
        $this->assertTrue($ia->whatsappBotEnabled());

        [$pilotFuture] = $this->tenant('pilot', ['expires_at' => today()->addDays(5)]);
        $this->assertTrue($pilotFuture->whatsappBotEnabled());

        [$pilotExpired] = $this->tenant('pilot', [
            'expires_at' => today()->subDay(),
            'service_status' => 'pilot',
        ]);
        $this->assertFalse($pilotExpired->whatsappBotEnabled());

        $instance = $pilotExpired->whatsapp_config['instance'];

        $this->postJson('/webhooks/evolution/'.$instance, $this->webhookPayload($instance))
            ->assertOk()
            ->assertJsonPath('ignored', 'trial_expired');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/message/sendText/'));
    }

    public function test_evolution_instance_limits_match_plan(): void
    {
        Http::fake([
            'https://evo.test/instance/create' => Http::response(['qrcode' => ['base64' => 'QR-OK']], 200),
            'https://evo.test/webhook/set/*' => Http::response(['ok' => true], 200),
        ]);

        $evolution = app(EvolutionInstanceService::class);

        // Normal: bloqueado (0 instancias).
        [$normal] = $this->tenant('normal', ['whatsapp_config' => [
            'instance' => 'inst-normal-x',
            'base_url' => 'https://evo.test',
            'api_key' => 'secret',
        ]]);
        $blocked = $evolution->create($normal);
        $this->assertFalse($blocked['ok']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/instance/create'));

        // IA: permite solo 1 instancia.
        [$ia] = $this->tenant('ia', ['whatsapp_config' => [
            'instance' => 'inst-ia-one',
            'base_url' => 'https://evo.test',
            'api_key' => 'secret',
        ]]);
        $first = $evolution->create($ia);
        $this->assertTrue($first['ok']);

        $ia->refresh();
        $config = $ia->whatsapp_config;
        $config['instance'] = 'inst-ia-two';
        $ia->update(['whatsapp_config' => $config]);

        $second = $evolution->create($ia->fresh());
        $this->assertFalse($second['ok']);

        // Full: permite múltiples instancias.
        [$full] = $this->tenant('full', ['whatsapp_config' => [
            'instance' => 'inst-full-one',
            'base_url' => 'https://evo.test',
            'api_key' => 'secret',
        ]]);
        $this->assertTrue($evolution->create($full)['ok']);
        $full->refresh();
        $config = $full->whatsapp_config;
        $config['instance'] = 'inst-full-two';
        $full->update(['whatsapp_config' => $config]);
        $this->assertTrue($evolution->create($full->fresh())['ok']);
    }

    public function test_payment_proof_alerts_only_run_when_plan_allows_and_trial_is_valid(): void
    {
        Http::fake([
            'https://evo.test/message/sendText/*' => Http::response(['key' => ['id' => 'mid-1']], 201),
        ]);

        $makeOrder = function (Restaurant $restaurant): Order {
            PaymentValidator::query()->create([
                'restaurant_id' => $restaurant->id,
                'name' => 'Caja',
                'phone' => '3001234567',
                'active' => true,
            ]);

            return Order::query()->create([
                'restaurant_id' => $restaurant->id,
                'order_type' => 'delivery',
                'source' => 'web',
                'status' => 'pending',
                'payment_status' => 'pending',
                'subtotal' => 100,
                'delivery_fee' => 0,
                'total' => 100,
                'notes' => 'Pago: transferencia',
            ]);
        };

        $notifier = app(PaymentValidationNotifier::class);

        [$normal] = $this->tenant('normal');
        $this->assertFalse($normal->paymentProofAlertsEnabled());
        $normalResult = $notifier->notify($makeOrder($normal));
        $this->assertSame(0, $normalResult['sent']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/message/sendText/'));

        [$ia] = $this->tenant('ia');
        $this->assertTrue($ia->paymentProofAlertsEnabled());
        $iaResult = $notifier->notify($makeOrder($ia));
        $this->assertSame(1, $iaResult['sent']);

        Http::fake([
            'https://evo.test/message/sendText/*' => Http::response(['key' => ['id' => 'mid-2']], 201),
        ]);

        [$expiredPilot] = $this->tenant('pilot', [
            'expires_at' => today()->subDay(),
            'service_status' => 'pilot',
        ]);
        $this->assertFalse($expiredPilot->paymentProofAlertsEnabled());
        $expiredResult = $notifier->notify($makeOrder($expiredPilot));
        $this->assertSame(0, $expiredResult['sent']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/message/sendText/'));
    }

    public function test_provisioning_uses_config_trial_days_and_creates_instance_only_when_ai_allowed(): void
    {
        Http::fake([
            'https://evo.test/instance/create' => Http::response([
                'instance' => ['instanceName' => 'restaurant'],
                'qrcode' => ['base64' => 'QR'],
            ], 200),
            'https://evo.test/webhook/set/*' => Http::response(['ok' => true], 200),
        ]);

        config([
            'services.whatsapp.evolution.base_url' => 'https://evo.test',
            'services.whatsapp.evolution.api_key' => 'secret',
        ]);

        $provisioning = app(TenantProvisioningService::class);

        $pilot = $provisioning->provision([
            'restaurant_name' => 'Piloto Config',
            'owner_name' => 'Dueño Piloto',
            'owner_email' => 'pilot-config@example.com',
            'owner_password' => 'Secreta123!',
            'plan_slug' => 'pilot',
            'cycle' => 'pilot',
            'pin' => '1111',
        ]);

        $this->assertSame(today()->addDays(15)->toDateString(), $pilot['restaurant']->expires_at->toDateString());
        $this->assertNotNull($pilot['evolution']);

        $normal = $provisioning->provision([
            'restaurant_name' => 'Normal Config',
            'owner_name' => 'Dueño Normal',
            'owner_email' => 'normal-config@example.com',
            'owner_password' => 'Secreta123!',
            'plan_slug' => 'normal',
            'cycle' => 'monthly',
            'pin' => '2222',
        ]);

        $this->assertNull($normal['evolution']);
    }
}
