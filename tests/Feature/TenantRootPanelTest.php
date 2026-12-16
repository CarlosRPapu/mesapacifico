<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\Zone;
use App\Services\TenantProvisioningService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TenantRootPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PlanSeeder::class);

        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
            'services.whatsapp.evolution.base_url' => 'https://evo.test',
            'services.whatsapp.evolution.api_key' => 'secret-evolution',
        ]);

        Http::fake([
            'https://evo.test/instance/create' => Http::response([
                'instance' => ['instanceName' => 'restaurant'],
                'qrcode' => ['base64' => 'QR-BASE64'],
            ], 200),
            'https://evo.test/webhook/set/*' => Http::response(['ok' => true], 200),
            'https://evo.test/instance/connect/*' => Http::response(['base64' => 'QR-CONNECT'], 200),
            'https://evo.test/instance/connectionState/*' => Http::response(['instance' => ['state' => 'open']], 200),
            'https://evo.test/message/sendText/*' => Http::response(['key' => ['id' => 'mid-1']], 200),
        ]);
    }

    private function root(): User
    {
        return User::query()->create([
            'name' => 'Root',
            'email' => 'root-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'role' => User::ROLE_SUPERADMIN,
            'active' => true,
        ]);
    }

    private function provisioning(): TenantProvisioningService
    {
        return app(TenantProvisioningService::class);
    }

    /**
     * @return array{0: Restaurant, 1: User, 2: Business}
     */
    private function makeRestaurant(Plan $plan, array $restaurant = [], array $owner = []): array
    {
        $business = Business::query()->create([
            'name' => 'Negocio '.uniqid(),
            'slug' => 'negocio-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ]);

        $model = Restaurant::query()->create(array_merge([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
            'whatsapp_provider' => 'evolution',
            'whatsapp_config' => $this->provisioning()->defaultConfig(),
            'plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'expires_at' => today()->addDays(30),
            'service_status' => 'active',
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'grace_days' => 0,
        ], $restaurant));

        $ownerModel = User::query()->create(array_merge([
            'business_id' => $business->id,
            'name' => 'Owner',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('1234'),
            'role' => User::ROLE_OWNER,
            'active' => true,
        ], $owner));

        return [$model, $ownerModel, $business];
    }

    private function actingAsOwnerWithPin(User $owner): static
    {
        return $this->actingAs($owner)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    private function product(Restaurant $restaurant): Product
    {
        return Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => 'Pargo frito',
            'price' => 100,
            'prep_minutes' => 10,
            'available' => true,
            'is_sold_out' => false,
        ]);
    }

    private function zone(Restaurant $restaurant): Zone
    {
        return Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 0,
            'estimated_minutes' => 20,
            'active' => true,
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
                    'id' => 'msg-root-1',
                ],
                'pushName' => 'Cliente',
                'messageType' => 'conversation',
                'message' => ['conversation' => 'Hola, quiero pedir'],
                'instance' => $instance,
            ],
        ];
    }

    public function test_provisioning_creates_restaurant_owner_defaults_and_evolution_instance(): void
    {
        $root = $this->root();
        $plan = Plan::where('slug', 'ia')->firstOrFail();

        $response = $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.store'), [
                'restaurant_name' => 'Sabor Pacífico',
                'owner_name' => 'Ana Dueña',
                'owner_email' => 'ana@example.com',
                'owner_password' => 'Secreta123!',
                'owner_phone' => '3001234567',
                'plan_slug' => 'ia',
                'cycle' => 'monthly',
                'pin' => '1357',
            ]);

        $response->assertRedirect(route('admin.tenants.index'));
        $response->assertSessionHas('whatsapp_qr', 'QR-BASE64');

        $business = Business::where('name', 'Sabor Pacífico')->firstOrFail();
        $restaurant = Restaurant::where('business_id', $business->id)->firstOrFail();
        $owner = User::where('email', 'ana@example.com')->firstOrFail();

        $this->assertSame('sabor-pacifico', $business->slug);
        $this->assertSame($plan->id, $restaurant->plan_id);
        $this->assertSame('monthly', $restaurant->billing_cycle);
        $this->assertSame(today()->addDays(30)->toDateString(), $restaurant->expires_at->toDateString());
        $this->assertSame('active', $restaurant->service_status);
        $this->assertSame('COP', $restaurant->currency);
        $this->assertSame('America/Bogota', $restaurant->timezone);
        $this->assertSame('open', $restaurant->status);

        $config = $restaurant->whatsapp_config;
        $this->assertSame(['transferencia', 'efectivo'], $config['payment_methods']);
        $this->assertArrayHasKey('order_statuses', $config);
        $this->assertArrayHasKey('notification_templates', $config);
        $this->assertSame('restaurant_'.$restaurant->id, $config['instance']);
        $this->assertSame('QR-BASE64', $config['qr']);
        $this->assertSame('disconnected', $config['connection_state']);
        $this->assertStringContainsString('/webhooks/evolution/restaurant_'.$restaurant->id, $config['webhook_url']);

        $this->assertSame('owner', $owner->role);
        $this->assertSame($business->id, $owner->business_id);
        $this->assertTrue(Hash::check('1357', $owner->pin_hash));
        $this->assertTrue(Hash::check('Secreta123!', $owner->password));

        Http::assertSent(fn ($request) => str_contains($request->url(), '/instance/create'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/webhook/set/restaurant_'.$restaurant->id));
    }

    public function test_pilot_provisioning_sets_pilot_status_and_fifteen_days(): void
    {
        $root = $this->root();

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.store'), [
                'restaurant_name' => 'Piloto Test',
                'owner_name' => 'Piloto Dueño',
                'owner_email' => 'pilot@example.com',
                'owner_password' => 'Secreta123!',
                'plan_slug' => 'pilot',
                'cycle' => 'pilot',
                'pin' => '1111',
            ])->assertRedirect(route('admin.tenants.index'));

        $restaurant = Restaurant::latest('id')->firstOrFail();

        $this->assertSame(today()->addDays(15)->toDateString(), $restaurant->expires_at->toDateString());
        $this->assertSame('pilot', $restaurant->service_status);
    }

    public function test_cycle_days_are_applied_for_quarterly_and_semiannual(): void
    {
        $root = $this->root();

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.store'), [
                'restaurant_name' => 'Trimestral',
                'owner_name' => 'Dueño Trim',
                'owner_email' => 'trim@example.com',
                'owner_password' => 'Secreta123!',
                'plan_slug' => 'normal',
                'cycle' => 'quarterly',
                'pin' => '2222',
            ])->assertRedirect(route('admin.tenants.index'));

        $quarterly = Restaurant::latest('id')->firstOrFail();
        $this->assertSame(today()->addDays(90)->toDateString(), $quarterly->expires_at->toDateString());

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.store'), [
                'restaurant_name' => 'Semestral',
                'owner_name' => 'Dueño Sem',
                'owner_email' => 'sem@example.com',
                'owner_password' => 'Secreta123!',
                'plan_slug' => 'normal',
                'cycle' => 'semiannual',
                'pin' => '3333',
            ])->assertRedirect(route('admin.tenants.index'));

        $semiannual = Restaurant::latest('id')->firstOrFail();
        $this->assertSame(today()->addDays(180)->toDateString(), $semiannual->expires_at->toDateString());
    }

    public function test_root_can_renew_and_reactivate_a_suspended_subscription(): void
    {
        $root = $this->root();
        $plan = Plan::where('slug', 'normal')->firstOrFail();

        [$restaurant] = $this->makeRestaurant($plan, [
            'expires_at' => today()->subDays(10),
            'service_status' => 'suspended',
        ]);

        $response = $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.renew', $restaurant), ['cycle' => 'quarterly']);

        $response->assertRedirect(route('admin.tenants.index'));

        $restaurant->refresh();

        $this->assertSame('active', $restaurant->service_status);
        $this->assertSame(today()->addDays(90)->toDateString(), $restaurant->expires_at->toDateString());
        $this->assertSame('quarterly', $restaurant->billing_cycle);

        $payment = Payment::where('business_id', $restaurant->business_id)->firstOrFail();
        $this->assertSame(67500.0, (float) $payment->amount); // 25.000 * 3 * 0.90
    }

    public function test_renewal_extends_a_future_expiration_date(): void
    {
        $root = $this->root();
        $plan = Plan::where('slug', 'ia')->firstOrFail();

        [$restaurant] = $this->makeRestaurant($plan, [
            'expires_at' => today()->addDays(10),
            'service_status' => 'active',
        ]);

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.renew', $restaurant), ['cycle' => 'monthly'])
            ->assertRedirect(route('admin.tenants.index'));

        $this->assertSame(today()->addDays(40)->toDateString(), $restaurant->refresh()->expires_at->toDateString());
    }

    public function test_root_can_suspend_and_activate_manually(): void
    {
        $root = $this->root();
        $plan = Plan::where('slug', 'normal')->firstOrFail();

        [$restaurant] = $this->makeRestaurant($plan);

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.suspend', $restaurant))
            ->assertRedirect(route('admin.tenants.index'));

        $this->assertSame('suspended', $restaurant->refresh()->service_status);

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.activate', $restaurant))
            ->assertRedirect(route('admin.tenants.index'));

        $this->assertSame('active', $restaurant->refresh()->service_status);
    }

    public function test_root_can_impersonate_owner_and_return_to_root(): void
    {
        $root = $this->root();
        $plan = Plan::where('slug', 'normal')->firstOrFail();

        [$restaurant, $owner] = $this->makeRestaurant($plan);

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.impersonate', $restaurant))
            ->assertRedirect(route('restaurant.dashboard'));

        $this->assertAuthenticatedAs($owner);
        $this->assertSame($root->id, session('impersonator_id'));

        $this->post(route('admin.impersonate.leave'))
            ->assertRedirect(route('admin.tenants.index'));

        $this->assertAuthenticatedAs($root->fresh());
        $this->assertNull(session('impersonator_id'));
    }

    public function test_bot_disabled_by_plan_ignores_whatsapp_ai_flow(): void
    {
        $plan = Plan::where('slug', 'normal')->firstOrFail();
        $this->assertFalse($plan->whatsapp_bot_enabled);

        [$restaurant] = $this->makeRestaurant($plan, [
            'whatsapp_config' => array_merge($this->provisioning()->defaultConfig(), [
                'instance' => 'inst-normal',
                'base_url' => 'https://evo.test',
                'api_key' => 'secret-evolution',
            ]),
        ]);

        $this->postJson('/webhooks/evolution/inst-normal', $this->webhookPayload('inst-normal'))
            ->assertOk()
            ->assertJsonPath('ignored', 'plan_bot_disabled');

        $this->assertSame(0, Order::count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/message/sendText/'));
    }

    public function test_bot_enabled_plan_converses_but_suspended_restaurant_gets_clear_notice(): void
    {
        $plan = Plan::where('slug', 'ia')->firstOrFail();
        $this->assertTrue($plan->whatsapp_bot_enabled);

        [$restaurant] = $this->makeRestaurant($plan, [
            'service_status' => 'suspended',
            'whatsapp_config' => array_merge($this->provisioning()->defaultConfig(), [
                'instance' => 'inst-ia',
                'base_url' => 'https://evo.test',
                'api_key' => 'secret-evolution',
            ]),
        ]);

        $this->postJson('/webhooks/evolution/inst-ia', $this->webhookPayload('inst-ia'))
            ->assertOk()
            ->assertJsonPath('replied', true);

        $texts = collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/'))
            ->map(fn (array $pair) => (string) ($pair[0]['text'] ?? ''))
            ->values();

        $this->assertTrue($texts->contains(fn (string $text) => str_contains($text, 'no está recibiendo pedidos')));
        $this->assertSame(0, Order::count());
    }

    public function test_plan_max_users_blocks_extra_staff(): void
    {
        $plan = Plan::where('slug', 'normal')->firstOrFail();
        $this->assertSame(2, $plan->max_users);

        $provisioned = $this->provisioning()->provision([
            'restaurant_name' => 'Límite Usuarios',
            'owner_name' => 'Dueño',
            'owner_email' => 'limit@example.com',
            'owner_password' => 'Secreta123!',
            'plan_slug' => 'normal',
            'cycle' => 'monthly',
            'pin' => '4444',
        ]);

        $owner = $provisioned['owner'];
        $businessId = $owner->business_id;

        $this->actingAsOwnerWithPin($owner)
            ->from(route('restaurant.more'))
            ->post(route('restaurant.staff.store'), [
                'name' => 'Cajero Uno',
                'email' => 'cajero1@example.com',
                'role' => 'cashier',
                'password' => 'Secreta123!',
                'pin' => '5555',
            ])
            ->assertRedirect(route('restaurant.more'));

        $this->assertSame(2, User::where('business_id', $businessId)->count());

        $this->actingAsOwnerWithPin($owner)
            ->from(route('restaurant.more'))
            ->post(route('restaurant.staff.store'), [
                'name' => 'Cajero Dos',
                'email' => 'cajero2@example.com',
                'role' => 'cashier',
                'password' => 'Secreta123!',
                'pin' => '6666',
            ])
            ->assertSessionHasErrors('plan');

        $this->assertSame(2, User::where('business_id', $businessId)->count());
    }

    public function test_suspended_restaurant_blocks_web_order_creation_with_clear_message(): void
    {
        $plan = Plan::where('slug', 'normal')->firstOrFail();

        [$restaurant] = $this->makeRestaurant($plan, ['service_status' => 'suspended']);
        $product = $this->product($restaurant);
        $zone = $this->zone($restaurant);

        $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'idempotency_key' => 'suspended-1',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Juan',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'payment_method' => 'transferencia',
        ])->assertStatus(422)->assertJsonValidationErrors('restaurant');

        $this->assertSame(0, Order::count());
    }

    public function test_command_suspends_expired_restaurants_without_touching_orders(): void
    {
        $plan = Plan::where('slug', 'normal')->firstOrFail();

        [$restaurant] = $this->makeRestaurant($plan, [
            'expires_at' => today()->subDays(3),
            'service_status' => 'active',
        ]);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'subtotal' => 100,
            'delivery_fee' => 0,
            'total' => 100,
        ]);

        $this->artisan('restaurants:expire')->assertSuccessful();

        $this->assertSame('suspended', $restaurant->refresh()->service_status);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'pending']);
    }

    public function test_whatsapp_connection_labels_consider_plan_and_state(): void
    {
        $normal = Plan::where('slug', 'normal')->firstOrFail();
        $ia = Plan::where('slug', 'ia')->firstOrFail();

        [$withoutBot] = $this->makeRestaurant($normal);
        $this->assertSame('not_included', $withoutBot->whatsappConnectionStatus());
        $this->assertSame('No incluido en plan', $withoutBot->whatsappConnectionLabel());

        [$connected] = $this->makeRestaurant($ia, [
            'whatsapp_config' => array_merge($this->provisioning()->defaultConfig(), ['connection_state' => 'open']),
        ]);
        $this->assertSame('connected', $connected->whatsappConnectionStatus());

        [$disconnected] = $this->makeRestaurant($ia, [
            'whatsapp_config' => array_merge($this->provisioning()->defaultConfig(), ['connection_state' => 'close']),
        ]);
        $this->assertSame('disconnected', $disconnected->whatsappConnectionStatus());
    }
}
