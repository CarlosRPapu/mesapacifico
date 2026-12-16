<?php

namespace Tests\Feature;

use App\Http\Controllers\Restaurant\OrderController;
use App\Models\Business;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Models\Zone;
use App\Services\WhatsAppNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class OrderStockAndDeliveryNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
    }

    private function restaurant(array $attributes = []): Restaurant
    {
        $business = Business::query()->create([
            'name' => 'Negocio '.uniqid(),
            'slug' => 'negocio-'.uniqid(),
            'active' => true,
        ]);

        \App\Models\Subscription::query()->create([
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
            'whatsapp' => '+5491111111111',
            'phone' => '+5491199999999',
        ], $attributes));
    }

    private function product(Restaurant $restaurant, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => 'Producto',
            'description' => '',
            'price' => 100.0,
            'available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 0,
            'sort_order' => 0,
        ], $attributes));
    }

    private function table(Restaurant $restaurant): RestaurantTable
    {
        return RestaurantTable::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Mesa 1',
            'code' => 'M1',
            'token' => 'table-token-'.uniqid(),
            'active' => true,
        ]);
    }

    private function owner(Restaurant $restaurant): User
    {
        return User::query()->create([
            'business_id' => $restaurant->business_id,
            'name' => 'Owner',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => bcrypt('0000'),
            'role' => 'owner',
            'active' => true,
        ]);
    }

    private function deliveryOrder(Restaurant $restaurant, array $attributes = []): Order
    {
        return Order::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => 'Juan',
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle Falsa 123',
            'subtotal' => 100,
            'delivery_fee' => 50,
            'total' => 150,
        ], $attributes));
    }

    private function waMock(): MockInterface
    {
        $wa = Mockery::mock(WhatsAppNotificationService::class);
        $wa->shouldReceive('notifyStatusChange')->andReturn(['success' => true])->byDefault();
        $wa->shouldReceive('notifyOrderReceived')->andReturn(['success' => true])->byDefault();
        $wa->shouldReceive('send')->andReturn(['success' => true])->byDefault();
        $this->app->instance(WhatsAppNotificationService::class, $wa);

        return $wa;
    }

    public function test_dine_in_discounts_stock_and_marks_sold_out_at_zero(): void
    {
        $restaurant = $this->restaurant();
        $table = $this->table($restaurant);
        $product = $this->product($restaurant, ['stock' => 2]);
        $this->waMock();

        $response = $this->postJson('/pedidos/dine_in/'.$table->token, [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ]);

        $response->assertCreated();
        $this->assertSame(0, (int) $product->fresh()->stock);
        $this->assertTrue((bool) $product->fresh()->is_sold_out);
    }

    public function test_insufficient_stock_rejects_with_validation_and_does_not_discount(): void
    {
        $restaurant = $this->restaurant();
        $table = $this->table($restaurant);
        $product = $this->product($restaurant, ['stock' => 1]);
        $wa = $this->waMock();

        $response = $this->postJson('/pedidos/dine_in/'.$table->token, [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
        ]);

        $response->assertStatus(422);
        $this->assertSame(1, (int) $product->fresh()->stock);
        $this->assertFalse((bool) $product->fresh()->is_sold_out);
        $this->assertSame(0, Order::count());
        $wa->shouldNotHaveReceived('notifyStatusChange');
    }

    public function test_null_stock_is_not_tracked(): void
    {
        $restaurant = $this->restaurant();
        $table = $this->table($restaurant);
        $product = $this->product($restaurant, ['stock' => null]);
        $this->waMock();

        $this->postJson('/pedidos/dine_in/'.$table->token, [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
        ])->assertCreated();

        $this->assertNull($product->fresh()->stock);
    }

    public function test_delivery_idempotency_replay_returns_200_without_double_discount_or_double_aviso(): void
    {
        $restaurant = $this->restaurant();
        $zone = Zone::query()->create(['restaurant_id' => $restaurant->id, 'name' => 'Centro', 'delivery_fee' => 50, 'estimated_minutes' => 10, 'active' => true]);
        $product = $this->product($restaurant, ['stock' => 5]);
        $wa = $this->waMock();

        $payload = [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Cliente',
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'idem-1',
        ];

        $first = $this->postJson('/pedidos/delivery', $payload);
        $first->assertCreated();

        $this->assertSame('web', Order::first()->source);
        $this->assertSame(3, (int) $product->fresh()->stock);

        $second = $this->postJson('/pedidos/delivery', $payload);
        $second->assertOk();

        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Order::first()->items()->count());

        $wa->shouldNotHaveReceived('notifyStatusChange');
        $wa->shouldHaveReceived('notifyOrderReceived')->once();
        $wa->shouldHaveReceived('send')->once();
    }

    public function test_dine_in_idempotency_replay_returns_200_without_double_discount_or_double_aviso(): void
    {
        $restaurant = $this->restaurant();
        $table = $this->table($restaurant);
        $product = $this->product($restaurant, ['stock' => 3]);
        $wa = $this->waMock();

        $payload = [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'customer_phone' => '5491100000000',
            'idempotency_key' => 'dine-idem-1',
        ];

        $this->postJson('/pedidos/dine_in/'.$table->token, $payload)->assertCreated();
        $this->postJson('/pedidos/dine_in/'.$table->token, $payload)->assertOk();

        $this->assertSame(2, (int) $product->fresh()->stock);
        $this->assertSame(1, Order::count());
        $wa->shouldHaveReceived('notifyOrderReceived')->once();
        $wa->shouldNotHaveReceived('notifyStatusChange');
    }

    public function test_new_delivery_notifies_restaurant_owner_phone_via_whatsapp_service(): void
    {
        $restaurant = $this->restaurant(['whatsapp' => '+5491188888888', 'phone' => '+5491177777777']);
        $zone = Zone::query()->create(['restaurant_id' => $restaurant->id, 'name' => 'Norte', 'delivery_fee' => 100, 'estimated_minutes' => 20, 'active' => true]);
        $product = $this->product($restaurant, ['stock' => 5]);
        $wa = $this->waMock();

        $this->postJson('/pedidos/delivery', [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Juan',
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle Falsa 123',
            'idempotency_key' => 'idem-delivery-notify',
        ])->assertCreated();

        $wa->shouldHaveReceived('send')->withArgs(function ($rest, $to, $message, $context) use ($restaurant) {
            return $rest instanceof Restaurant
                && $rest->id === $restaurant->id
                && $to === '+5491188888888'
                && str_contains($message, 'Juan')
                && str_contains($message, 'Norte')
                && str_contains($message, 'pending')
                && str_contains($message, '/app/operacion/pedidos');
        })->once();

        $wa->shouldHaveReceived('notifyOrderReceived')->withArgs(function ($order) use ($restaurant) {
            return $order instanceof Order
                && $order->restaurant_id === $restaurant->id
                && $order->customer_phone === '5491100000000'
                && $order->status === 'pending';
        })->once();

        $wa->shouldNotHaveReceived('notifyStatusChange');
    }

    public function test_delivery_response_marks_whatsapp_sent_when_evolution_delivers(): void
    {
        $restaurant = $this->restaurant();
        $zone = Zone::query()->create(['restaurant_id' => $restaurant->id, 'name' => 'Centro', 'delivery_fee' => 50, 'estimated_minutes' => 10, 'active' => true]);
        $product = $this->product($restaurant, ['stock' => 5]);
        $wa = $this->waMock();
        $wa->shouldReceive('send')->andReturn(['success' => true, 'driver' => 'evolution'])->once();

        $this->postJson('/pedidos/delivery', [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Juan',
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'evolution-ok',
        ])->assertCreated()->assertJsonPath('whatsapp_sent', true);
    }

    public function test_delivery_response_allows_whatsapp_fallback_when_evolution_fails(): void
    {
        $restaurant = $this->restaurant();
        $zone = Zone::query()->create(['restaurant_id' => $restaurant->id, 'name' => 'Centro', 'delivery_fee' => 50, 'estimated_minutes' => 10, 'active' => true]);
        $product = $this->product($restaurant, ['stock' => 5]);
        $wa = $this->waMock();
        $wa->shouldReceive('send')->andReturn(['success' => false, 'driver' => 'evolution'])->once();

        $this->postJson('/pedidos/delivery', [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Juan',
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'evolution-fail',
        ])->assertCreated()->assertJsonPath('whatsapp_sent', false);
    }

    public function test_delivery_response_allows_whatsapp_fallback_when_provider_is_wa_me(): void
    {
        $restaurant = $this->restaurant();
        $zone = Zone::query()->create(['restaurant_id' => $restaurant->id, 'name' => 'Centro', 'delivery_fee' => 50, 'estimated_minutes' => 10, 'active' => true]);
        $product = $this->product($restaurant, ['stock' => 5]);
        $wa = $this->waMock();
        $wa->shouldReceive('send')->andReturn(['success' => true, 'driver' => 'wa_me'])->once();

        $this->postJson('/pedidos/delivery', [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Juan',
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'wa-me-driver',
        ])->assertCreated()->assertJsonPath('whatsapp_sent', false);
    }


    public function test_cancelling_order_restores_stock_once_without_duplicates(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant, ['stock' => 4, 'is_sold_out' => false]);
        $this->waMock();

        $business = $restaurant->business;

        $user = User::query()->create([
            'business_id' => $business->id,
            'name' => 'Owner',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => bcrypt('0000'),
            'role' => 'owner',
            'active' => true,
        ]);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'dine_in',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => null,
            'subtotal' => 100,
            'delivery_fee' => 0,
            'total' => 100,
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => 'Producto',
            'unit_price' => 100,
            'quantity' => 1,
            'subtotal' => 100,
            'notes' => null,
        ]);

        $session = ['pin_verified' => true, 'pin_verified_at' => now()->timestamp];
        $url = route('restaurant.operations.orders.status', $order->id);

        $this->actingAs($user)->withSession($session)
            ->patch($url, ['status' => 'cancelled', 'cancellation_reason' => 'Cliente canceló'])
            ->assertRedirect();

        $this->assertSame(5, (int) $product->fresh()->stock);

        $this->actingAs($user)->withSession($session)
            ->patch($url, ['status' => 'cancelled', 'cancellation_reason' => 'Cliente canceló'])
            ->assertRedirect();

        $this->assertSame(5, (int) $product->fresh()->stock);
        $this->assertTrue((bool) $product->fresh()->is_sold_out === false);
    }

    public function test_cancelling_clears_sold_out_when_units_recovered(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant, ['stock' => 0, 'is_sold_out' => true]);
        $this->waMock();

        $business = $restaurant->business;

        $user = User::query()->create([
            'business_id' => $business->id,
            'name' => 'Owner',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => bcrypt('0000'),
            'role' => 'owner',
            'active' => true,
        ]);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'dine_in',
            'source' => 'web',
            'status' => 'preparing',
            'payment_status' => 'pending',
            'subtotal' => 100,
            'delivery_fee' => 0,
            'total' => 100,
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => 'Producto',
            'unit_price' => 100,
            'quantity' => 1,
            'subtotal' => 100,
            'notes' => null,
        ]);

        $this->actingAs($user)->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->patch(route('restaurant.operations.orders.status', $order->id), ['status' => 'cancelled', 'cancellation_reason' => 'Cliente canceló'])
            ->assertRedirect();

        $this->assertSame(1, (int) $product->fresh()->stock);
        $this->assertFalse((bool) $product->fresh()->is_sold_out);
        $this->assertTrue((bool) $product->fresh()->is_available);
    }

    public function test_delivery_requires_customer_phone(): void
    {
        $restaurant = $this->restaurant();
        $zone = Zone::query()->create(['restaurant_id' => $restaurant->id, 'name' => 'Centro', 'delivery_fee' => 50, 'estimated_minutes' => 10, 'active' => true]);
        $product = $this->product($restaurant, ['stock' => 5]);
        $this->waMock();

        $this->postJson('/pedidos/delivery', [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Juan',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'missing-phone',
        ])->assertStatus(422)->assertJsonValidationErrors('customer_phone');

        $this->assertSame(0, Order::count());
    }

    public function test_delivery_normalizes_customer_phone_before_persisting(): void
    {
        $restaurant = $this->restaurant();
        $zone = Zone::query()->create(['restaurant_id' => $restaurant->id, 'name' => 'Centro', 'delivery_fee' => 50, 'estimated_minutes' => 10, 'active' => true]);
        $product = $this->product($restaurant, ['stock' => 5]);
        $this->waMock();

        $this->postJson('/pedidos/delivery', [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Juan',
            'customer_phone' => '+54 9 11 1234-5678',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'normalize-phone',
        ])->assertCreated();

        $this->assertSame('+5491112345678', Order::query()->firstOrFail()->customer_phone);
    }

    public function test_delivery_creation_survives_notification_failure(): void
    {
        $restaurant = $this->restaurant();
        $zone = Zone::query()->create(['restaurant_id' => $restaurant->id, 'name' => 'Centro', 'delivery_fee' => 50, 'estimated_minutes' => 10, 'active' => true]);
        $product = $this->product($restaurant, ['stock' => 5]);
        $wa = $this->waMock();
        $wa->shouldReceive('notifyOrderReceived')->andThrow(new \RuntimeException('evolution down'));

        $this->postJson('/pedidos/delivery', [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Juan',
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'notification-failure',
        ])->assertCreated();

        $this->assertSame(1, Order::count());
    }

    public function test_operations_transition_to_preparing_notifies_customer(): void
    {
        $restaurant = $this->restaurant();
        $wa = $this->waMock();
        $order = $this->deliveryOrder($restaurant);
        $user = $this->owner($restaurant);

        $this->actingAs($user)->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->patch(route('restaurant.operations.orders.status', $order->id), ['status' => 'preparing'])
            ->assertRedirect();

        $this->assertSame('preparing', $order->fresh()->status);

        $wa->shouldHaveReceived('notifyStatusChange')->withArgs(function ($notifiedOrder, $status) use ($order) {
            return $notifiedOrder instanceof Order
                && $notifiedOrder->id === $order->id
                && $status === 'preparing';
        })->once();
    }

    public function test_operations_transition_survives_notification_failure(): void
    {
        $restaurant = $this->restaurant();
        $wa = $this->waMock();
        $wa->shouldReceive('notifyStatusChange')->andThrow(new \RuntimeException('evolution down'));
        $order = $this->deliveryOrder($restaurant);
        $user = $this->owner($restaurant);

        $this->actingAs($user)->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->patch(route('restaurant.operations.orders.status', $order->id), ['status' => 'preparing'])
            ->assertRedirect();

        $this->assertSame('preparing', $order->fresh()->status);
    }

    public function test_restaurant_order_controller_update_notifies_customer(): void
    {
        $restaurant = $this->restaurant();
        $wa = $this->waMock();
        $order = $this->deliveryOrder($restaurant);
        $user = $this->owner($restaurant);

        $request = Request::create('/app/pedidos/'.$order->id, 'PATCH', ['status' => 'preparing']);
        $request->setUserResolver(fn () => $user);

        $response = app(OrderController::class)->update($request, $order);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('preparing', $order->fresh()->status);

        $wa->shouldHaveReceived('notifyStatusChange')->withArgs(function ($notifiedOrder, $status) use ($order) {
            return $notifiedOrder instanceof Order
                && $notifiedOrder->id === $order->id
                && $status === 'preparing';
        })->once();
    }

    public function test_created_order_with_customer_phone_triggers_automatic_notification(): void
    {
        $restaurant = $this->restaurant();
        $wa = $this->waMock();

        $order = $this->deliveryOrder($restaurant);

        $wa->shouldHaveReceived('notifyOrderReceived')->withArgs(function ($notifiedOrder) use ($order) {
            return $notifiedOrder instanceof Order
                && $notifiedOrder->id === $order->id
                && $notifiedOrder->customer_phone === '5491100000000'
                && $notifiedOrder->status === 'pending';
        })->once();
    }
}
