<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use App\Services\WhatsAppNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DeliveryCartZonesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
        ]);

        $this->mock(WhatsAppNotificationService::class, function ($mock) {
            $mock->shouldReceive('send')->andReturn(['success' => false, 'driver' => 'wa_me'])->byDefault();
            $mock->shouldReceive('notifyOrderReceived')->andReturn(['success' => false])->byDefault();
            $mock->shouldReceive('notifyStatusChange')->andReturn(['success' => false])->byDefault();
        });
    }

    private function restaurant(array $attributes = []): Restaurant
    {
        $business = Business::query()->create([
            'name' => 'Negocio '.uniqid(),
            'slug' => 'negocio-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ]);

        Subscription::query()->create([
            'business_id' => $business->id,
            'plan_name' => 'basic',
            'billing_cycle' => 'monthly',
            'amount' => 0,
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addDays(30)->toDateString(),
            'status' => 'active',
        ]);

        return Restaurant::query()->create(array_merge([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
            'whatsapp' => '+573001112233',
            'phone' => '+573004445566',
        ], $attributes));
    }

    private function product(Restaurant $restaurant, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => 'Producto',
            'description' => '',
            'price' => 10000.0,
            'available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 0,
            'sort_order' => 0,
        ], $attributes));
    }

    private function zone(Restaurant $restaurant, array $attributes = []): Zone
    {
        return Zone::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 2500,
            'estimated_minutes' => 20,
            'active' => true,
        ], $attributes));
    }

    private function owner(Restaurant $restaurant): User
    {
        return User::query()->create([
            'business_id' => $restaurant->business_id,
            'name' => 'Owner',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('1234'),
            'role' => User::ROLE_OWNER,
            'active' => true,
        ]);
    }

    private function actingAsOwner(User $owner): static
    {
        return $this->actingAs($owner)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    public function test_delivery_page_renders_cart_controls_and_only_active_zones(): void
    {
        $restaurant = $this->restaurant();
        $other = $this->restaurant();
        $product = $this->product($restaurant, ['name' => 'Encocado de camarón']);

        $this->zone($restaurant, ['name' => 'Centro']);
        $this->zone($restaurant, ['name' => 'Zona inactiva', 'active' => false]);
        $this->zone($other, ['name' => 'Zona ajena']);

        $this->get(route('order.flow.delivery.show', $restaurant))
            ->assertOk()
            ->assertSee('Encocado de camarón')
            ->assertSee('deliveryCart')
            ->assertSee('Centro')
            ->assertDontSee('Zona inactiva')
            ->assertDontSee('Zona ajena')
            ->assertSee('data-add-product="'.$product->id.'"', false);
    }

    public function test_delivery_page_exposes_zone_fee_and_product_detail_for_cart(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant, [
            'name' => 'Encocado de camarón',
            'description' => 'Camarones frescos en leche de coco con arroz y patacón.',
            'price' => 12000,
        ]);
        $this->zone($restaurant, ['name' => 'Norte', 'delivery_fee' => 3500]);

        $this->get(route('order.flow.delivery.show', $restaurant))
            ->assertOk()
            ->assertSee('data-fee="3500"', false)
            ->assertSee('data-shipping', false)
            ->assertSee('deliveryProductDialog', false)
            ->assertSee('data-open-delivery-product="'.$product->id.'"', false)
            ->assertSee('Camarones frescos en leche de coco con arroz y patacón.');
    }

    public function test_delivery_order_ignores_tampered_delivery_fee_and_uses_zone_fee(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant, ['price' => 10000]);
        $zone = $this->zone($restaurant, ['delivery_fee' => 3500]);

        $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'delivery_fee' => 0,
            'total' => 10000,
            'idempotency_key' => 'delivery-tampered-fee',
        ])->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();

        $this->assertEqualsWithDelta(3500, (float) $order->delivery_fee, 0.01);
        $this->assertEqualsWithDelta(13500, (float) $order->total, 0.01);
    }

    public function test_delivery_order_sums_zone_fee_into_total(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant, ['price' => 10000]);
        $zone = $this->zone($restaurant, ['delivery_fee' => 2500]);

        $response = $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'delivery-cart-total',
        ]);

        $response->assertCreated();

        $data = $response->json();
        $this->assertEqualsWithDelta(22500, $data['total'], 0.01);
        $this->assertEqualsWithDelta(2500, $data['delivery_fee'], 0.01);

        $order = Order::query()->latest('id')->firstOrFail();
        $this->assertSame($restaurant->id, $order->restaurant_id);
        $this->assertSame($zone->id, $order->zone_id);
        $this->assertEqualsWithDelta(20000, (float) $order->subtotal, 0.01);
        $this->assertEqualsWithDelta(2500, (float) $order->delivery_fee, 0.01);
        $this->assertEqualsWithDelta(22500, (float) $order->total, 0.01);
    }

    public function test_delivery_rejects_zone_from_another_restaurant(): void
    {
        $restaurant = $this->restaurant();
        $other = $this->restaurant();
        $product = $this->product($restaurant);
        $foreignZone = $this->zone($other, ['name' => 'Ajena', 'delivery_fee' => 99999]);

        $response = $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $foreignZone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'delivery-foreign-zone',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('zone_id');
        $this->assertStringContainsString('no pertenece', (string) $response->json('errors.zone_id.0'));
        $this->assertSame(0, Order::query()->count());
    }

    public function test_delivery_rejects_inactive_zone(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);
        $inactive = $this->zone($restaurant, ['active' => false]);

        $response = $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $inactive->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'delivery-inactive-zone',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('zone_id');
        $this->assertStringContainsString('no está activa', (string) $response->json('errors.zone_id.0'));
        $this->assertSame(0, Order::query()->count());
    }

    public function test_delivery_requires_zone_in_spanish(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);

        $response = $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'idempotency_key' => 'delivery-no-zone',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('zone_id');
        $message = (string) $response->json('errors.zone_id.0');
        $this->assertStringContainsString('zona de entrega', $message);
        $this->assertStringNotContainsString('validation.', $message);
    }

    public function test_owner_can_create_update_and_delete_delivery_zones(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->post(route('restaurant.zones.store'), [
                'name' => 'Centro',
                'delivery_fee' => 3000,
                'estimated_minutes' => 20,
                'active' => 1,
            ])
            ->assertRedirect(route('restaurant.more'));

        $this->assertDatabaseHas('zones', [
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 3000,
            'active' => true,
        ]);

        $zone = Zone::query()->where('restaurant_id', $restaurant->id)->firstOrFail();

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.zones.update', $zone), [
                'name' => 'Centro ampliado',
                'delivery_fee' => 4500,
                'estimated_minutes' => 25,
                'active' => 1,
            ])
            ->assertRedirect(route('restaurant.more'));

        $zone->refresh();
        $this->assertSame('Centro ampliado', $zone->name);
        $this->assertEqualsWithDelta(4500, (float) $zone->delivery_fee, 0.01);
        $this->assertTrue($zone->active);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->delete(route('restaurant.zones.destroy', $zone))
            ->assertRedirect(route('restaurant.more'));

        $this->assertDatabaseMissing('zones', ['id' => $zone->id]);
    }

    public function test_zone_validation_messages_are_in_spanish(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);

        $response = $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->post(route('restaurant.zones.store'), [
                'name' => '',
                'delivery_fee' => 'no-es-numero',
            ]);

        $response->assertSessionHasErrors(['name', 'delivery_fee']);

        $messages = collect(session('errors')->all())->flatten();

        foreach ($messages as $message) {
            $this->assertStringNotContainsString('validation.', $message);
        }

        $this->assertStringContainsString('obligatorio', (string) collect(session('errors')->get('name'))->first());
        $this->assertStringContainsString('número', (string) collect(session('errors')->get('delivery_fee'))->first());
    }

    public function test_owner_cannot_manage_another_restaurants_zone(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);
        $other = $this->restaurant();
        $foreign = $this->zone($other, ['name' => 'Ajena']);

        $this->actingAsOwner($owner)
            ->put(route('restaurant.zones.update', $foreign), [
                'name' => 'Hackeada',
                'delivery_fee' => 1,
                'active' => 1,
            ])
            ->assertNotFound();

        $this->actingAsOwner($owner)
            ->delete(route('restaurant.zones.destroy', $foreign))
            ->assertNotFound();

        $this->assertDatabaseHas('zones', ['id' => $foreign->id, 'name' => 'Ajena']);
    }
}
