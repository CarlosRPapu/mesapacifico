<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\OrderRound;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\Subscription;
use App\Models\TableSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TableSessionRoundsTest extends TestCase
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
            'name' => 'Mesa Pacífico',
            'slug' => 'mesa-pacifico-'.uniqid(),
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
            'name' => 'Pargo frito',
            'description' => '',
            'price' => 12000.0,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
            'stock' => 10,
            'featured' => false,
            'prep_minutes' => 0,
            'sort_order' => 0,
        ], $attributes));
    }

    private function table(Restaurant $restaurant): RestaurantTable
    {
        return RestaurantTable::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Mesa 4',
            'code' => 'M4-'.uniqid(),
            'token' => 'mesa-token-'.uniqid(),
            'active' => true,
        ]);
    }

    private function user(Restaurant $restaurant, string $role = User::ROLE_WAITER): User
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

    private function actingAsStaff(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    public function test_two_diners_can_order_the_same_dish_in_parallel_without_overwriting_rounds(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);
        $table = $this->table($restaurant);
        $endpoint = route('order.flow.dine_in.rounds', $table->token);

        $first = $this->postJson($endpoint, [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'idempotency_key' => 'comensal-ana-1',
            'diner_alias' => 'Ana',
            'guest_token' => 'device-ana',
            'origin' => 'qr',
            'notes' => 'Sin cebolla',
        ]);

        $first->assertCreated()
            ->assertJsonPath('round.round_number', 1)
            ->assertJsonPath('round.diner_alias', 'Ana')
            ->assertJsonPath('round.origin', 'qr');

        $second = $this->postJson($endpoint, [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'idempotency_key' => 'comensal-luis-1',
            'diner_alias' => 'Luis',
            'guest_token' => 'device-luis',
            'origin' => 'nfc',
        ]);

        $second->assertCreated()
            ->assertJsonPath('round.round_number', 2)
            ->assertJsonPath('round.diner_alias', 'Luis')
            ->assertJsonPath('round.origin', 'nfc');

        $this->assertSame(2, OrderRound::query()->count());
        $this->assertSame(2, Order::query()->count());

        $rounds = OrderRound::query()->with('items')->orderBy('round_number')->get();

        $this->assertSame($rounds[0]->table_session_id, $rounds[1]->table_session_id);
        $this->assertSame(1, TableSession::query()->where('status', TableSession::STATUS_OPEN)->count());
        $this->assertSame($table->id, (int) TableSession::query()->firstOrFail()->restaurant_table_id);

        $this->assertSame('Pargo frito', $rounds[0]->items->first()->product_name);
        $this->assertSame(1, (int) $rounds[0]->items->first()->quantity);
        $this->assertSame(1, $rounds[0]->items->count());
        $this->assertSame('Pargo frito', $rounds[1]->items->first()->product_name);
        $this->assertSame(1, (int) $rounds[1]->items->first()->quantity);
        $this->assertSame(1, $rounds[1]->items->count());
        $this->assertSame('Sin cebolla', $rounds[0]->notes);
        $this->assertSame(8, (int) $product->fresh()->stock);

        $this->getJson(route('order.flow.dine_in.summary', $table->token))
            ->assertOk()
            ->assertJsonPath('account.rounds_count', 2)
            ->assertJsonPath('account.total', 24000)
            ->assertJsonPath('rounds.0.round_number', 1)
            ->assertJsonPath('rounds.1.round_number', 2);
    }

    public function test_repeated_idempotency_key_returns_same_round_and_does_not_duplicate_order_or_stock(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);
        $table = $this->table($restaurant);
        $endpoint = route('order.flow.dine_in.rounds', $table->token);

        $payload = [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'idempotency_key' => 'duplicate-round-key-1',
            'diner_alias' => 'Ana',
            'origin' => 'qr',
        ];

        $first = $this->postJson($endpoint, $payload);
        $first->assertCreated();

        $roundId = $first->json('round.id');
        $orderId = $first->json('order.id');
        $this->assertNotNull($roundId);
        $this->assertNotNull($orderId);
        $this->assertSame(8, (int) $product->fresh()->stock);

        $replay = $this->postJson($endpoint, $payload);
        $replay->assertOk()
            ->assertJsonPath('round.id', $roundId)
            ->assertJsonPath('order.id', $orderId)
            ->assertJsonPath('round.round_number', 1);

        $this->assertSame(1, OrderRound::query()->count());
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(8, (int) $product->fresh()->stock);
    }

    public function test_require_confirmation_round_can_be_accepted_from_kds_and_printed_in_configured_width(): void
    {
        $restaurant = $this->restaurant([
            'order_flow_mode' => 'require_confirmation',
            'command_output_mode' => 'hybrid',
            'ticket_paper_width' => '58mm',
            'show_prices_on_ticket' => false,
        ]);
        $product = $this->product($restaurant);
        $table = $this->table($restaurant);
        $waiter = $this->user($restaurant, User::ROLE_WAITER);

        $response = $this->postJson(route('order.flow.dine_in.rounds', $table->token), [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'idempotency_key' => 'confirm-round-1',
            'diner_alias' => 'Carla',
            'origin' => 'nfc',
        ])->assertCreated()
            ->assertJsonPath('round.requires_confirmation', true)
            ->assertJsonPath('round.confirmed_at', null);

        $round = OrderRound::query()->firstOrFail();
        $this->assertNull($round->confirmed_at);

        $this->actingAsStaff($waiter)
            ->post(route('restaurant.kds.confirm', $round->id))
            ->assertRedirect();

        $this->assertNotNull($round->fresh()->confirmed_at);

        $this->actingAsStaff($waiter)
            ->get(route('restaurant.kds.index'))
            ->assertOk()
            ->assertSee('Mesa 4')
            ->assertSee('Ronda #1')
            ->assertSee('Carla');

        $ticketResponse = $this->actingAsStaff($waiter)
            ->post(route('restaurant.kds.print', $round->id));

        $ticketResponse->assertOk()
            ->assertSee('58mm', false)
            ->assertSee('Ronda #1')
            ->assertSee('NFC')
            ->assertSee('Carla')
            ->assertSee('Pargo frito')
            ->assertDontSee('Total ronda');

        $this->assertSame(1, (int) $round->fresh()->print_count);
        $this->assertNotNull($round->fresh()->printed_at);
    }
}
