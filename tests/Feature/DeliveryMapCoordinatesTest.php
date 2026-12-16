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

class DeliveryMapCoordinatesTest extends TestCase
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

    public function test_delivery_page_includes_leaflet_map_and_location_controls(): void
    {
        $restaurant = $this->restaurant(['latitude' => 4.7110, 'longitude' => -74.0721]);
        $this->product($restaurant);
        $this->zone($restaurant);

        $this->get(route('order.flow.delivery.show', $restaurant))
            ->assertOk()
            ->assertSee('leaflet@1.9.4', false)
            ->assertSee('id="deliveryMap"', false)
            ->assertSee('Buscar en mapa')
            ->assertSee('Mi ubicación')
            ->assertSee('Marcar punto en el mapa')
            ->assertSee('deliveryProductDialog', false)
            ->assertSee('data-restaurant-lat="4.711"', false)
            ->assertSee('data-restaurant-lng="-74.0721"', false);
    }

    public function test_delivery_requires_confirmed_map_location_with_spanish_message(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);
        $zone = $this->zone($restaurant);

        $response = $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'delivery_latitude' => null,
            'delivery_longitude' => null,
            'idempotency_key' => 'delivery-no-map-point',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['delivery_latitude', 'delivery_longitude']);

        $message = (string) $response->json('errors.delivery_latitude.0');
        $this->assertStringContainsString('Marca tu ubicación en el mapa', $message);
        $this->assertStringNotContainsString('validation.', $message);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_delivery_order_saves_map_coordinates_and_reference(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);
        $zone = $this->zone($restaurant);

        $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Avenida La Playa 123',
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'delivery_reference' => 'Avenida La Playa, barrio Centro',
            'idempotency_key' => 'delivery-map-save',
        ])->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();

        $this->assertEqualsWithDelta(4.7110, (float) $order->delivery_latitude, 0.0000001);
        $this->assertEqualsWithDelta(-74.0721, (float) $order->delivery_longitude, 0.0000001);
        $this->assertSame('Avenida La Playa, barrio Centro', $order->delivery_reference);
        $this->assertSame('Avenida La Playa 123', $order->customer_address);
    }

    public function test_delivery_rejects_out_of_range_latitude_in_spanish(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);
        $zone = $this->zone($restaurant);

        $response = $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'delivery_latitude' => 120,
            'delivery_longitude' => -74.0721,
            'idempotency_key' => 'delivery-map-bad-lat',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('delivery_latitude');
        $message = (string) $response->json('errors.delivery_latitude.0');
        $this->assertStringContainsString('latitud', $message);
        $this->assertStringNotContainsString('validation.', $message);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_delivery_rejects_invalid_longitude_in_spanish(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);
        $zone = $this->zone($restaurant);

        $response = $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'delivery_latitude' => 4.7,
            'delivery_longitude' => 500,
            'idempotency_key' => 'delivery-map-bad-lng',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('delivery_longitude');
        $message = (string) $response->json('errors.delivery_longitude.0');
        $this->assertStringContainsString('longitud', $message);
        $this->assertStringNotContainsString('validation.', $message);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_owner_can_configure_restaurant_map_coordinates(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.profile.update'), [
                'name' => 'Mi restaurante',
                'status' => 'open',
                'latitude' => 4.7110,
                'longitude' => -74.0721,
            ])
            ->assertRedirect(route('restaurant.more'));

        $restaurant->refresh();
        $this->assertEqualsWithDelta(4.7110, (float) $restaurant->latitude, 0.0000001);
        $this->assertEqualsWithDelta(-74.0721, (float) $restaurant->longitude, 0.0000001);
    }

    public function test_restaurant_coordinate_validation_is_in_spanish(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);

        $response = $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.profile.update'), [
                'name' => 'Mi restaurante',
                'status' => 'open',
                'latitude' => 999,
                'longitude' => -74.0721,
            ]);

        $response->assertSessionHasErrors('latitude');

        $message = (string) collect(session('errors')->get('latitude'))->first();
        $this->assertStringContainsString('latitud', $message);
        $this->assertStringNotContainsString('validation.', $message);
    }

    public function test_restaurant_order_panel_shows_google_maps_link_for_coordinates(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Avenida La Playa 123',
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'delivery_reference' => 'Avenida La Playa, barrio Centro',
            'subtotal' => 10000,
            'delivery_fee' => 2500,
            'total' => 12500,
        ]);

        $this->actingAsOwner($owner)
            ->get(route('restaurant.operations.orders.show', $order))
            ->assertOk()
            ->assertSee('Abrir coordenadas en Google Maps')
            ->assertSee('Avenida La Playa, barrio Centro')
            ->assertSee('google.com/maps/search', false)
            ->assertSee('4.711', false)
            ->assertSee('-74.0721', false);
    }
}
