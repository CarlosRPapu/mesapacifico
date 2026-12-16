<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use App\Services\WhatsAppNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

/**
 * Suite de operación diaria: horario/pausa unificada, contador de nuevos sin
 * arrastre, estructura del panel y cierre del día. Valida la lógica operativa
 * sin revisión manual.
 */
class OperacionDiariaTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $sentWhatsAppMessages = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function restaurant(array $config = [], array $attributes = []): Restaurant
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
            'address' => 'Av. Principal 100',
            'phone' => '+5491199999999',
            'whatsapp' => '+5491111111111',
            'whatsapp_provider' => 'evolution',
            'whatsapp_config' => array_merge([
                'instance' => 'instOp',
                'base_url' => 'https://evo-op.example',
                'api_key' => 'secret-op',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ], $config),
        ], $attributes));
    }

    /**
     * @return array<int, array{enabled: bool, open: ?string, close: ?string}>
     */
    private function openingHours(string $open = '11:00', string $close = '14:00'): array
    {
        $hours = [];

        foreach (range(1, 7) as $iso) {
            $hours[$iso] = ['enabled' => true, 'open' => $open, 'close' => $close];
        }

        return $hours;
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
            'subtotal' => 100,
            'delivery_fee' => 0,
            'total' => 100,
        ], $attributes));

        if ($createdAt !== null) {
            $order->forceFill(['created_at' => $createdAt])->save();
        }

        return $order;
    }

    private function product(Restaurant $restaurant, string $name, float $price, int $sortOrder = 0): Product
    {
        return Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => $name,
            'description' => '',
            'price' => $price,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 0,
            'sort_order' => $sortOrder,
        ]);
    }

    private function zone(Restaurant $restaurant, string $name = 'Centro', float $fee = 25): Zone
    {
        return Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => $name,
            'delivery_fee' => $fee,
            'estimated_minutes' => 20,
            'active' => true,
        ]);
    }

    private function table(Restaurant $restaurant, string $token = 'token-mesa-1'): RestaurantTable
    {
        return RestaurantTable::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Mesa 1',
            'code' => 'MESA-'.uniqid(),
            'token' => $token,
            'active' => true,
        ]);
    }

    /**
     * Reemplaza el servicio de WhatsApp por un mock que registra los textos
     * enviados, para validar el canal de WhatsApp sin llamadas externas.
     */
    private function fakeWhatsApp(): void
    {
        $this->sentWhatsAppMessages = [];

        $wa = Mockery::mock(WhatsAppNotificationService::class);
        $wa->shouldReceive('restaurantProvider')->andReturn('evolution')->byDefault();
        $wa->shouldReceive('restaurantConfig')
            ->andReturnUsing(fn ($restaurant) => is_array($restaurant->getAttribute('whatsapp_config')) ? $restaurant->getAttribute('whatsapp_config') : [])
            ->byDefault();
        $wa->shouldReceive('normalizePhone')
            ->andReturnUsing(fn ($phone) => preg_replace('/\D+/', '', (string) $phone))
            ->byDefault();
        $wa->shouldReceive('notifyStatusChange')->andReturn(['success' => true])->byDefault();
        $wa->shouldReceive('notifyOrderReceived')->andReturn(['success' => true])->byDefault();
        $wa->shouldReceive('send')
            ->andReturnUsing(function ($restaurant, $to, $message, $context = []) {
                $this->sentWhatsAppMessages[] = (string) $message;

                return ['success' => true];
            })
            ->byDefault();

        $this->app->instance(WhatsAppNotificationService::class, $wa);
    }

    private function sendWhatsApp(int $restaurantId, string $text, string $messageId): void
    {
        $this->postJson('/webhooks/whatsapp/evolution/'.$restaurantId, [
            'event' => 'messages.upsert',
            'instance' => 'instOp',
            'data' => [
                'key' => [
                    'remoteJid' => '573001112233@s.whatsapp.net',
                    'fromMe' => false,
                    'id' => $messageId,
                ],
                'messageType' => 'conversation',
                'message' => ['conversation' => $text],
            ],
        ])->assertOk();
    }

    private function lastWhatsAppReply(): string
    {
        return $this->sentWhatsAppMessages === []
            ? ''
            : (string) end($this->sentWhatsAppMessages);
    }

    // ---------------------------------------------------------------------
    // 1. Horario y pausa unificada
    // ---------------------------------------------------------------------

    public function test_schedule_opens_and_pauses_automatically_with_simulated_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));

        $restaurant = $this->restaurant(['opening_hours' => $this->openingHours()]);
        $owner = $this->user($restaurant);

        $inside = $restaurant->orderReceptionState();
        $this->assertSame('open', $inside['state']);
        $this->assertFalse($inside['paused']);
        $this->assertSame('schedule', $inside['source']);
        $this->assertSame('Activo por horario', $inside['label']);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Pedidos activos')
            ->assertSee('Horario');

        Carbon::setTestNow(Carbon::parse('2026-12-09 15:00:00'));

        $outside = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('closed', $outside['state']);
        $this->assertTrue($outside['paused']);
        $this->assertSame('schedule', $outside['source']);
        $this->assertStringContainsString('Fuera de horario', (string) $outside['label']);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Pedidos pausados')
            ->assertSee('Fuera de horario');
    }

    public function test_manual_pause_and_resume_are_respected_until_next_schedule_change(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));

        $restaurant = $this->restaurant(['opening_hours' => $this->openingHours()]);
        $owner = $this->user($restaurant);

        $this->actingAsUser($owner)
            ->from(route('restaurant.operations.orders'))
            ->patch(route('restaurant.orders_pause'), ['paused' => 1, 'reason' => 'Cocina llena'])
            ->assertRedirect(route('restaurant.operations.orders'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertTrue($state['paused']);
        $this->assertSame('manual', $state['source']);

        // El ajuste manual puntual se respeta durante el turno.
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:30:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertTrue($state['paused']);
        $this->assertSame('manual', $state['source']);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Pedidos pausados')
            ->assertSee('Manual')
            ->assertSee('Cocina llena');

        // Pasado el cierre, el horario vuelve a tomar el control.
        Carbon::setTestNow(Carbon::parse('2026-12-09 14:05:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('closed', $state['state']);
        $this->assertSame('schedule', $state['source']);

        Carbon::setTestNow(Carbon::parse('2026-12-10 11:30:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('open', $state['state']);
        $this->assertFalse($state['paused']);
        $this->assertSame('schedule', $state['source']);
    }

    public function test_manual_open_outside_schedule_holds_until_opening_then_schedule_continues(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:00:00'));

        $restaurant = $this->restaurant(['opening_hours' => $this->openingHours()]);
        $owner = $this->user($restaurant);

        $this->assertSame('closed', $restaurant->orderReceptionState()['state']);

        $this->actingAsUser($owner)
            ->from(route('restaurant.operations.orders'))
            ->patch(route('restaurant.orders_pause'), ['paused' => 0])
            ->assertRedirect(route('restaurant.operations.orders'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('open', $state['state']);
        $this->assertFalse($state['paused']);
        $this->assertSame('manual', $state['source']);

        Carbon::setTestNow(Carbon::parse('2026-12-09 09:30:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('open', $state['state']);
        $this->assertSame('manual', $state['source']);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Pedidos activos')
            ->assertSee('Manual');

        Carbon::setTestNow(Carbon::parse('2026-12-09 11:30:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('open', $state['state']);
        $this->assertSame('schedule', $state['source']);
    }

    public function test_unified_pause_blocks_panel_web_and_whatsapp_channels(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));

        $restaurant = $this->restaurant(['opening_hours' => $this->openingHours()]);
        $owner = $this->user($restaurant);
        $product = $this->product($restaurant, 'Pargo frito', 10000, 1);
        $zone = $this->zone($restaurant, 'Centro', 2500);
        $table = $this->table($restaurant);

        // Un solo interruptor desde el panel pausa pedidos y domicilios.
        $this->actingAsUser($owner)
            ->from(route('restaurant.operations.orders'))
            ->patch(route('restaurant.orders_pause'), ['paused' => 1, 'reason' => 'Cocina llena'])
            ->assertRedirect(route('restaurant.operations.orders'));

        $restaurant->refresh();

        $this->assertTrue($restaurant->ordersPaused());
        $this->assertTrue((bool) $restaurant->delivery_paused);

        $state = $restaurant->orderReceptionState();
        $this->assertSame('paused', $state['state']);
        $this->assertSame('manual', $state['source']);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Pedidos pausados')
            ->assertSee('Manual')
            ->assertSee('Cocina llena');

        // Canal web de domicilios: rechazado por la pausa unificada.
        $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'op-paused-web',
        ])->assertStatus(422)->assertJsonValidationErrors('restaurant');

        $this->assertSame(0, Order::count());

        // Canal WhatsApp: el pedido en mesa también se rechaza por la pausa.
        $this->fakeWhatsApp();

        $this->sendWhatsApp($restaurant->id, 'dine_in '.$table->token, 'wa-pause-1');
        $this->sendWhatsApp($restaurant->id, 'agregar '.$product->id.' 1', 'wa-pause-2');
        $this->sendWhatsApp($restaurant->id, 'confirmar', 'wa-pause-3');

        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('no estamos recibiendo pedidos', strtolower($this->lastWhatsAppReply()));
    }

    // ---------------------------------------------------------------------
    // 2. Contador diario sin arrastre
    // ---------------------------------------------------------------------

    public function test_new_orders_counter_does_not_carry_previous_days_orders(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);

        $oldA = $this->order($restaurant, ['status' => 'pending'], now()->subDay());
        $oldB = $this->order($restaurant, ['status' => 'pending'], now()->subDays(3));

        // El tablero por defecto (hoy) no arrastra pendientes de días previos.
        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertViewHas('pending', 0)
            ->assertViewHas('bucketCounts', fn (array $counts) => ($counts['review'] ?? null) === 0)
            ->assertDontSee($oldA->order_number)
            ->assertDontSee($oldB->order_number);

        // El poll de "nuevos" respeta el mismo día seleccionado.
        $this->actingAsUser($owner)
            ->getJson(route('restaurant.orders.poll'))
            ->assertOk()
            ->assertJsonPath('pending', 0)
            ->assertJsonPath('count', 0);

        // El dashboard tampoco infla "Pedidos nuevos".
        $this->actingAsUser($owner)
            ->get(route('restaurant.dashboard'))
            ->assertOk()
            ->assertViewHas('stats', function (array $stats) {
                return (int) $stats['new_orders'] === 0
                    && (int) $stats['orders'] === 0;
            });
    }

    // ---------------------------------------------------------------------
    // 3. Estructura y plegado por defecto del panel
    // ---------------------------------------------------------------------

    public function test_panel_renders_tabs_and_list_on_top_with_secondary_controls_collapsed(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);
        $order = $this->order($restaurant);

        $response = $this->actingAsUser($owner)->get(route('restaurant.operations.orders'));

        $response->assertOk()
            ->assertSee('Pedidos')
            ->assertSee('Todos')
            ->assertSee('Nuevos')
            ->assertSee('En preparación')
            ->assertSee('En camino / Listos')
            ->assertSee('Filtros de fecha y búsqueda')
            ->assertSee('Resumen del día')
            ->assertSee('role="tablist"', false)
            ->assertSee('Filtrar pedidos por estado')
            ->assertSee($order->order_number);

        $html = (string) $response->getContent();

        // Filtros avanzados y Resumen del día quedan plegados por defecto.
        $this->assertMatchesRegularExpression('/<details(?![^>]*\bopen\b)[^>]*id="filtros-pedidos"/', $html);
        $this->assertMatchesRegularExpression('/<details(?![^>]*\bopen\b)[^>]*id="resumen-hoy"/', $html);

        // Pestañas, Filtros y Total del día se muestran antes que los pedidos.
        $orderPos = strpos($html, $order->order_number);
        $this->assertLessThan($orderPos, strpos($html, 'Filtrar pedidos por estado'));
        $this->assertLessThan($orderPos, strpos($html, 'id="filtros-pedidos"'));
        $this->assertLessThan($orderPos, strpos($html, 'id="resumen-hoy"'));
    }

    // ---------------------------------------------------------------------
    // 4. Resumen y cierre del día
    // ---------------------------------------------------------------------

    public function test_daily_summary_and_closing_match_todays_orders(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));

        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant);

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

        // Pedido en revisión: cuenta para el cierre pero no como vendido.
        $this->order($restaurant, [
            'status' => 'pending',
            'payment_method' => null,
            'total' => 99,
            'delivery_fee' => 0,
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
                    && (float) $closing['other'] === 0.0
                    && (float) $closing['delivery_fees'] === 50.0
                    && (int) $closing['confirmed'] === 2
                    && (int) $closing['cancelled'] === 1
                    && (int) $closing['review'] === 1
                    && (int) $closing['orders_total'] === 4;
            });

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertViewHas('todaySummary', function (array $summary) {
                return (float) $summary['transfer'] === 150.0
                    && (float) $summary['cash'] === 200.0
                    && (float) $summary['cancelled'] === 500.0;
            });
    }
}
