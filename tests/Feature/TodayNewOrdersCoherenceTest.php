<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TodayNewOrdersCoherenceTest extends TestCase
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
        ], $attributes));
    }

    private function user(Restaurant $restaurant, string $role = User::ROLE_OWNER): User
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

    private function order(Restaurant $restaurant, array $attributes = [], ?Carbon $createdAt = null): Order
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
            'subtotal' => 100,
            'delivery_fee' => 0,
            'total' => 100,
        ], $attributes));

        if ($createdAt !== null) {
            $order->forceFill(['created_at' => $createdAt])->save();
        }

        return $order;
    }

    public function test_board_badge_only_counts_new_orders_for_today(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);

        $oldA = $this->order($restaurant, ['status' => 'pending'], now()->subDay());
        $oldB = $this->order($restaurant, ['status' => 'pending'], now()->subDay());
        $todayPending = $this->order($restaurant, ['status' => 'pending']);

        $default = $this->actingAsUser($owner)->get(route('restaurant.operations.orders'));

        $default->assertOk()
            ->assertViewHas('pending', 1)
            ->assertViewHas('bucketCounts', fn (array $counts) => ($counts['review'] ?? null) === 1)
            ->assertSee($todayPending->order_number)
            ->assertDontSee($oldA->order_number)
            ->assertDontSee($oldB->order_number);

        // Al filtrar por ayer, los pendientes viejos quedan visibles sin
        // inflar el contador del día actual.
        $yesterday = $this->actingAsUser($owner)->get(route('restaurant.operations.orders', [
            'date' => now()->subDay()->toDateString(),
        ]));

        $yesterday->assertOk()
            ->assertViewHas('pending', 2)
            ->assertSee($oldA->order_number)
            ->assertSee($oldB->order_number)
            ->assertDontSee($todayPending->order_number);

        $all = $this->actingAsUser($owner)->get(route('restaurant.operations.orders', ['date' => 'all']));

        $all->assertOk()
            ->assertViewHas('pending', 3)
            ->assertSee($oldA->order_number)
            ->assertSee($oldB->order_number)
            ->assertSee($todayPending->order_number);
    }

    public function test_board_shows_zero_new_orders_when_only_old_pending_exists(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);

        $this->order($restaurant, ['status' => 'pending'], now()->subDays(3));
        $this->order($restaurant, ['status' => 'pending'], now()->subDays(5));

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertViewHas('pending', 0)
            ->assertViewHas('bucketCounts', fn (array $counts) => ($counts['review'] ?? null) === 0);
    }

    public function test_poll_pending_count_respects_the_selected_day(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);

        $this->order($restaurant, ['status' => 'pending'], now()->subDay());
        $todayPending = $this->order($restaurant, ['status' => 'pending']);

        $default = $this->actingAsUser($owner)->getJson(route('restaurant.orders.poll'));

        $default->assertOk()
            ->assertJsonPath('pending', 1)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('latest_order_id', $todayPending->id);

        $yesterday = $this->actingAsUser($owner)->getJson(route('restaurant.orders.poll', [
            'date' => now()->subDay()->toDateString(),
        ]));

        $yesterday->assertOk()
            ->assertJsonPath('pending', 1)
            ->assertJsonPath('count', 1);

        $all = $this->actingAsUser($owner)->getJson(route('restaurant.orders.poll', ['date' => 'all']));

        $all->assertOk()
            ->assertJsonPath('pending', 2)
            ->assertJsonPath('count', 2);
    }

    public function test_dashboard_new_orders_only_counts_today(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);

        $this->order($restaurant, ['status' => 'pending'], now()->subDay());
        $this->order($restaurant, ['status' => 'pending'], now()->subDays(2));
        $this->order($restaurant, ['status' => 'pending']);
        $this->order($restaurant, [
            'status' => 'paid',
            'payment_status' => 'paid',
            'paid_at' => now(),
            'total' => 120,
        ]);

        $this->actingAsUser($owner)
            ->get(route('restaurant.dashboard'))
            ->assertOk()
            ->assertViewHas('stats', function (array $stats) {
                return (int) $stats['new_orders'] === 1
                    && (int) $stats['orders'] === 2
                    && (float) $stats['sales'] === 120.0;
            });
    }

    public function test_dashboard_reports_no_new_orders_when_only_old_pending_exists(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);

        $this->order($restaurant, ['status' => 'pending'], now()->subDay());

        $this->actingAsUser($owner)
            ->get(route('restaurant.dashboard'))
            ->assertOk()
            ->assertViewHas('stats', function (array $stats) {
                return (int) $stats['new_orders'] === 0
                    && (int) $stats['orders'] === 0
                    && (float) $stats['sales'] === 0.0;
            });
    }

    public function test_day_range_respects_the_restaurant_timezone(): void
    {
        $restaurant = $this->restaurant([
            'whatsapp_config' => ['timezone' => 'Asia/Tokyo'],
        ]);

        $fixed = Carbon::parse('2026-03-10 15:00:00', 'Asia/Tokyo');

        $this->assertSame('2026-03-10', $restaurant->todayDateString($fixed));

        [$start, $end] = $restaurant->dayRange('2026-03-10');

        // Tokio (UTC+9) frente a la zona de la app (América/Bogotá, UTC-5).
        $this->assertSame('2026-03-09 10:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-10 09:59:59', $end->format('Y-m-d H:i:s'));
    }
}
