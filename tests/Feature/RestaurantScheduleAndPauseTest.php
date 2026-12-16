<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use App\Services\AI\WhatsAppConversationStore;
use App\Services\WhatsAppNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RestaurantScheduleAndPauseTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '573153403148';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
            'services.ai.provider' => 'gemini',
            'services.ai.api_key' => 'test-ai-key',
            'services.ai.model' => 'gemini-test',
            'services.ai.base_url' => 'https://generativelanguage.googleapis.com',
            'services.ai.timeout' => 7,
            'services.ai.connect_timeout' => 3,
            'services.ai.max_output_tokens' => 500,
            'services.ai.max_attempts' => 1,
            'services.ai.retry_delay_ms' => 0,
            'services.ai.first_contact_greeting' => true,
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
                'instance' => 'instSched',
                'base_url' => 'https://evo-sched.example',
                'api_key' => 'secret-sched',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ], $config),
        ], $attributes));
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

    private function payload(string $text, string $id): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => 'instSched',
            'data' => [
                'key' => [
                    'remoteJid' => self::PHONE.'@s.whatsapp.net',
                    'remoteJidAlt' => self::PHONE.'@s.whatsapp.net',
                    'senderPn' => self::PHONE.'@s.whatsapp.net',
                    'fromMe' => false,
                    'id' => $id,
                ],
                'pushName' => 'Cliente Prueba',
                'messageType' => 'extendedTextMessage',
                'message' => [
                    'extendedTextMessage' => ['text' => $text],
                ],
                'instance' => 'instSched',
            ],
        ];
    }

    private function send(string $text, string $id): void
    {
        $this->postJson('/webhooks/evolution/instSched', $this->payload($text, $id))->assertOk();
    }

    private function fakeFallback(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-sched.example/*' => Http::response(['key' => ['id' => 'mid-sched']], 200),
            'https://nominatim.openstreetmap.org/*' => Http::response([], 200),
        ]);
    }

    private function outgoingTexts(): Collection
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/'))
            ->map(fn (array $pair) => (string) ($pair[0]['text'] ?? ''))
            ->values();
    }

    private function draft(Restaurant $restaurant): array
    {
        return app(WhatsAppConversationStore::class)
            ->get($restaurant->id, self::PHONE)['draft'];
    }

    public function test_owner_can_pause_and_resume_orders_with_reason(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.operations.orders'))
            ->patch(route('restaurant.orders_pause'), [
                'paused' => 1,
                'reason' => 'Cocina llena',
            ])
            ->assertRedirect(route('restaurant.operations.orders'));

        $restaurant->refresh();

        $this->assertTrue($restaurant->ordersPaused());
        $this->assertSame('Cocina llena', $restaurant->ordersPauseReason());

        $this->actingAsOwner($owner)
            ->from(route('restaurant.operations.orders'))
            ->patch(route('restaurant.orders_pause'), ['paused' => 0])
            ->assertRedirect(route('restaurant.operations.orders'));

        $restaurant->refresh();

        $this->assertFalse($restaurant->ordersPaused());
        $this->assertNull($restaurant->ordersPauseReason());
    }

    public function test_owner_can_save_weekly_schedule(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);

        $openingHours = [];

        foreach (range(1, 7) as $iso) {
            $openingHours[$iso] = [
                'enabled' => $iso <= 5 ? 1 : 0,
                'open' => $iso <= 5 ? '09:00' : '',
                'close' => $iso <= 5 ? '18:00' : '',
            ];
        }

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.schedule.update'), ['opening_hours' => $openingHours])
            ->assertRedirect(route('restaurant.more'));

        $stored = $restaurant->fresh()->openingHours();

        $this->assertTrue($stored[1]['enabled']);
        $this->assertSame('09:00', $stored[1]['open']);
        $this->assertSame('18:00', $stored[1]['close']);
        $this->assertFalse($stored[6]['enabled']);
    }

    public function test_schedule_editor_offers_dynamic_apply_shortcuts_based_on_first_active_day(): void
    {
        $hours = [];

        foreach (range(1, 7) as $iso) {
            $enabled = $iso <= 5;
            $hours[$iso] = [
                'enabled' => $enabled,
                'open' => $enabled ? ($iso === 1 ? '08:00' : '09:00') : '',
                'close' => $enabled ? ($iso === 1 ? '17:00' : '18:00') : '',
            ];
        }

        $restaurant = $this->restaurant(['opening_hours' => $hours]);
        $owner = $this->owner($restaurant);

        $this->actingAsOwner($owner)
            ->get(route('restaurant.more'))
            ->assertOk()
            ->assertSee('Aplicar 08:00–17:00 a todos', false)
            ->assertSee('data-sched-all', false)
            ->assertSee('data-sched-weekdays', false)
            ->assertSee('data-sched-day="1"', false)
            ->assertSee('data-sched-day="5"', false)
            ->assertDontSee('Aplicar 11:30–22:00 a todos', false);
    }

    public function test_whatsapp_blocks_order_when_orders_are_paused(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant([
            'orders_paused' => true,
            'orders_pause_reason' => 'Cocina llena',
        ]);
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 Pargo frito para domicilio', 'pause-1');

        $draft = $this->draft($restaurant);
        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertCount(0, $draft['items']);
        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('no estamos recibiendo pedidos', $reply);
        $this->assertStringContainsString('cocina llena', $reply);
    }

    public function test_whatsapp_outside_schedule_tells_next_opening_time(): void
    {
        $this->fakeFallback();
        Carbon::setTestNow(Carbon::parse('2026-12-09 15:00:00'));

        $hours = [];

        foreach (range(1, 7) as $iso) {
            $hours[$iso] = ['enabled' => true, 'open' => '11:00', 'close' => '14:00'];
        }

        $restaurant = $this->restaurant(['opening_hours' => $hours]);
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 Pargo frito para domicilio', 'schedule-1');

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('no estamos recibiendo pedidos', $reply);
        $this->assertStringContainsString('mañana a las 11:00', $reply);
    }

    public function test_whatsapp_general_question_while_paused_answers_with_notice(): void
    {
        $this->fakeFallback();
        config(['services.ai.first_contact_greeting' => false]);

        $restaurant = $this->restaurant([
            'orders_paused' => true,
            'orders_pause_reason' => 'Cocina llena',
        ]);
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('¿Cómo llego al local?', 'pause-faq-1');

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('av. principal 100', $reply);
        $this->assertStringContainsString('aviso', $reply);
        $this->assertStringContainsString('pausados', $reply);
    }

    public function test_web_delivery_order_is_rejected_while_paused(): void
    {
        $this->mock(WhatsAppNotificationService::class, function ($mock) {
            $mock->shouldReceive('send')->andReturn(['success' => false])->byDefault();
            $mock->shouldReceive('notifyOrderReceived')->andReturn(['success' => false])->byDefault();
            $mock->shouldReceive('notifyStatusChange')->andReturn(['success' => false])->byDefault();
        });

        $restaurant = $this->restaurant(['orders_paused' => true]);
        $product = $this->product($restaurant, 'Pargo frito', 10000, 1);
        $zone = $this->zone($restaurant, 'Centro', 2500);

        $response = $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'paused-web-order',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('restaurant');
        $this->assertSame(0, Order::count());
    }

    /**
     * @return array<int, array{enabled: bool, open: string, close: string}>
     */
    private function openingHours(string $open = '11:00', string $close = '14:00'): array
    {
        $hours = [];

        foreach (range(1, 7) as $iso) {
            $hours[$iso] = ['enabled' => true, 'open' => $open, 'close' => $close];
        }

        return $hours;
    }

    public function test_reception_follows_opening_hours_and_panel_label(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));

        $restaurant = $this->restaurant(['opening_hours' => $this->openingHours()]);
        $owner = $this->owner($restaurant);

        $state = $restaurant->orderReceptionState();
        $this->assertSame('open', $state['state']);
        $this->assertFalse($state['paused']);
        $this->assertSame('schedule', $state['source']);

        $this->actingAsOwner($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Pedidos activos')
            ->assertSee('Horario');

        Carbon::setTestNow(Carbon::parse('2026-12-09 15:00:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('closed', $state['state']);
        $this->assertTrue($state['paused']);
        $this->assertSame('schedule', $state['source']);

        $this->actingAsOwner($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Pedidos pausados')
            ->assertSee('Fuera de horario');
    }

    public function test_manual_pause_holds_until_next_schedule_change_and_then_schedule_takes_over(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));

        $restaurant = $this->restaurant(['opening_hours' => $this->openingHours()]);
        $owner = $this->owner($restaurant);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.operations.orders'))
            ->patch(route('restaurant.orders_pause'), ['paused' => 1, 'reason' => 'Cocina llena'])
            ->assertRedirect(route('restaurant.operations.orders'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertTrue($state['paused']);
        $this->assertSame('manual', $state['source']);

        Carbon::setTestNow(Carbon::parse('2026-12-09 12:30:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertTrue($state['paused']);
        $this->assertSame('manual', $state['source']);

        $this->actingAsOwner($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Pedidos pausados')
            ->assertSee('Manual')
            ->assertSee('Cocina llena');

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

    public function test_manual_open_outside_schedule_holds_until_opening_and_schedule_continues(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 09:00:00'));

        $restaurant = $this->restaurant(['opening_hours' => $this->openingHours()]);
        $owner = $this->owner($restaurant);

        $this->assertSame('closed', $restaurant->orderReceptionState()['state']);

        $this->actingAsOwner($owner)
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

        $this->actingAsOwner($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Pedidos activos')
            ->assertSee('Manual');

        Carbon::setTestNow(Carbon::parse('2026-12-09 11:30:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('open', $state['state']);
        $this->assertSame('schedule', $state['source']);
    }

    public function test_whatsapp_blocks_when_manual_pause_is_active_during_opening_hours(): void
    {
        $this->fakeFallback();
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));

        $restaurant = $this->restaurant(['opening_hours' => $this->openingHours()]);
        $owner = $this->owner($restaurant);
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->zone($restaurant, 'Centro', 25);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.operations.orders'))
            ->patch(route('restaurant.orders_pause'), ['paused' => 1, 'reason' => 'Cocina llena'])
            ->assertRedirect(route('restaurant.operations.orders'));

        $this->send('Quiero 1 Pargo frito para domicilio', 'manual-pause-1');

        $draft = $this->draft($restaurant);
        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertCount(0, $draft['items']);
        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('no estamos recibiendo pedidos', $reply);
        $this->assertStringContainsString('cocina llena', $reply);
    }

    public function test_whatsapp_allows_orders_when_manual_open_outside_schedule(): void
    {
        $this->fakeFallback();
        Carbon::setTestNow(Carbon::parse('2026-12-09 15:00:00'));

        $restaurant = $this->restaurant(['opening_hours' => $this->openingHours()]);
        $owner = $this->owner($restaurant);
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->zone($restaurant, 'Centro', 25);

        $this->assertSame('closed', $restaurant->orderReceptionState()['state']);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.operations.orders'))
            ->patch(route('restaurant.orders_pause'), ['paused' => 0])
            ->assertRedirect(route('restaurant.operations.orders'));

        $this->send('Quiero 1 Pargo frito para domicilio', 'manual-open-1');

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringNotContainsString('no estamos recibiendo pedidos', $reply);
    }

    public function test_manual_open_with_overnight_schedule_ends_at_next_closing(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 01:00:00'));

        $restaurant = $this->restaurant(['opening_hours' => $this->openingHours('08:00', '07:00')]);
        $owner = $this->owner($restaurant);

        $this->assertSame('open', $restaurant->orderReceptionState()['state']);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.operations.orders'))
            ->patch(route('restaurant.orders_pause'), ['paused' => 0])
            ->assertRedirect(route('restaurant.operations.orders'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('open', $state['state']);
        $this->assertSame('manual', $state['source']);

        // Minutos antes del cierre sigue activo por el ajuste manual.
        Carbon::setTestNow(Carbon::parse('2026-12-09 06:30:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('open', $state['state']);

        // Al pasar el cierre del horario (07:00) el ajuste manual termina.
        Carbon::setTestNow(Carbon::parse('2026-12-09 07:30:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('closed', $state['state']);
        $this->assertTrue($state['paused']);
        $this->assertSame('schedule', $state['source']);

        // A las 08:00 vuelve a abrir por horario.
        Carbon::setTestNow(Carbon::parse('2026-12-09 08:30:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('open', $state['state']);
        $this->assertFalse($state['paused']);
        $this->assertSame('schedule', $state['source']);
    }

    public function test_manual_pause_with_overnight_schedule_ends_at_next_opening(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 01:00:00'));

        $restaurant = $this->restaurant(['opening_hours' => $this->openingHours('08:00', '07:00')]);
        $owner = $this->owner($restaurant);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.operations.orders'))
            ->patch(route('restaurant.orders_pause'), ['paused' => 1, 'reason' => 'Cocina llena'])
            ->assertRedirect(route('restaurant.operations.orders'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertTrue($state['paused']);
        $this->assertSame('manual', $state['source']);

        // Cierra el horario a las 07:00, pero sigue pausado hasta la apertura.
        Carbon::setTestNow(Carbon::parse('2026-12-09 07:30:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertTrue($state['paused']);

        // A las 08:00 el horario reanuda los pedidos.
        Carbon::setTestNow(Carbon::parse('2026-12-09 08:30:00'));

        $state = $restaurant->fresh()->orderReceptionState();
        $this->assertSame('open', $state['state']);
        $this->assertFalse($state['paused']);
        $this->assertSame('schedule', $state['source']);
    }

    public function test_manual_pause_includes_next_opening_time_in_reply(): void
    {
        $this->fakeFallback();
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));

        $restaurant = $this->restaurant([
            'opening_hours' => $this->openingHours('11:00', '14:00'),
            'orders_paused' => true,
            'orders_pause_reason' => 'Cocina llena',
        ]);
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->zone($restaurant, 'Centro', 25);

        $availability = $restaurant->ordersAvailability();
        $this->assertSame('paused', $availability['state']);
        $this->assertSame('mañana a las 11:00', $availability['next_open']);
        $this->assertStringContainsString('mañana a las 11:00', (string) $availability['notice']);

        $this->send('Quiero 1 Pargo frito para domicilio', 'pause-next-open-1');

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('no estamos recibiendo pedidos', $reply);
        $this->assertStringContainsString('cocina llena', $reply);
        $this->assertStringContainsString('mañana a las 11:00', $reply);
    }
}
