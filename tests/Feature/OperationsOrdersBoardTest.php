<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use App\Services\WhatsApp\Drivers\EvolutionDriver;
use App\Services\WhatsAppNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class OperationsOrdersBoardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.auto_notify' => true,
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
            'subtotal' => 100,
            'delivery_fee' => 20,
            'total' => 120,
        ], $attributes));
    }

    private function actingAsUser(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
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

    public function test_board_groups_orders_by_status_and_highlights_pending_for_review(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);

        $pending = $this->order($restaurant, ['status' => 'pending']);
        $preparing = $this->order($restaurant, ['status' => 'preparing']);
        $onTheWay = $this->order($restaurant, ['status' => 'ready']);
        $delivered = $this->order($restaurant, ['status' => 'delivered']);

        $response = $this->actingAsUser($owner)->get(route('restaurant.operations.orders'));

        $response->assertOk()
            ->assertSee('En revisión / Pendiente')
            ->assertSee('En preparación')
            ->assertSee('En camino')
            ->assertSee('Entregado')
            ->assertSee('Requieren revisión')
            ->assertSee('Requiere revisión')
            ->assertSee('needs-review', false)
            ->assertSee($pending->order_number)
            ->assertSee($preparing->order_number)
            ->assertSee($onTheWay->order_number)
            ->assertSee($delivered->order_number);
    }

    public function test_board_wires_auto_refresh_polling_and_new_order_toast(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $this->order($restaurant);

        $response = $this->actingAsUser($owner)->get(route('restaurant.operations.orders'));

        $response->assertOk()
            ->assertSee('data-orders-root', false)
            ->assertSee('data-latest-order-id', false)
            ->assertSee('data-latest-update', false)
            ->assertSee('new-orders-toast', false)
            ->assertSee('new-orders-refresh', false)
            ->assertSee('/app/pedidos/poll', false)
            ->assertSee('scheduleNextPoll', false)
            ->assertSee('POLL_BASE', false)
            ->assertSee('visibilitychange', false);
    }

    public function test_header_shows_sound_alert_toggle_persisted_in_local_storage(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $this->order($restaurant);

        $response = $this->actingAsUser($owner)->get(route('restaurant.operations.orders'));

        $response->assertOk()
            ->assertSee('id="sound-toggle"', false)
            ->assertSee('data-sound-label', false)
            ->assertSee('restaurant_orders_sound', false)
            ->assertSee('localStorage', false)
            ->assertSee('Silenciar aviso sonoro de pedidos nuevos', false);
    }

    public function test_header_uses_one_compact_toggle_without_duplicate_pause_tiles(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $this->order($restaurant);

        $response = $this->actingAsUser($owner)->get(route('restaurant.operations.orders'));

        $response->assertOk()
            ->assertSee('service-toggle', false)
            ->assertSee('Pausar pedidos (incluye domicilio)', false)
            ->assertSee('Pedidos activos')
            ->assertDontSee('Pausar domicilio')
            ->assertDontSee('service-tile', false);
    }

    public function test_poll_reports_pending_count_and_latest_order_identifiers(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);

        $first = $this->order($restaurant, ['status' => 'pending']);
        $this->order($restaurant, ['status' => 'pending']);
        $this->order($restaurant, ['status' => 'preparing']);
        $this->order($restaurant, ['status' => 'cancelled']);
        $latestActive = $this->order($restaurant, ['status' => 'ready']);

        $response = $this->actingAsUser($owner)->getJson(route('restaurant.orders.poll'));

        $response->assertOk()
            ->assertJsonPath('pending', 2)
            ->assertJsonPath('count', 4)
            ->assertJsonPath('latest_order_id', $latestActive->id)
            ->assertJsonPath('reception_state', 'open')
            ->assertJsonPath('reception_source', 'schedule');

        $this->assertNotSame('', (string) $response->json('latest_update'));
        $this->assertGreaterThan($first->id, (int) $response->json('latest_order_id'));
    }

    public function test_status_change_to_preparing_notifies_customer_once_with_tracking_link(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $wa = $this->waMock();
        $order = $this->order($restaurant);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.operations.orders.status', $order->id), ['status' => 'preparing'])
            ->assertRedirect();

        $this->assertSame('preparing', $order->fresh()->status);

        $wa->shouldHaveReceived('notifyStatusChange')->withArgs(function ($notifiedOrder, $status) use ($order) {
            return $notifiedOrder instanceof Order
                && $notifiedOrder->id === $order->id
                && $status === 'preparing';
        })->once();

        $driver = Mockery::mock(EvolutionDriver::class);
        $captured = null;
        $driver->shouldReceive('send')->andReturnUsing(function ($to, $message) use (&$captured) {
            $captured = $message;

            return ['driver' => 'evolution', 'success' => true, 'delivered' => true, 'status' => 'sent'];
        });

        $service = new WhatsAppNotificationService($driver);
        $service->notifyStatusChange($order->fresh('restaurant'), 'preparing');

        $this->assertNotNull($captured);
        $this->assertStringContainsString('en preparación', $captured);
        $this->assertStringContainsString('/pedido/'.$order->order_number, $captured);
    }

    public function test_status_change_to_ready_sends_progress_message_with_tracking_link(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $wa = $this->waMock();
        $order = $this->order($restaurant, ['status' => 'preparing']);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.operations.orders.status', $order->id), ['status' => 'ready'])
            ->assertRedirect();

        $this->assertSame('ready', $order->fresh()->status);

        $wa->shouldHaveReceived('notifyStatusChange')->withArgs(function ($notifiedOrder, $status) use ($order) {
            return $notifiedOrder instanceof Order
                && $notifiedOrder->id === $order->id
                && $status === 'ready';
        })->once();

        $driver = Mockery::mock(EvolutionDriver::class);
        $captured = null;
        $driver->shouldReceive('send')->andReturnUsing(function ($to, $message) use (&$captured) {
            $captured = $message;

            return ['driver' => 'evolution', 'success' => true, 'delivered' => true, 'status' => 'sent'];
        });

        $service = new WhatsAppNotificationService($driver);
        $service->notifyStatusChange($order->fresh('restaurant'), 'ready');

        $this->assertNotNull($captured);
        $this->assertStringContainsString('listo', $captured);
        $this->assertStringContainsString('/pedido/'.$order->order_number, $captured);
    }

    public function test_saving_the_same_status_does_not_resend_the_whatsapp_notice(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $wa = $this->waMock();
        $order = $this->order($restaurant);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.operations.orders.status', $order->id), ['status' => 'preparing'])
            ->assertRedirect();

        $this->actingAsUser($owner)
            ->patch(route('restaurant.operations.orders.status', $order->id), ['status' => 'preparing'])
            ->assertRedirect();

        $this->assertSame('preparing', $order->fresh()->status);
        $wa->shouldHaveReceived('notifyStatusChange')->once();
    }
}
