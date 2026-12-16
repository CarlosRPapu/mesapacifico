<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DailyClosingAndQuickRestockTest extends TestCase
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

    private function actingAsUser(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    private function order(Restaurant $restaurant, array $attributes = [], ?\DateTimeInterface $createdAt = null): Order
    {
        $order = Order::query()->create(array_merge([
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

        if ($createdAt !== null) {
            $order->created_at = $createdAt;
            $order->save();
        }

        return $order;
    }

    private function product(Restaurant $restaurant, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'name' => 'Producto '.uniqid(),
            'price' => 100,
            'prep_minutes' => 10,
            'available' => true,
        ], $attributes));
    }

    public function test_daily_closing_defaults_to_today_and_breaks_down_totals(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, 'owner');

        $this->order($restaurant, [
            'status' => 'delivered',
            'payment_method' => 'efectivo',
            'total' => 200,
            'delivery_fee' => 30,
        ]);

        $this->order($restaurant, [
            'status' => 'paid',
            'payment_method' => 'transferencia',
            'total' => 150,
            'delivery_fee' => 20,
        ]);

        $this->order($restaurant, [
            'status' => 'pending',
            'payment_method' => 'efectivo',
            'total' => 999,
            'delivery_fee' => 10,
        ]);

        $this->order($restaurant, [
            'status' => 'cancelled',
            'payment_method' => 'transferencia',
            'total' => 500,
            'delivery_fee' => 0,
        ]);

        // Pedido de otro día: no debe entrar en el cierre de hoy.
        $this->order($restaurant, [
            'status' => 'paid',
            'payment_method' => 'efectivo',
            'total' => 777,
            'delivery_fee' => 0,
        ], now()->subDay());

        $this->actingAsUser($owner)
            ->get(route('restaurant.closing'))
            ->assertOk()
            ->assertSee('Cierre del día')
            ->assertViewHas('closing', function (array $closing) {
                return (float) $closing['total_sold'] === 350.0
                    && (float) $closing['cash'] === 200.0
                    && (float) $closing['transfer'] === 150.0
                    && (float) $closing['delivery_fees'] === 50.0
                    && (int) $closing['confirmed'] === 2
                    && (int) $closing['cancelled'] === 1
                    && (int) $closing['review'] === 1
                    && (int) $closing['orders_total'] === 4;
            });
    }

    public function test_daily_closing_can_filter_by_another_date(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, 'owner');

        $this->order($restaurant, [
            'status' => 'delivered',
            'payment_method' => 'efectivo',
            'total' => 200,
        ]);

        $yesterday = now()->subDay();
        $this->order($restaurant, [
            'status' => 'paid',
            'payment_method' => 'transferencia',
            'total' => 777,
            'delivery_fee' => 15,
        ], $yesterday);

        $this->actingAsUser($owner)
            ->get(route('restaurant.closing', ['date' => $yesterday->toDateString()]))
            ->assertOk()
            ->assertViewHas('closing', function (array $closing) {
                return (float) $closing['total_sold'] === 777.0
                    && (float) $closing['cash'] === 0.0
                    && (float) $closing['transfer'] === 777.0
                    && (float) $closing['delivery_fees'] === 15.0
                    && (int) $closing['confirmed'] === 1
                    && (int) $closing['orders_total'] === 1;
            });
    }

    public function test_daily_closing_is_restricted_to_owner_and_cashier(): void
    {
        $restaurant = $this->restaurant();
        $waiter = $this->user($restaurant, 'waiter');
        $cashier = $this->user($restaurant, 'cashier');

        $this->actingAsUser($waiter)
            ->get(route('restaurant.closing'))
            ->assertForbidden();

        $this->actingAsUser($cashier)
            ->get(route('restaurant.closing'))
            ->assertOk();
    }

    public function test_reactivate_sold_out_clears_daily_stock_and_restores_availability(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, 'owner');

        $soldOut = $this->product($restaurant, ['stock' => 0, 'available' => true]);
        $available = $this->product($restaurant, ['stock' => 5, 'available' => true]);
        $disabled = $this->product($restaurant, ['stock' => null, 'available' => false]);

        $this->assertTrue((bool) $soldOut->fresh()->is_sold_out);
        $this->assertFalse((bool) $disabled->fresh()->is_available);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.products.reactivate'))
            ->assertRedirect()
            ->assertSessionHas('ok');

        $soldOut->refresh();
        $this->assertNull($soldOut->stock);
        $this->assertFalse((bool) $soldOut->is_sold_out);
        $this->assertTrue((bool) $soldOut->is_available);
        $this->assertTrue((bool) $soldOut->available);

        $disabled->refresh();
        $this->assertTrue((bool) $disabled->is_available);
        $this->assertTrue((bool) $disabled->available);

        // Un plato que seguía disponible conserva su stock.
        $available->refresh();
        $this->assertSame(5, (int) $available->stock);
        $this->assertTrue((bool) $available->is_available);
    }

    public function test_reactivate_sold_out_is_restricted_to_stock_roles(): void
    {
        $restaurant = $this->restaurant();
        $cashier = $this->user($restaurant, 'cashier');
        $waiter = $this->user($restaurant, 'waiter');
        $soldOut = $this->product($restaurant, ['stock' => 0, 'available' => true]);

        // El mesero no gestiona agotados ni stock.
        $this->actingAsUser($waiter)
            ->patch(route('restaurant.products.reactivate'))
            ->assertForbidden();

        $soldOut->refresh();
        $this->assertTrue((bool) $soldOut->is_sold_out);
        $this->assertSame(0, (int) $soldOut->stock);

        // El cajero (junto con el dueño) sí puede reactivar agotados.
        $this->actingAsUser($cashier)
            ->patch(route('restaurant.products.reactivate'))
            ->assertRedirect()
            ->assertSessionHas('ok');

        $soldOut->refresh();
        $this->assertFalse((bool) $soldOut->is_sold_out);
        $this->assertNull($soldOut->stock);
    }
}
