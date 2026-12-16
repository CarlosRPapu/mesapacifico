<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RestaurantSecurityAndDailySummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
        ]);
    }

    private function restaurant(array $attributes = []): Restaurant
    {
        $business = Business::query()->create([
            'name' => 'Negocio '.uniqid(),
            'slug' => 'negocio-'.uniqid(),
            'active' => true,
        ]);

        return Restaurant::query()->create(array_merge([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
        ], $attributes));
    }

    private function user(Restaurant $restaurant, string $role): User
    {
        return User::query()->create([
            'business_id' => $restaurant->business_id,
            'name' => ucfirst($role),
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('0000'),
            'role' => $role,
            'active' => true,
        ]);
    }

    private function order(Restaurant $restaurant, array $attributes = []): Order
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
            'subtotal' => 150,
            'delivery_fee' => 0,
            'total' => 150,
        ], $attributes));
    }

    private function product(Restaurant $restaurant): Product
    {
        $category = Category::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Platos',
        ]);

        return Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => $category->id,
            'name' => 'Producto',
            'price' => 100,
            'prep_minutes' => 10,
            'available' => true,
        ]);
    }

    private function actingAsUser(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    public function test_cashier_marks_sold_out_but_only_owner_edits_menu_and_payment_settings(): void
    {
        $restaurant = $this->restaurant();
        $cashier = $this->user($restaurant, 'cashier');
        $owner = $this->user($restaurant, 'owner');
        $product = $this->product($restaurant);

        $this->actingAsUser($cashier)
            ->get(route('restaurant.products'))
            ->assertOk();

        $this->actingAsUser($cashier)
            ->post(route('restaurant.products.store'), [
                'name' => 'Nuevo',
                'price' => 10,
                'prep_minutes' => 5,
            ])
            ->assertForbidden();

        // El cajero puede marcar agotado/ajustar stock, pero no crear platos.
        $this->actingAsUser($cashier)
            ->patch(route('restaurant.products.availability', $product))
            ->assertRedirect();
        $this->assertFalse($product->fresh()->available);

        $this->actingAsUser($cashier)
            ->put(route('restaurant.whatsapp.update'), ['payment_alias' => 'hack'])
            ->assertForbidden();

        $this->actingAsUser($owner)
            ->patch(route('restaurant.products.availability', $product))
            ->assertRedirect();

        $this->assertTrue($product->fresh()->available);
    }

    public function test_cancelling_requires_a_reason_and_records_audit_fields(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, 'owner');
        $order = $this->order($restaurant, ['status' => 'preparing']);
        $url = route('restaurant.operations.orders.status', $order->id);

        $this->actingAsUser($owner)
            ->patch($url, ['status' => 'cancelled'])
            ->assertSessionHasErrors('cancellation_reason');

        $this->assertSame('preparing', $order->fresh()->status);

        $this->actingAsUser($owner)
            ->patch($url, [
                'status' => 'cancelled',
                'cancellation_reason' => 'Cliente no contesta',
            ])
            ->assertRedirect();

        $order->refresh();

        $this->assertSame('cancelled', $order->status);
        $this->assertSame('Cliente no contesta', $order->cancellation_reason);
        $this->assertSame($owner->id, $order->cancelled_by);
        $this->assertNotNull($order->cancelled_at);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders.show', $order->id))
            ->assertOk()
            ->assertSee('Cliente no contesta')
            ->assertSee($owner->name);
    }

    public function test_status_change_returns_to_the_orders_list(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, 'owner');
        $order = $this->order($restaurant, ['status' => 'pending']);

        $this->actingAsUser($owner)
            ->from(route('restaurant.operations.orders'))
            ->patch(route('restaurant.operations.orders.status', $order->id), ['status' => 'preparing'])
            ->assertRedirect(route('restaurant.operations.orders'));

        $this->assertSame('preparing', $order->fresh()->status);
    }

    public function test_payment_validation_only_shows_for_new_pending_orders(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, 'owner');
        $pending = $this->order($restaurant, ['status' => 'pending', 'payment_status' => 'pending']);
        $preparing = $this->order($restaurant, ['status' => 'preparing', 'payment_status' => 'pending']);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders.show', $pending->id))
            ->assertOk()
            ->assertSee('Aprobar pago');

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders.show', $preparing->id))
            ->assertOk()
            ->assertDontSee('Aprobar pago');
    }

    public function test_orders_cannot_be_deleted(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, 'owner');
        $order = $this->order($restaurant);

        $this->actingAsUser($owner)
            ->delete(route('restaurant.operations.orders.show', $order->id))
            ->assertStatus(405);

        $this->assertDatabaseHas('orders', ['id' => $order->id]);
    }

    public function test_daily_summary_totals_transfer_cash_and_cancelled(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, 'owner');

        $this->order($restaurant, [
            'status' => 'paid',
            'payment_method' => 'transferencia',
            'total' => 150,
        ]);

        $this->order($restaurant, [
            'status' => 'paid',
            'payment_method' => 'efectivo',
            'total' => 200,
        ]);

        $this->order($restaurant, [
            'status' => 'paid',
            'payment_method' => null,
            'notes' => 'Pedido generado. Pago: transferencia',
            'total' => 50,
        ]);

        $this->order($restaurant, [
            'status' => 'cancelled',
            'payment_method' => 'efectivo',
            'total' => 300,
        ]);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertViewHas('todaySummary', function (array $summary) {
                return (float) $summary['transfer'] === 200.0
                    && (float) $summary['cash'] === 200.0
                    && (float) $summary['cancelled'] === 300.0;
            });
    }

    public function test_staff_can_correct_order_data_and_quantities(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, 'owner');
        $product = $this->product($restaurant);
        $product->update(['stock' => 5, 'is_available' => true, 'available' => true]);

        $extra = $this->product($restaurant);
        $extra->update(['name' => 'Extra', 'price' => 50, 'stock' => 4, 'is_available' => true, 'available' => true]);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'dine_in',
            'source' => 'whatsapp',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => 'Nombre equivocado',
            'customer_phone' => '3000000000',
            'subtotal' => 100,
            'delivery_fee' => 0,
            'total' => 100,
        ]);

        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit_price' => 100,
            'quantity' => 1,
            'subtotal' => 100,
            'notes' => null,
        ]);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.operations.orders.update_details', $order->id), [
                'customer_name' => 'Corregido',
                'customer_phone' => '3001112233',
                'notes' => 'Ajuste del encargado',
                'items' => [
                    $item->id => ['quantity' => 3],
                ],
                'new_product_id' => $extra->id,
                'new_quantity' => 1,
            ])
            ->assertRedirect();

        $order->refresh();

        $this->assertSame('Corregido', $order->customer_name);
        $this->assertSame('3001112233', $order->customer_phone);
        $this->assertSame('Ajuste del encargado', $order->notes);
        $this->assertSame(3, (int) $order->items()->firstOrFail()->quantity);
        $this->assertCount(2, $order->items);
        $this->assertEqualsWithDelta(350.0, (float) $order->subtotal, 0.01);
        $this->assertEqualsWithDelta(350.0, (float) $order->total, 0.01);
        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertSame(3, (int) $extra->fresh()->stock);
    }

    public function test_owner_can_edit_product_stock_and_availability(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, 'owner');
        $product = $this->product($restaurant);

        $this->actingAsUser($owner)
            ->put(route('restaurant.products.update', $product), [
                'name' => $product->name,
                'description' => '',
                'price' => 100,
                'category_id' => $product->category_id,
                'prep_minutes' => 10,
                'stock' => 0,
                'available' => '1',
            ])
            ->assertRedirect();

        $product->refresh();

        $this->assertSame(0, (int) $product->stock);
        $this->assertTrue((bool) $product->is_sold_out);
        $this->assertFalse((bool) $product->is_available);
        $this->assertFalse((bool) $product->available);

        $this->actingAsUser($owner)
            ->put(route('restaurant.products.update', $product), [
                'name' => $product->name,
                'description' => '',
                'price' => 100,
                'category_id' => $product->category_id,
                'prep_minutes' => 10,
                'stock' => 5,
                'available' => '1',
            ])
            ->assertRedirect();

        $product->refresh();

        $this->assertSame(5, (int) $product->stock);
        $this->assertFalse((bool) $product->is_sold_out);

        $this->actingAsUser($owner)
            ->put(route('restaurant.products.update', $product), [
                'name' => $product->name,
                'description' => '',
                'price' => 100,
                'category_id' => $product->category_id,
                'prep_minutes' => 10,
                'stock' => 5,
                'available' => '0',
            ])
            ->assertRedirect();

        $this->assertFalse((bool) $product->fresh()->available);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.products.stock', $product), ['stock' => 7])
            ->assertRedirect();

        $product->refresh();

        $this->assertSame(7, (int) $product->stock);
        $this->assertTrue((bool) $product->is_available);
        $this->assertTrue((bool) $product->available);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.products.availability', $product))
            ->assertRedirect();

        $this->assertFalse((bool) $product->fresh()->is_available);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.products.restore'))
            ->assertRedirect();

        $product->refresh();

        $this->assertTrue((bool) $product->is_available);
        $this->assertTrue((bool) $product->available);
        $this->assertFalse((bool) $product->is_sold_out);
    }
}
