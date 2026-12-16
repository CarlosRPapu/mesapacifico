<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RestaurantOrdersHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
    }

    private function restaurant(): Restaurant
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

        return Restaurant::query()->create([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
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

    private function order(Restaurant $restaurant, Carbon $createdAt, array $attributes = []): Order
    {
        $order = Order::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'delivered',
            'payment_status' => 'paid',
            'customer_name' => 'Cliente '.uniqid(),
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle Falsa 123',
            'subtotal' => 100,
            'delivery_fee' => 0,
            'total' => 100,
        ], $attributes));

        $order->forceFill(['created_at' => $createdAt])->save();

        return $order;
    }

    private function getOrders(User $user, array $params = []): TestResponse
    {
        return $this->actingAs($user)
            ->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->get(route('restaurant.operations.orders', $params));
    }

    public function test_orders_default_to_today_with_pagination_and_day_summary(): void
    {
        $restaurant = $this->restaurant();
        $user = $this->owner($restaurant);

        $today = now()->startOfDay()->addHours(12);

        for ($i = 1; $i <= 25; $i++) {
            $this->order($restaurant, $today->copy()->addMinutes($i));
        }

        $yesterdayOrder = $this->order($restaurant, now()->subDay()->startOfDay()->addHours(12));

        $response = $this->getOrders($user);

        $response->assertOk();

        $response->assertViewHas('orders', function ($orders) {
            return $orders instanceof LengthAwarePaginator
                && $orders->total() === 25
                && $orders->count() === 20
                && $orders->currentPage() === 1
                && $orders->lastPage() === 2;
        });

        $response->assertViewHas('daySummaries', function (array $summaries) {
            $today = now()->toDateString();

            return ($summaries[$today]['count'] ?? null) === 25
                && abs(($summaries[$today]['total'] ?? 0) - 2500.0) < 0.01;
        });

        $response->assertDontSee($yesterdayOrder->order_number);

        $pageTwo = $this->getOrders($user, ['page' => 2]);

        $pageTwo->assertOk();
        $pageTwo->assertViewHas('orders', function ($orders) {
            return $orders instanceof LengthAwarePaginator
                && $orders->total() === 25
                && $orders->count() === 5
                && $orders->currentPage() === 2;
        });
    }

    public function test_orders_can_be_filtered_by_a_specific_date(): void
    {
        $restaurant = $this->restaurant();
        $user = $this->owner($restaurant);

        $yesterday = now()->subDay()->startOfDay();
        $today = now()->startOfDay();

        $yesterdayOrders = collect([
            $this->order($restaurant, $yesterday->copy()->addHours(10)),
            $this->order($restaurant, $yesterday->copy()->addHours(11)),
            $this->order($restaurant, $yesterday->copy()->addHours(12)),
        ]);

        $todayOrder = $this->order($restaurant, $today->copy()->addHours(12));

        $response = $this->getOrders($user, [
            'date' => $yesterday->toDateString(),
        ]);

        $response->assertOk();
        $response->assertViewHas('orders', function ($orders) {
            return $orders instanceof LengthAwarePaginator
                && $orders->total() === 3
                && $orders->count() === 3;
        });
        $response->assertViewHas('selectedDate', fn ($date) => $date?->toDateString() === $yesterday->toDateString());
        $response->assertViewHas('daySummaries', function (array $summaries) use ($yesterday) {
            return ($summaries[$yesterday->toDateString()]['count'] ?? null) === 3;
        });

        foreach ($yesterdayOrders as $order) {
            $response->assertSee($order->order_number);
        }

        $response->assertDontSee($todayOrder->order_number);
    }

    public function test_orders_group_multiple_days_when_all_dates_selected(): void
    {
        $restaurant = $this->restaurant();
        $user = $this->owner($restaurant);

        $today = now()->startOfDay();
        $yesterday = now()->subDay()->startOfDay();

        $todayOrder = $this->order($restaurant, $today->copy()->addHours(12));
        $yesterdayOrder = $this->order($restaurant, $yesterday->copy()->addHours(12));

        $response = $this->getOrders($user, ['date' => 'all']);

        $response->assertOk();
        $response->assertViewHas('orders', function ($orders) {
            return $orders instanceof LengthAwarePaginator && $orders->total() === 2;
        });
        $response->assertViewHas('allDates', true);
        $response->assertViewHas('daySummaries', function (array $summaries) use ($today, $yesterday) {
            return ($summaries[$today->toDateString()]['count'] ?? null) === 1
                && ($summaries[$yesterday->toDateString()]['count'] ?? null) === 1;
        });

        $response->assertSee($todayOrder->order_number);
        $response->assertSee($yesterdayOrder->order_number);
        $response->assertSee($today->format('d/m/Y'));
        $response->assertSee($yesterday->format('d/m/Y'));
    }

    public function test_orders_can_be_searched_by_code_or_customer(): void
    {
        $restaurant = $this->restaurant();
        $user = $this->owner($restaurant);

        $today = now()->startOfDay()->addHours(12);

        $target = $this->order($restaurant, $today, ['customer_name' => 'María Búsqueda']);
        $other = $this->order($restaurant, $today->copy()->addMinutes(5), ['customer_name' => 'Otro Cliente']);

        $byCustomer = $this->getOrders($user, [
            'search' => 'María Búsqueda',
        ]);

        $byCustomer->assertOk();
        $byCustomer->assertViewHas('orders', fn ($orders) => $orders->total() === 1 && $orders->count() === 1);
        $byCustomer->assertSee($target->order_number);
        $byCustomer->assertDontSee($other->order_number);

        $byCode = $this->getOrders($user, [
            'search' => $other->order_number,
        ]);

        $byCode->assertOk();
        $byCode->assertViewHas('orders', fn ($orders) => $orders->total() === 1 && $orders->count() === 1);
        $byCode->assertSee($other->order_number);
        $byCode->assertDontSee($target->order_number);
    }
}
