<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Order;
use App\Models\PaymentValidator;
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

/**
 * Planes, permisos por rol y aislamiento entre negocios en el panel.
 *
 * Cubre tres invariantes de seguridad:
 *  1. Cada plan habilita/niega secciones y acciones concretas.
 *  2. Las rutas fuera del plan o del rol devuelven bloqueo (403/redirect).
 *  3. Ningún usuario puede ver ni modificar datos de otro negocio.
 */
class PlanesYPermisosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PlanSeeder::class);

        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
        ]);

        Http::fake();
    }

    private function plan(string $slug): Plan
    {
        return Plan::query()->where('slug', $slug)->firstOrFail();
    }

    /**
     * Crea un negocio/restaurante con un plan y su propietario.
     *
     * @return array{0: Restaurant, 1: User, 2: Business, 3: Plan}
     */
    private function tenant(string $planSlug, array $restaurant = [], array $business = []): array
    {
        $businessModel = Business::query()->create(array_merge([
            'name' => 'Negocio '.uniqid(),
            'slug' => 'negocio-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ], $business));

        $plan = $this->plan($planSlug);

        $restaurantModel = Restaurant::query()->create(array_merge([
            'business_id' => $businessModel->id,
            'status' => 'open',
            'delivery_paused' => false,
            'whatsapp_provider' => 'evolution',
            'whatsapp_config' => [],
            'plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'expires_at' => today()->addDays(30),
            'service_status' => 'active',
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'grace_days' => 0,
        ], $restaurant));

        $owner = $this->member($restaurantModel, User::ROLE_OWNER);

        return [$restaurantModel, $owner, $businessModel, $plan];
    }

    private function member(Restaurant $restaurant, string $role, array $attributes = []): User
    {
        return User::query()->create(array_merge([
            'business_id' => $restaurant->business_id,
            'name' => ucfirst($role).' '.uniqid(),
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('1234'),
            'role' => $role,
            'active' => true,
        ], $attributes));
    }

    private function actingAsWithPin(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    private function category(Restaurant $restaurant, string $name): Category
    {
        return Category::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => $name,
            'sort_order' => 0,
            'active' => true,
        ]);
    }

    private function product(Restaurant $restaurant, string $name, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => $name,
            'price' => 50,
            'prep_minutes' => 10,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
        ], $attributes));
    }

    private function zone(Restaurant $restaurant, array $attributes = []): Zone
    {
        return Zone::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 0,
            'estimated_minutes' => 20,
            'active' => true,
        ], $attributes));
    }

    private function order(Restaurant $restaurant, array $attributes = []): Order
    {
        return Order::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => 'Cliente',
            'customer_phone' => '3000000000',
            'customer_address' => 'Calle 1',
            'subtotal' => 50,
            'delivery_fee' => 0,
            'total' => 50,
        ], $attributes));
    }

    private function validator(Restaurant $restaurant, array $attributes = []): PaymentValidator
    {
        return PaymentValidator::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'name' => 'Caja',
            'phone' => '300'.random_int(1000000, 9999999),
            'active' => true,
        ], $attributes));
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

    private function webhookConfig(string $instance): array
    {
        return array_merge(app(TenantProvisioningService::class)->defaultConfig(), [
            'instance' => $instance,
            'base_url' => 'https://evo.test',
            'api_key' => 'secret-evolution',
        ]);
    }

    // ---------------------------------------------------------------------
    // Planes: secciones y acciones permitidas
    // ---------------------------------------------------------------------

    public function test_basic_plan_marks_whatsapp_bot_as_not_included_in_panel_ui(): void
    {
        [$restaurant, $owner] = $this->tenant('normal');

        $this->assertFalse($restaurant->whatsappBotEnabled());

        $this->actingAsWithPin($owner)
            ->get(route('restaurant.more'))
            ->assertOk()
            ->assertSee('No incluido en plan');
    }

    public function test_full_plan_includes_whatsapp_bot_and_unlimited_users(): void
    {
        [$restaurant, $owner] = $this->tenant('full');

        $this->assertTrue($restaurant->whatsappBotEnabled());
        $this->assertNull($restaurant->maxUsers());

        foreach (range(1, 3) as $index) {
            $this->actingAsWithPin($owner)
                ->from(route('restaurant.more'))
                ->post(route('restaurant.staff.store'), [
                    'name' => 'Colaborador '.$index,
                    'email' => 'staff'.$index.'-'.uniqid().'@example.com',
                    'role' => 'cashier',
                    'password' => 'Secreta123!',
                    'pin' => '1234',
                ])
                ->assertRedirect(route('restaurant.more'));
        }

        $this->assertSame(4, User::query()->where('business_id', $restaurant->business_id)->count());

        $this->actingAsWithPin($owner)
            ->get(route('restaurant.more'))
            ->assertOk()
            ->assertDontSee('No incluido en plan');
    }

    public function test_basic_plan_enforces_max_users_limit(): void
    {
        [$restaurant, $owner] = $this->tenant('normal');

        $this->assertSame(2, $restaurant->maxUsers());

        $this->member($restaurant, User::ROLE_CASHIER);

        $this->actingAsWithPin($owner)
            ->from(route('restaurant.more'))
            ->post(route('restaurant.staff.store'), [
                'name' => 'Extra',
                'email' => 'extra-'.uniqid().'@example.com',
                'role' => 'waiter',
                'password' => 'Secreta123!',
                'pin' => '1234',
            ])
            ->assertSessionHasErrors('plan');

        $this->assertSame(2, User::query()->where('business_id', $restaurant->business_id)->count());
    }

    public function test_basic_plan_ignores_ai_bot_incoming_webhooks(): void
    {
        $this->tenant('normal', [
            'whatsapp_config' => $this->webhookConfig('inst-basic'),
        ]);

        $this->postJson('/webhooks/evolution/inst-basic', $this->webhookPayload('inst-basic'))
            ->assertOk()
            ->assertJsonPath('ignored', 'plan_bot_disabled');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_expired_plan_blocks_panel_navigation_and_mutations(): void
    {
        [$restaurant, $owner] = $this->tenant('normal', [
            'expires_at' => today()->subDays(1),
            'service_status' => 'active',
        ]);

        $this->assertTrue($restaurant->isPanelLocked());

        $this->actingAsWithPin($owner)
            ->get(route('restaurant.dashboard'))
            ->assertRedirect(route('restaurant.expired'));
        $this->actingAsWithPin($owner)
            ->get(route('restaurant.products'))
            ->assertRedirect(route('restaurant.expired'));

        $this->actingAsWithPin($owner)
            ->get(route('restaurant.expired'))
            ->assertOk()
            ->assertSee('vencido');

        $before = Product::query()->where('restaurant_id', $restaurant->id)->count();

        $this->actingAsWithPin($owner)
            ->post(route('restaurant.products.store'), [
                'name' => 'Intruso',
                'price' => 10,
                'prep_minutes' => 5,
            ])
            ->assertForbidden();
        $this->actingAsWithPin($owner)
            ->patch(route('restaurant.orders_pause'), ['paused' => true])
            ->assertForbidden();
        $this->actingAsWithPin($owner)
            ->put(route('restaurant.profile.update'), ['name' => 'Hackeado', 'status' => 'open'])
            ->assertForbidden();

        $this->assertSame($before, Product::query()->where('restaurant_id', $restaurant->id)->count());
        $this->assertNotSame('Hackeado', $restaurant->business->refresh()->name);
    }

    public function test_suspended_plan_blocks_panel_access(): void
    {
        [$restaurant, $owner] = $this->tenant('full', ['service_status' => 'suspended']);

        $this->assertTrue($restaurant->isPanelLocked());

        $this->actingAsWithPin($owner)
            ->get(route('restaurant.dashboard'))
            ->assertRedirect(route('restaurant.expired'));

        $this->actingAsWithPin($owner)
            ->post(route('restaurant.products.store'), [
                'name' => 'No permitido',
                'price' => 1,
                'prep_minutes' => 1,
            ])
            ->assertForbidden();
    }

    public function test_plan_without_expiration_and_legacy_tenant_keep_panel_access(): void
    {
        [$withoutExpiry, $ownerA] = $this->tenant('full', ['expires_at' => null]);

        $this->assertFalse($withoutExpiry->isPanelLocked());
        $this->actingAsWithPin($ownerA)
            ->get(route('restaurant.dashboard'))
            ->assertOk();

        $business = Business::query()->create([
            'name' => 'Legacy '.uniqid(),
            'slug' => 'legacy-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ]);
        $legacy = Restaurant::query()->create([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
        ]);
        $legacyOwner = $this->member($legacy, User::ROLE_OWNER);

        $this->assertFalse($legacy->isPanelLocked());
        $this->actingAsWithPin($legacyOwner)
            ->get(route('restaurant.dashboard'))
            ->assertOk();
    }

    public function test_expired_plan_blocks_public_order_creation(): void
    {
        [$restaurant] = $this->tenant('normal', ['expires_at' => today()->subDays(1)]);
        $product = $this->product($restaurant, 'Plato');
        $zone = $this->zone($restaurant);

        $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'idempotency_key' => 'expired-'.uniqid(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Juan',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'payment_method' => 'transferencia',
        ])->assertStatus(422)->assertJsonValidationErrors('restaurant');

        $this->assertSame(0, Order::query()->count());
    }

    // ---------------------------------------------------------------------
    // Roles: secciones visibles y bloqueo de rutas directas
    // ---------------------------------------------------------------------

    public function test_owner_navigation_shows_all_owner_sections(): void
    {
        [, $owner] = $this->tenant('full');

        $this->actingAsWithPin($owner)
            ->get(route('restaurant.dashboard'))
            ->assertOk()
            ->assertSee('Inicio')
            ->assertSee('Pedidos')
            ->assertSee('Menú')
            ->assertSee('Ventas')
            ->assertSee('Más');
    }

    public function test_cashier_navigation_hides_owner_only_sections(): void
    {
        [$restaurant] = $this->tenant('full');
        $cashier = $this->member($restaurant, User::ROLE_CASHIER);

        $this->actingAsWithPin($cashier)
            ->get(route('restaurant.dashboard'))
            ->assertRedirect(route('restaurant.operations.orders'));

        $response = $this->actingAsWithPin($cashier)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Menú')
            ->assertSee('Bloquear');

        $response->assertDontSee(route('restaurant.sales'));
        $response->assertDontSee(route('restaurant.more'));
    }

    public function test_operational_roles_cannot_reach_owner_only_routes(): void
    {
        [$restaurant] = $this->tenant('full');

        foreach ([User::ROLE_WAITER, User::ROLE_KITCHEN, User::ROLE_DELIVERY] as $role) {
            $user = $this->member($restaurant, $role);

            // El mesero puede consultar la carta; cocina y domiciliario no.
            $products = $this->actingAsWithPin($user)->get(route('restaurant.products'));
            $role === User::ROLE_WAITER ? $products->assertOk() : $products->assertForbidden();

            $this->actingAsWithPin($user)->get(route('restaurant.sales'))->assertForbidden();
            $this->actingAsWithPin($user)->get(route('restaurant.more'))->assertForbidden();
            $this->actingAsWithPin($user)->get(route('restaurant.closing'))->assertForbidden();
            $this->actingAsWithPin($user)->post(route('restaurant.staff.store'), [])->assertForbidden();
            $this->actingAsWithPin($user)->post(route('restaurant.payment_validators.store'), ['phone' => '3999999999'])->assertForbidden();
            $this->actingAsWithPin($user)->put(route('restaurant.whatsapp.update'), ['whatsapp_provider' => 'evolution'])->assertForbidden();
        }
    }

    public function test_order_status_actions_respect_role_matrix(): void
    {
        [$restaurant] = $this->tenant('full');
        $order = $this->order($restaurant, ['status' => 'ready']);

        $kitchen = $this->member($restaurant, User::ROLE_KITCHEN);
        $this->actingAsWithPin($kitchen)
            ->patch(route('restaurant.operations.orders.status', $order), ['status' => 'paid'])
            ->assertForbidden();
        $this->assertSame('ready', $order->refresh()->status);

        $delivery = $this->member($restaurant, User::ROLE_DELIVERY);
        $this->actingAsWithPin($delivery)
            ->patch(route('restaurant.operations.orders.status', $order), ['status' => 'delivered'])
            ->assertRedirect();
        $this->assertSame('delivered', $order->refresh()->status);
    }

    // ---------------------------------------------------------------------
    // Aislamiento entre negocios (menú, pedidos, configuración)
    // ---------------------------------------------------------------------

    public function test_panel_menu_only_shows_own_products(): void
    {
        [$restaurantA, $ownerA] = $this->tenant('full');
        [$restaurantB] = $this->tenant('full');

        $categoryA = $this->category($restaurantA, 'Cat A');
        $categoryB = $this->category($restaurantB, 'Cat B');
        $this->product($restaurantA, 'Plato Propio', ['category_id' => $categoryA->id]);
        $this->product($restaurantB, 'Plato Ajeno', ['category_id' => $categoryB->id]);

        $this->actingAsWithPin($ownerA)
            ->get(route('restaurant.products'))
            ->assertOk()
            ->assertSee('Plato Propio')
            ->assertDontSee('Plato Ajeno')
            ->assertDontSee('Cat B');
    }

    public function test_cannot_modify_another_tenants_product(): void
    {
        [, $ownerA] = $this->tenant('full');
        [$restaurantB] = $this->tenant('full');
        $productB = $this->product($restaurantB, 'Ajeno', ['price' => 70]);

        $this->actingAsWithPin($ownerA)
            ->put(route('restaurant.products.update', $productB), [
                'name' => 'Hackeado',
                'price' => 1,
                'prep_minutes' => 1,
            ])
            ->assertForbidden();
        $this->actingAsWithPin($ownerA)
            ->patch(route('restaurant.products.availability', $productB))
            ->assertForbidden();
        $this->actingAsWithPin($ownerA)
            ->patch(route('restaurant.products.stock', $productB), ['stock' => 0])
            ->assertForbidden();

        $productB->refresh();
        $this->assertSame('Ajeno', $productB->name);
        $this->assertSame(70.0, (float) $productB->price);
    }

    public function test_cannot_modify_another_tenants_configuration(): void
    {
        [, $ownerA] = $this->tenant('full');
        [$restaurantB, $ownerB, $businessB] = $this->tenant('full');

        $zoneB = $this->zone($restaurantB, ['name' => 'Zona Ajena']);
        $validatorB = $this->validator($restaurantB, ['phone' => '3001231234']);

        $this->actingAsWithPin($ownerA)
            ->put(route('restaurant.zones.update', $zoneB), ['name' => 'Hack', 'delivery_fee' => 1])
            ->assertNotFound();
        $this->actingAsWithPin($ownerA)
            ->delete(route('restaurant.zones.destroy', $zoneB))
            ->assertNotFound();
        $this->actingAsWithPin($ownerA)
            ->put(route('restaurant.staff.update', $ownerB), [
                'name' => 'Hack',
                'email' => 'hack-'.uniqid().'@example.com',
                'role' => 'cashier',
            ])
            ->assertNotFound();
        $this->actingAsWithPin($ownerA)
            ->delete(route('restaurant.staff.destroy', $ownerB), ['confirm' => 'ELIMINAR'])
            ->assertNotFound();
        $this->actingAsWithPin($ownerA)
            ->patch(route('restaurant.payment_validators.update', $validatorB), ['active' => 0])
            ->assertNotFound();
        $this->actingAsWithPin($ownerA)
            ->delete(route('restaurant.payment_validators.destroy', $validatorB))
            ->assertNotFound();

        $this->assertSame('Zona Ajena', $zoneB->refresh()->name);
        $this->assertTrue($validatorB->refresh()->active);
        $this->assertSame($businessB->id, $ownerB->refresh()->business_id);
    }

    public function test_cannot_view_or_change_another_tenants_orders(): void
    {
        [, $ownerA] = $this->tenant('full');
        [$restaurantB] = $this->tenant('full');
        $orderB = $this->order($restaurantB);

        $this->actingAsWithPin($ownerA)
            ->get(route('restaurant.operations.orders.show', $orderB))
            ->assertNotFound();
        $this->actingAsWithPin($ownerA)
            ->get(route('restaurant.operations.orders.proof', $orderB))
            ->assertForbidden();
        $this->actingAsWithPin($ownerA)
            ->patch(route('restaurant.operations.orders.status', $orderB), ['status' => 'preparing'])
            ->assertNotFound();
        $this->actingAsWithPin($ownerA)
            ->patch(route('restaurant.operations.orders.update_details', $orderB), [])
            ->assertNotFound();
        $this->actingAsWithPin($ownerA)
            ->patch(route('restaurant.operations.orders.payment', $orderB), ['decision' => 'approve'])
            ->assertForbidden();
        $this->actingAsWithPin($ownerA)
            ->patch(route('restaurant.orders.update', $orderB), ['status' => 'preparing'])
            ->assertForbidden();

        $this->assertSame('pending', $orderB->refresh()->status);
    }

    public function test_order_poll_only_returns_own_tenant_orders(): void
    {
        [$restaurantA, $ownerA] = $this->tenant('full');
        [$restaurantB] = $this->tenant('full');

        $own = $this->order($restaurantA);
        $other = $this->order($restaurantB);

        $response = $this->actingAsWithPin($ownerA)
            ->getJson(route('restaurant.orders.poll'))
            ->assertOk();

        $numbers = collect($response->json('orders'))->pluck('number')->all();

        $this->assertContains($own->order_number, $numbers);
        $this->assertNotContains($other->order_number, $numbers);
    }

    public function test_profile_update_only_affects_own_tenant(): void
    {
        [, $ownerA, $businessA] = $this->tenant('full');
        [, , $businessB] = $this->tenant('full');

        $this->actingAsWithPin($ownerA)
            ->put(route('restaurant.profile.update'), [
                'name' => 'Nombre Actualizado A',
                'status' => 'open',
            ])
            ->assertRedirect();

        $this->assertSame('Nombre Actualizado A', $businessA->refresh()->name);
        $this->assertNotSame('Nombre Actualizado A', $businessB->refresh()->name);
    }

    // ---------------------------------------------------------------------
    // Endurecimiento de superficies sensibles (revisión de seguridad)
    // ---------------------------------------------------------------------

    public function test_payment_proof_is_restricted_to_payment_roles(): void
    {
        [$restaurant] = $this->tenant('full');
        $order = $this->order($restaurant, [
            'payment_proof_path' => 'payment-proofs/'.$restaurant->id.'/proof.jpg',
        ]);

        foreach ([User::ROLE_WAITER, User::ROLE_KITCHEN, User::ROLE_DELIVERY] as $role) {
            $user = $this->member($restaurant, $role);

            $this->actingAsWithPin($user)
                ->get(route('restaurant.operations.orders.proof', $order))
                ->assertForbidden();
        }

        // El propietario pasa el control de rol; sin archivo real en disco da 404.
        $this->actingAsWithPin($this->member($restaurant, User::ROLE_OWNER))
            ->get(route('restaurant.operations.orders.proof', $order))
            ->assertNotFound();
    }

    public function test_webhook_signature_is_enforced_when_secret_is_configured(): void
    {
        config(['services.whatsapp.webhook_secret' => 'top-secret']);

        $this->tenant('normal', ['whatsapp_config' => $this->webhookConfig('inst-signed')]);

        $payload = $this->webhookPayload('inst-signed');

        $this->postJson('/webhooks/evolution/inst-signed', $payload)
            ->assertUnauthorized();

        $this->withHeaders([
            'X-Webhook-Signature' => hash_hmac('sha256', json_encode($payload), 'top-secret'),
        ])
            ->postJson('/webhooks/evolution/inst-signed', $payload)
            ->assertOk()
            ->assertJsonPath('ignored', 'plan_bot_disabled');
    }

    public function test_extending_plan_reactivates_an_expired_suspended_tenant(): void
    {
        $root = User::query()->create([
            'name' => 'Root',
            'email' => 'root-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'role' => User::ROLE_SUPERADMIN,
            'active' => true,
        ]);

        [$restaurant] = $this->tenant('normal', [
            'expires_at' => today()->subDays(5),
            'service_status' => 'suspended',
        ]);

        $this->assertTrue($restaurant->isPanelLocked());

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.plan', $restaurant), [
                'plan_slug' => 'ia',
                'billing_cycle' => 'monthly',
                'expires_at' => today()->addDays(30)->toDateString(),
            ])
            ->assertRedirect(route('admin.tenants.index'));

        $restaurant->refresh();

        $this->assertSame('active', $restaurant->service_status);
        $this->assertFalse($restaurant->isPanelLocked());
    }

    public function test_manual_suspension_is_not_cleared_by_a_plan_change(): void
    {
        $root = User::query()->create([
            'name' => 'Root',
            'email' => 'root-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'role' => User::ROLE_SUPERADMIN,
            'active' => true,
        ]);

        [$restaurant] = $this->tenant('full', [
            'expires_at' => null,
            'service_status' => 'suspended',
        ]);

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.plan', $restaurant), [
                'plan_slug' => 'full',
                'billing_cycle' => 'monthly',
                'expires_at' => today()->addDays(30)->toDateString(),
            ])
            ->assertRedirect(route('admin.tenants.index'));

        $restaurant->refresh();

        $this->assertSame('suspended', $restaurant->service_status);
        $this->assertTrue($restaurant->isPanelLocked());
    }

    // ---------------------------------------------------------------------
    // Roles operativos: Dueño (owner)
    // ---------------------------------------------------------------------

    public function test_owner_can_operate_menu_staff_and_full_finance(): void
    {
        [$restaurant, $owner, $business] = $this->tenant('full');
        $product = $this->product($restaurant, 'Base');
        $category = $this->category($restaurant, 'Bebidas');

        // Métricas, ventas, configuración e historial de días previos.
        $this->actingAsWithPin($owner)->get(route('restaurant.dashboard'))->assertOk();
        $this->actingAsWithPin($owner)->get(route('restaurant.sales'))->assertOk();
        $this->actingAsWithPin($owner)->get(route('restaurant.more'))->assertOk();
        $this->actingAsWithPin($owner)
            ->get(route('restaurant.closing', ['date' => today()->subDays(2)->toDateString()]))
            ->assertOk();

        // Crear/editar platos y precios, agotados y stock.
        $this->actingAsWithPin($owner)->post(route('restaurant.products.store'), [
            'name' => 'Nuevo plato',
            'price' => 12000,
            'prep_minutes' => 15,
            'category_id' => $category->id,
        ])->assertRedirect();
        $this->actingAsWithPin($owner)->put(route('restaurant.products.update', $product), [
            'name' => 'Base editada',
            'price' => 9900,
            'prep_minutes' => 12,
        ])->assertRedirect();
        $this->actingAsWithPin($owner)->patch(route('restaurant.products.availability', $product))->assertRedirect();
        $this->actingAsWithPin($owner)->patch(route('restaurant.products.stock', $product), ['stock' => 4])->assertRedirect();

        // Pausa del local y gestión de empleados (cajero y mesero).
        $this->actingAsWithPin($owner)->patch(route('restaurant.orders_pause'), ['paused' => true])->assertRedirect();
        $this->actingAsWithPin($owner)->post(route('restaurant.staff.store'), [
            'name' => 'Cajero Uno',
            'email' => 'cajero-'.uniqid().'@example.com',
            'role' => User::ROLE_CASHIER,
            'password' => 'Secreta123!',
            'pin' => '1234',
        ])->assertRedirect();
        $this->actingAsWithPin($owner)->post(route('restaurant.staff.store'), [
            'name' => 'Mesero Uno',
            'email' => 'mesero-'.uniqid().'@example.com',
            'role' => User::ROLE_WAITER,
            'password' => 'Secreta123!',
            'pin' => '4321',
        ])->assertRedirect();

        $this->assertDatabaseHas('products', ['restaurant_id' => $restaurant->id, 'name' => 'Base editada']);
        $this->assertDatabaseHas('users', ['business_id' => $business->id, 'role' => User::ROLE_CASHIER]);
        $this->assertDatabaseHas('users', ['business_id' => $business->id, 'role' => User::ROLE_WAITER]);
    }

    public function test_owner_cannot_change_own_plan_or_subscription(): void
    {
        [$restaurant, $owner, $business] = $this->tenant('full');

        $before = [
            'plan_id' => $restaurant->plan_id,
            'service_status' => $restaurant->service_status,
            'expires_at' => $restaurant->expires_at?->toDateTimeString(),
        ];

        $this->actingAsWithPin($owner)->post(route('admin.tenants.plan', $restaurant), [
            'plan_slug' => 'ia',
            'billing_cycle' => 'monthly',
            'expires_at' => today()->addDays(90)->toDateString(),
        ])->assertForbidden();
        $this->actingAsWithPin($owner)->post(route('admin.tenants.renew', $restaurant), [
            'plan_slug' => 'ia',
            'billing_cycle' => 'monthly',
        ])->assertForbidden();
        $this->actingAsWithPin($owner)->post(route('admin.subscription.store', $business), [
            'plan_slug' => 'ia',
            'billing_cycle' => 'monthly',
        ])->assertForbidden();

        $restaurant->refresh();

        $this->assertSame($before['plan_id'], $restaurant->plan_id);
        $this->assertSame($before['service_status'], $restaurant->service_status);
        $this->assertSame($before['expires_at'], $restaurant->expires_at?->toDateTimeString());
    }

    // ---------------------------------------------------------------------
    // Roles operativos: Cajero (cashier)
    // ---------------------------------------------------------------------

    public function test_cashier_can_operate_orders_stock_and_daily_closing(): void
    {
        [$restaurant] = $this->tenant('full');
        $cashier = $this->member($restaurant, User::ROLE_CASHIER);
        $product = $this->product($restaurant, 'Plato de caja');
        $dineIn = $this->order($restaurant, ['order_type' => 'dine_in', 'status' => 'ready']);
        $delivery = $this->order($restaurant, ['order_type' => 'delivery', 'status' => 'ready']);
        $payable = $this->order($restaurant, ['order_type' => 'delivery', 'status' => 'pending', 'payment_status' => 'pending']);

        // Opera mesa y domicilio del día.
        $this->actingAsWithPin($cashier)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee($dineIn->order_number)
            ->assertSee($delivery->order_number);

        // Pausa y reanuda el local.
        $this->actingAsWithPin($cashier)->patch(route('restaurant.orders_pause'), ['paused' => true])->assertRedirect();

        // "Agotado hoy" (disponibilidad/stock) sin editar el plato.
        $this->actingAsWithPin($cashier)->patch(route('restaurant.products.availability', $product))->assertRedirect();
        $this->actingAsWithPin($cashier)->patch(route('restaurant.products.stock', $product), ['stock' => 0])->assertRedirect();
        $this->assertDatabaseHas('products', ['id' => $product->id, 'is_sold_out' => true]);
        $this->actingAsWithPin($cashier)->patch(route('restaurant.products.reactivate'))->assertRedirect();

        // Cierre del día actual y consulta del menú.
        $this->actingAsWithPin($cashier)->get(route('restaurant.closing'))->assertOk();
        $this->actingAsWithPin($cashier)->get(route('restaurant.products'))->assertOk();

        // Aprueba comprobantes de pago.
        $this->actingAsWithPin($cashier)
            ->patch(route('restaurant.operations.orders.payment', $payable), ['decision' => 'approve'])
            ->assertRedirect();
        $this->assertSame('paid', $payable->refresh()->payment_status);
    }

    public function test_cashier_is_blocked_from_menu_configuration_and_finance(): void
    {
        [$restaurant] = $this->tenant('full');
        $cashier = $this->member($restaurant, User::ROLE_CASHIER);
        $product = $this->product($restaurant, 'Plato');
        $zone = $this->zone($restaurant);
        $validator = $this->validator($restaurant);
        $other = $this->member($restaurant, User::ROLE_WAITER);

        // Inicio redirige al tablero operativo (no es una ruta del cajero).
        $this->actingAsWithPin($cashier)
            ->get(route('restaurant.dashboard'))
            ->assertRedirect(route('restaurant.operations.orders'));

        $blocked = [
            ['post', route('restaurant.products.store'), ['name' => 'X', 'price' => 1, 'prep_minutes' => 1]],
            ['put', route('restaurant.products.update', $product), ['name' => 'X', 'price' => 1, 'prep_minutes' => 1]],
            ['post', route('restaurant.categories.store'), ['name' => 'X']],
            ['put', route('restaurant.schedule.update'), ['opening_hours' => []]],
            ['post', route('restaurant.zones.store'), ['name' => 'Z', 'delivery_fee' => 0]],
            ['put', route('restaurant.zones.update', $zone), ['name' => 'Z', 'delivery_fee' => 0]],
            ['delete', route('restaurant.zones.destroy', $zone)],
            ['put', route('restaurant.payment_methods.update'), ['payment_methods' => ['efectivo']]],
            ['put', route('restaurant.profile.update'), ['name' => 'Hackeado', 'status' => 'open']],
            ['put', route('restaurant.whatsapp.update'), ['whatsapp_provider' => 'evolution']],
            ['post', route('restaurant.staff.store'), ['name' => 'X', 'email' => 'x-'.uniqid().'@example.com', 'role' => 'cashier', 'password' => 'Secreta123!', 'pin' => '1234']],
            ['put', route('restaurant.staff.update', $other), ['name' => 'X', 'email' => 'y-'.uniqid().'@example.com', 'role' => 'waiter']],
            ['delete', route('restaurant.staff.destroy', $other), ['confirm' => 'ELIMINAR']],
            ['post', route('restaurant.payment_validators.store'), ['phone' => '3111111111']],
            ['patch', route('restaurant.payment_validators.update', $validator), ['active' => 0]],
            ['delete', route('restaurant.payment_validators.destroy', $validator)],
            ['get', route('restaurant.sales')],
            ['get', route('restaurant.more')],
            ['get', route('restaurant.closing', ['date' => today()->subDay()->toDateString()])],
        ];

        foreach ($blocked as $case) {
            $method = $case[0];
            $uri = $case[1];
            $payload = $case[2] ?? [];

            $this->actingAsWithPin($cashier)->{$method}($uri, $payload)->assertForbidden();
        }

        $this->assertSame('Plato', $product->refresh()->name);
        $this->assertSame('Centro', $zone->refresh()->name);
        $this->assertTrue($validator->refresh()->active);
    }

    // ---------------------------------------------------------------------
    // Roles operativos: Mesero (waiter)
    // ---------------------------------------------------------------------

    public function test_waiter_can_view_carta_and_operate_table_orders(): void
    {
        [$restaurant] = $this->tenant('full');
        $waiter = $this->member($restaurant, User::ROLE_WAITER);
        $category = $this->category($restaurant, 'Fuertes');
        $this->product($restaurant, 'Agotado hoy', [
            'category_id' => $category->id,
            'is_available' => false,
            'available' => false,
            'is_sold_out' => true,
        ]);
        $product = $this->product($restaurant, 'Disponible', ['category_id' => $category->id]);
        $dineIn = $this->order($restaurant, ['order_type' => 'dine_in', 'status' => 'ready']);
        $delivery = $this->order($restaurant, ['order_type' => 'delivery', 'status' => 'ready']);

        // Consulta la carta con el estado de agotados, sin controles de edición.
        $this->actingAsWithPin($waiter)
            ->get(route('restaurant.products'))
            ->assertOk()
            ->assertSee('Agotado hoy')
            ->assertSee('Agotado')
            ->assertDontSee('+ Nuevo')
            ->assertDontSee('Editar');

        // Tablero: solo pedidos de mesa y sin tarjetas financieras.
        $this->actingAsWithPin($waiter)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee($dineIn->order_number)
            ->assertDontSee($delivery->order_number)
            ->assertDontSee('Total del día');

        // Ve y sirve un pedido de mesa.
        $this->actingAsWithPin($waiter)
            ->get(route('restaurant.operations.orders.show', $dineIn))
            ->assertOk();
        $this->actingAsWithPin($waiter)
            ->patch(route('restaurant.operations.orders.status', $dineIn), ['status' => 'delivered'])
            ->assertRedirect();
        $this->assertSame('delivered', $dineIn->refresh()->status);

        // Toma/agrega productos a un pedido de mesa.
        $this->actingAsWithPin($waiter)
            ->patch(route('restaurant.operations.orders.update_details', $dineIn), [
                'new_product_id' => $product->id,
                'new_quantity' => 1,
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('order_items', ['order_id' => $dineIn->id, 'product_id' => $product->id]);
    }

    public function test_waiter_is_blocked_from_delivery_payments_finance_and_config(): void
    {
        [$restaurant] = $this->tenant('full');
        $waiter = $this->member($restaurant, User::ROLE_WAITER);
        $product = $this->product($restaurant, 'Plato');
        $dineIn = $this->order($restaurant, ['order_type' => 'dine_in', 'status' => 'pending']);
        $delivery = $this->order($restaurant, [
            'order_type' => 'delivery',
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_proof_path' => 'payment-proofs/'.$restaurant->id.'/proof.jpg',
        ]);

        // No gestiona pedidos de domicilio/WhatsApp.
        $this->actingAsWithPin($waiter)->get(route('restaurant.operations.orders.show', $delivery))->assertForbidden();
        $this->actingAsWithPin($waiter)->patch(route('restaurant.operations.orders.status', $delivery), ['status' => 'preparing'])->assertForbidden();
        $this->actingAsWithPin($waiter)->patch(route('restaurant.operations.orders.update_details', $delivery), ['new_product_id' => $product->id, 'new_quantity' => 1])->assertForbidden();
        $this->actingAsWithPin($waiter)->patch(route('restaurant.operations.orders.payment', $delivery), ['decision' => 'approve'])->assertForbidden();
        $this->actingAsWithPin($waiter)->get(route('restaurant.operations.orders.proof', $delivery))->assertForbidden();
        $this->actingAsWithPin($waiter)->patch(route('restaurant.orders.update', $delivery), ['status' => 'preparing'])->assertForbidden();

        // No puede aprobar pagos ni saltar a estados de caja en mesa.
        $this->actingAsWithPin($waiter)->patch(route('restaurant.operations.orders.status', $dineIn), ['status' => 'paid'])->assertForbidden();

        $blocked = [
            ['patch', route('restaurant.products.availability', $product)],
            ['patch', route('restaurant.products.stock', $product), ['stock' => 0]],
            ['post', route('restaurant.products.store'), ['name' => 'X', 'price' => 1, 'prep_minutes' => 1]],
            ['post', route('restaurant.categories.store'), ['name' => 'X']],
            ['get', route('restaurant.sales')],
            ['get', route('restaurant.more')],
            ['get', route('restaurant.closing')],
            ['patch', route('restaurant.orders_pause'), ['paused' => true]],
            ['post', route('restaurant.staff.store'), ['name' => 'X', 'email' => 'x-'.uniqid().'@example.com', 'role' => 'waiter', 'password' => 'Secreta123!', 'pin' => '1234']],
            ['put', route('restaurant.payment_methods.update'), ['payment_methods' => ['efectivo']]],
            ['post', route('restaurant.zones.store'), ['name' => 'Z', 'delivery_fee' => 0]],
        ];

        foreach ($blocked as $case) {
            $method = $case[0];
            $uri = $case[1];
            $payload = $case[2] ?? [];

            $this->actingAsWithPin($waiter)->{$method}($uri, $payload)->assertForbidden();
        }

        $this->assertSame('pending', $dineIn->refresh()->status);
        $this->assertTrue($product->refresh()->is_available);
    }

    public function test_operational_staff_cannot_cross_restaurant_boundaries(): void
    {
        [$restaurantA] = $this->tenant('full');
        [$restaurantB] = $this->tenant('full');
        $cashierA = $this->member($restaurantA, User::ROLE_CASHIER);
        $waiterA = $this->member($restaurantA, User::ROLE_WAITER);
        $orderB = $this->order($restaurantB, ['order_type' => 'dine_in', 'status' => 'ready']);
        $deliveryB = $this->order($restaurantB, ['order_type' => 'delivery', 'status' => 'pending', 'payment_status' => 'pending']);

        $this->actingAsWithPin($cashierA)
            ->patch(route('restaurant.operations.orders.status', $orderB), ['status' => 'delivered'])
            ->assertNotFound();
        $this->actingAsWithPin($waiterA)
            ->get(route('restaurant.operations.orders.show', $orderB))
            ->assertNotFound();
        $this->actingAsWithPin($waiterA)
            ->patch(route('restaurant.operations.orders.update_details', $orderB), [])
            ->assertNotFound();
        $this->actingAsWithPin($cashierA)
            ->patch(route('restaurant.operations.orders.payment', $deliveryB), ['decision' => 'approve'])
            ->assertForbidden();
        $this->actingAsWithPin($cashierA)
            ->get(route('restaurant.operations.orders.proof', $deliveryB))
            ->assertForbidden();

        $this->assertSame('ready', $orderB->refresh()->status);
        $this->assertSame('pending', $deliveryB->refresh()->payment_status);
    }
}
