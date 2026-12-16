<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminBusinessViewTest extends TestCase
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
            'https://evo.test/instance/create' => Http::response(['qrcode' => ['base64' => 'QR-ADMIN']], 200),
            'https://evo.test/webhook/set/*' => Http::response(['ok' => true], 200),
            'https://evo.test/message/sendText/*' => Http::response(['key' => ['id' => 'mid-admin']], 200),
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

    public function test_admin_layout_shows_responsive_navigation_sections(): void
    {
        $root = $this->root();

        $this->actingAs($root)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Resumen')
            ->assertSee('Negocios')
            ->assertSee('Planes')
            ->assertSee('Salir')
            ->assertSee('admin-burger', false);

        $this->actingAs($root)
            ->get(route('admin.businesses.create'))
            ->assertOk()
            ->assertSee('Crear negocio')
            ->assertSee('Crear restaurante')
            ->assertSee('Negocio general');
    }

    public function test_provisioned_restaurant_shows_system_url_based_on_slug(): void
    {
        $root = $this->root();

        $response = $this->actingAs($root)
            ->post(route('admin.tenants.store'), [
                'restaurant_name' => 'Café Luna',
                'owner_name' => 'Ana Luna',
                'owner_email' => 'ana.luna@example.com',
                'owner_password' => 'Secreta123!',
                'plan_slug' => 'normal',
                'cycle' => 'monthly',
                'pin' => '1234',
            ]);

        $expectedUrl = route('public.menu', 'cafe-luna');

        $response->assertRedirect(route('admin.tenants.index'));
        $response->assertSessionHas('business_url', $expectedUrl);

        $business = Business::where('name', 'Café Luna')->firstOrFail();

        $this->assertSame('cafe-luna', $business->slug);
        $this->assertSame($expectedUrl, $business->publicUrl());

        $this->actingAs($root)
            ->get(route('admin.tenants.index'))
            ->assertOk()
            ->assertSee($expectedUrl)
            ->assertSee('data-copy="'.$expectedUrl.'"', false)
            ->assertSee('biz-card-title', false)
            ->assertSee('biz-card-tools', false)
            ->assertSee('url-box', false);
    }

    public function test_general_business_gets_unique_slug_and_review_url_is_optional(): void
    {
        $root = $this->root();

        $payload = [
            'type' => 'general',
            'password' => 'Secreta123!',
            'pin' => '1234',
        ];

        $this->actingAs($root)->post(route('admin.business.store'), $payload + [
            'name' => 'Café Luna',
            'email' => 'general1@example.com',
        ])->assertRedirect(route('admin.tenants.index'));

        $this->actingAs($root)->post(route('admin.business.store'), $payload + [
            'name' => 'Café Luna',
            'email' => 'general2@example.com',
        ])->assertRedirect(route('admin.tenants.index'));

        $this->assertDatabaseHas('businesses', ['slug' => 'cafe-luna', 'google_review_url' => null]);
        $this->assertDatabaseHas('businesses', ['slug' => 'cafe-luna-1']);

        $this->actingAs($root)
            ->get(route('admin.tenants.index'))
            ->assertOk()
            ->assertDontSee('https://www.google.com/');
    }

    public function test_root_can_configure_review_url_from_business_card(): void
    {
        $root = $this->root();

        $business = Business::query()->create([
            'name' => 'Café Luna',
            'slug' => 'cafe-luna',
            'type' => 'general',
            'active' => true,
        ]);

        $this->assertNull($business->reviewUrl());
        $this->assertNull($business->publicUrl());

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.businesses.review', $business), [
                'google_review_url' => 'https://g.page/r/cafe-luna/review',
            ])
            ->assertRedirect(route('admin.tenants.index'));

        $business->refresh();

        $this->assertSame('https://g.page/r/cafe-luna/review', $business->reviewUrl());

        $link = $business->smartLinks()->where('type', 'review')->firstOrFail();
        $this->assertSame('https://g.page/r/cafe-luna/review', $link->destination_url);
        $this->assertSame(route('smart.open', $link->code), $business->publicUrl());
    }

    /**
     * @return array{0: Business, 1: Restaurant, 2: User, 3: User}
     */
    private function makeTenant(): array
    {
        $plan = Plan::where('slug', 'normal')->firstOrFail();

        $business = Business::query()->create([
            'name' => 'Tenant '.uniqid(),
            'slug' => 'tenant-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ]);

        $restaurant = Restaurant::query()->create([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
            'plan_id' => $plan->id,
            'billing_cycle' => 'monthly',
            'expires_at' => today()->addDays(30),
            'service_status' => 'active',
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
        ]);

        $owner = User::query()->create([
            'business_id' => $business->id,
            'name' => 'Owner',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('1234'),
            'role' => User::ROLE_OWNER,
            'active' => true,
        ]);

        $staff = User::query()->create([
            'business_id' => $business->id,
            'name' => 'Staff',
            'email' => 'staff-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('1234'),
            'role' => User::ROLE_CASHIER,
            'active' => true,
        ]);

        return [$business, $restaurant, $owner, $staff];
    }

    public function test_root_can_suspend_and_reactivate_business_from_actions(): void
    {
        $root = $this->root();
        [$business, $restaurant] = $this->makeTenant();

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

    public function test_root_can_assign_plan_and_expiration_from_actions(): void
    {
        $root = $this->root();
        [$business, $restaurant] = $this->makeTenant();
        $ia = Plan::where('slug', 'ia')->firstOrFail();

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.plan', $restaurant), [
                'plan_slug' => 'ia',
                'billing_cycle' => 'semiannual',
                'expires_at' => today()->addDays(180)->toDateString(),
            ])
            ->assertRedirect(route('admin.tenants.index'));

        $restaurant->refresh();

        $this->assertSame($ia->id, $restaurant->plan_id);
        $this->assertSame('semiannual', $restaurant->billing_cycle);
        $this->assertSame(today()->addDays(180)->toDateString(), $restaurant->expires_at->toDateString());

        $this->assertDatabaseHas('tenant_events', [
            'business_id' => $business->id,
            'type' => 'plan_changed',
        ]);

        $this->actingAs($root)
            ->get(route('admin.tenants.index'))
            ->assertOk()
            ->assertSee('Cambio de plan');
    }

    public function test_root_can_resync_evolution_webhook(): void
    {
        $root = $this->root();
        [$business, $restaurant] = $this->makeTenant();

        $restaurant->update([
            'whatsapp_provider' => 'evolution',
            'whatsapp_config' => [
                'instance' => 'inst-wh',
                'base_url' => 'https://evo.test',
                'api_key' => 'secret-evolution',
            ],
        ]);

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.whatsapp.webhook', $restaurant))
            ->assertRedirect(route('admin.tenants.index'))
            ->assertSessionHas('ok');

        $restaurant->refresh();

        $expectedUrl = route('webhooks.evolution', ['instance' => 'inst-wh']);
        $this->assertSame($expectedUrl, $restaurant->whatsapp_config['webhook_url']);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/webhook/set/inst-wh'));

        $this->assertDatabaseHas('tenant_events', [
            'business_id' => $business->id,
            'type' => 'webhook_resync',
        ]);
    }

    public function test_webhook_resync_failure_is_reported_and_logged(): void
    {
        $root = $this->root();
        [$business, $restaurant] = $this->makeTenant();

        $restaurant->update([
            'whatsapp_provider' => 'evolution',
            'whatsapp_config' => [
                'instance' => 'inst-wh-fail',
                'base_url' => 'https://evo-fail.test',
                'api_key' => 'secret-evolution',
            ],
        ]);

        Http::fake([
            'https://evo-fail.test/webhook/set/*' => Http::response(['message' => 'No autorizado'], 401),
        ]);

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.whatsapp.webhook', $restaurant))
            ->assertRedirect(route('admin.tenants.index'))
            ->assertSessionHasErrors('whatsapp');

        $this->assertDatabaseHas('tenant_events', [
            'business_id' => $business->id,
            'type' => 'error',
        ]);
    }

    public function test_root_can_reset_owner_access(): void
    {
        $root = $this->root();
        [$business, , $owner] = $this->makeTenant();

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.businesses.owner', $business), [
                'email' => 'nuevo.dueno@example.com',
                'password' => 'NuevaPass123!',
                'pin' => '8520',
            ])
            ->assertRedirect(route('admin.tenants.index'))
            ->assertSessionHas('ok');

        $owner->refresh();

        $this->assertSame('nuevo.dueno@example.com', $owner->email);
        $this->assertTrue(Hash::check('NuevaPass123!', $owner->password));
        $this->assertTrue(Hash::check('8520', $owner->pin_hash));

        $this->assertDatabaseHas('tenant_events', [
            'business_id' => $business->id,
            'type' => 'owner_access_reset',
        ]);
    }

    public function test_owner_reset_validates_email_uniqueness(): void
    {
        $root = $this->root();
        [$business, , $owner] = $this->makeTenant();

        User::query()->create([
            'business_id' => $business->id,
            'name' => 'Otro',
            'email' => 'tomado@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('1234'),
            'role' => User::ROLE_CASHIER,
            'active' => true,
        ]);

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.businesses.owner', $business), [
                'email' => 'tomado@example.com',
            ])
            ->assertSessionHasErrors('email');

        $this->assertNotSame('tomado@example.com', $owner->refresh()->email);
    }

    public function test_root_can_send_a_whatsapp_test_message(): void
    {
        $root = $this->root();
        [$business, $restaurant] = $this->makeTenant();

        $restaurant->update([
            'whatsapp' => '573001112233',
            'whatsapp_provider' => 'evolution',
            'whatsapp_config' => [
                'instance' => 'inst-test',
                'base_url' => 'https://evo.test',
                'api_key' => 'secret-evolution',
            ],
        ]);

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.whatsapp.test', $restaurant), [
                'to' => '573001112233',
            ])
            ->assertRedirect(route('admin.tenants.index'))
            ->assertSessionHas('ok');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/message/sendText/inst-test'));

        $this->assertDatabaseHas('tenant_events', [
            'business_id' => $business->id,
            'type' => 'whatsapp_test',
        ]);
    }

    public function test_delete_requires_explicit_confirmation(): void
    {
        $root = $this->root();
        [$business, $restaurant, $owner, $staff] = $this->makeTenant();

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->delete(route('admin.businesses.destroy', $business))
            ->assertRedirect(route('admin.tenants.index'))
            ->assertSessionHasErrors('confirm');

        $this->assertDatabaseHas('businesses', ['id' => $business->id]);
        $this->assertDatabaseHas('restaurants', ['id' => $restaurant->id]);
        $this->assertDatabaseHas('users', ['id' => $owner->id]);
        $this->assertDatabaseHas('users', ['id' => $staff->id]);

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->delete(route('admin.businesses.destroy', $business), ['confirm' => 'BORRAR'])
            ->assertSessionHasErrors('confirm');

        $this->assertDatabaseHas('businesses', ['id' => $business->id]);
    }

    public function test_root_can_delete_business_with_confirmation_and_cleans_related_data(): void
    {
        $root = $this->root();
        [$business, $restaurant, $owner, $staff] = $this->makeTenant();

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'tracking_token' => 'del-'.uniqid(),
            'order_number' => 'DEL-'.strtoupper(uniqid()),
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'subtotal' => 100,
            'delivery_fee' => 0,
            'total' => 100,
        ]);

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->delete(route('admin.businesses.destroy', $business), ['confirm' => 'ELIMINAR'])
            ->assertRedirect(route('admin.tenants.index'));

        $this->assertDatabaseMissing('businesses', ['id' => $business->id]);
        $this->assertDatabaseMissing('restaurants', ['id' => $restaurant->id]);
        $this->assertDatabaseMissing('users', ['id' => $owner->id]);
        $this->assertDatabaseMissing('users', ['id' => $staff->id]);
        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
    }

    public function test_non_root_cannot_delete_business(): void
    {
        [$business, , $owner] = $this->makeTenant();

        $this->actingAs($owner)
            ->delete(route('admin.businesses.destroy', $business), ['confirm' => 'ELIMINAR'])
            ->assertForbidden();

        $this->assertDatabaseHas('businesses', ['id' => $business->id]);
    }
}
