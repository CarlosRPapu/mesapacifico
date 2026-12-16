<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\WhatsappSession;
use App\Services\WhatsApp\Drivers\EvolutionDriver;
use App\Services\WhatsAppNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class EvolutionApiIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        config(['services.whatsapp.auto_notify' => false]);
    }

    private function restaurant(array $attributes = []): Restaurant
    {
        $business = Business::query()->create(['name' => 'B'.uniqid(), 'slug' => 'b-'.uniqid(), 'active' => true]);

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
            'whatsapp_provider' => 'evolution',
            'whatsapp' => '+5491111111111',
            'phone' => '+5491199999999',
            'whatsapp_config' => [],
        ], $attributes));
    }

    public function test_evolution_driver_sends_using_per_restaurant_configuration(): void
    {
        Http::fake(fn () => Http::response(['key' => ['id' => 'mid-1']], 200));

        $restaurantA = $this->restaurant([
            'whatsapp_config' => [
                'base_url' => 'https://evo-a.example',
                'api_key' => 'secret-a',
                'instance' => 'instA',
            ],
        ]);

        $restaurantB = $this->restaurant([
            'whatsapp_config' => [
                'base_url' => 'https://evo-b.example',
                'api_key' => 'secret-b',
                'instance' => 'instB',
            ],
        ]);

        $wa = app(WhatsAppNotificationService::class);
        $driver = new EvolutionDriver;

        $resultA = $driver->send('5491100000000', 'hola', $restaurantA, $wa->restaurantConfig($restaurantA));
        $resultB = $driver->send('5491100000000', 'hola', $restaurantB, $wa->restaurantConfig($restaurantB));

        $this->assertTrue($resultA['success']);
        $this->assertTrue($resultB['success']);

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://evo-a.example/message/sendText/instA'
                && $request->header('apikey')[0] === 'secret-a'
                && $request->header('Authorization')[0] === 'Bearer secret-a'
                && $request['number'] === '5491100000000'
                && $request['text'] === 'hola';
        });

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://evo-b.example/message/sendText/instB'
                && $request->header('apikey')[0] === 'secret-b';
        });

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'instB') && $request->header('apikey')[0] === 'secret-a');
    }

    private function waMock(): MockInterface
    {
        $wa = Mockery::mock(WhatsAppNotificationService::class);
        $wa->shouldReceive('restaurantProvider')->andReturn('evolution')->byDefault();
        $wa->shouldReceive('restaurantConfig')->andReturnUsing(fn ($r) => is_array($r->getAttribute('whatsapp_config')) ? $r->getAttribute('whatsapp_config') : [])->byDefault();
        $wa->shouldReceive('normalizePhone')->andReturnUsing(fn ($p) => preg_replace('/\D+/', '', (string) $p))->byDefault();
        $wa->shouldReceive('notifyStatusChange')->andReturn(['success' => true])->byDefault();
        $wa->shouldReceive('notifyOrderReceived')->andReturn(['success' => true])->byDefault();
        $wa->shouldReceive('send')->andReturn(['success' => true])->byDefault();
        $this->app->instance(WhatsAppNotificationService::class, $wa);

        return $wa;
    }

    private function payload(string $instance, string $jid, string $id, ?string $text, bool $fromMe = false, string $type = 'conversation'): array
    {
        return [
            'event' => 'messages.upsert',
            'instance' => $instance,
            'data' => [
                'key' => ['remoteJid' => $jid, 'fromMe' => $fromMe, 'id' => $id],
                'messageType' => $type,
                'message' => $text === null ? [] : ['conversation' => $text],
            ],
        ];
    }

    public function test_evolution_webhook_response_uses_correct_restaurant_instance(): void
    {
        Http::fake(fn () => Http::response(['key' => ['id' => 'x']], 200));

        $restaurant = $this->restaurant(['whatsapp_config' => ['instance' => 'instA', 'base_url' => 'https://evo-a.example', 'api_key' => 'k']]);

        Product::query()->create([
            'restaurant_id' => $restaurant->id, 'category_id' => null, 'name' => 'Pizza', 'description' => '', 'price' => 100, 'available' => true, 'is_sold_out' => false, 'stock' => null, 'featured' => false, 'prep_minutes' => 0, 'sort_order' => 0,
        ]);

        $wa = $this->waMock();

        $this->postJson('/webhooks/whatsapp/evolution/'.$restaurant->id, $this->payload('instA', '5491100000000@s.whatsapp.net', 'm1', 'menu'))
            ->assertOk();

        $wa->shouldHaveReceived('send')->withArgs(fn ($rest, $to, $message, $context) => $rest->id === $restaurant->id)->once();
    }

    public function test_evolution_webhook_ignores_from_me_duplicates_groups_and_unsupported_events(): void
    {
        $restaurant = $this->restaurant(['whatsapp_config' => ['instance' => 'instA']]);
        $wa = $this->waMock();

        $url = '/webhooks/whatsapp/evolution/'.$restaurant->id;

        $this->postJson($url, $this->payload('instA', '5491100000000@s.whatsapp.net', 'm1', 'menu'))->assertOk();

        $this->postJson($url, $this->payload('instA', '5491100000000@s.whatsapp.net', 'm1', 'menu'))
            ->assertOk()->assertJson(['ignored' => 'duplicate_message_id']);

        $this->postJson($url, $this->payload('instA', '5491100000000@s.whatsapp.net', 'm2', 'hola', true))
            ->assertOk()->assertJson(['ignored' => 'from_me']);

        $this->postJson($url, $this->payload('instA', '123456789@g.us', 'm3', 'hola'))
            ->assertOk()->assertJson(['ignored' => 'non_text_or_empty']);

        // Una imagen ahora se procesa como posible comprobante de pago.
        $this->postJson($url, $this->payload('instA', '5491100000000@s.whatsapp.net', 'm4', null, false, 'imageMessage'))
            ->assertOk()->assertJsonPath('replied', true);

        $this->postJson($url, ['event' => 'connection.update', 'instance' => 'instA', 'data' => []])
            ->assertOk()->assertJson(['ignored' => 'non_message_event']);
    }

    public function test_evolution_webhook_isolates_restaurant_id(): void
    {
        $restaurantA = $this->restaurant(['whatsapp_config' => ['instance' => 'instA']]);
        $restaurantB = $this->restaurant(['whatsapp_config' => ['instance' => 'instB']]);

        Product::query()->create([
            'restaurant_id' => $restaurantB->id, 'category_id' => null, 'name' => 'SecretoB', 'description' => '', 'price' => 1, 'available' => true, 'is_sold_out' => false, 'stock' => null, 'featured' => false, 'prep_minutes' => 0, 'sort_order' => 0,
        ]);

        $this->waMock();

        $this->postJson('/webhooks/whatsapp/evolution/'.$restaurantA->id, $this->payload('instA', '5491100000000@s.whatsapp.net', 'm1', 'menu'))
            ->assertOk();

        $session = WhatsappSession::query()->where('phone', '5491100000000')->firstOrFail();

        $this->assertSame($restaurantA->id, $session->restaurant_id);
        $this->assertSame(0, WhatsappSession::query()->where('restaurant_id', $restaurantB->id)->count());
        $this->assertSame(1, WhatsappSession::query()->where('restaurant_id', $restaurantA->id)->count());
    }

    public function test_restaurant_resolver_resolves_by_instance_and_provider(): void
    {
        $restaurant = $this->restaurant(['whatsapp_config' => ['instance' => 'unique-inst']]);
        $this->waMock();

        $this->postJson('/webhooks/whatsapp/evolution/instance/unique-inst', $this->payload('unique-inst', '5491100000000@s.whatsapp.net', 'm1', 'zonas'))
            ->assertOk();

        $this->assertSame(1, WhatsappSession::query()->where('restaurant_id', $restaurant->id)->count());
    }

    public function test_order_received_notification_sends_to_customer_via_evolution(): void
    {
        Http::fake(fn () => Http::response(['key' => ['id' => 'mid-received']], 200));

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'base_url' => 'https://evo.example',
                'api_key' => 'secret',
                'instance' => 'instReceived',
            ],
        ]);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => 'Ana',
            'customer_phone' => '+54 9 11 5555-4444',
            'customer_address' => 'Calle 1',
            'subtotal' => 100,
            'delivery_fee' => 50,
            'total' => 150,
            'tracking_token' => 'track-token-1',
        ]);

        $orderNumber = $order->order_number;

        $result = app(WhatsAppNotificationService::class)->notifyOrderReceived($order);

        $this->assertTrue($result['success']);

        Http::assertSent(function (Request $request) use ($orderNumber) {
            $text = (string) $request['text'];

            return $request->url() === 'https://evo.example/message/sendText/instReceived'
                && $request['number'] === '5491155554444'
                && str_contains($text, 'Ana')
                && str_contains($text, $orderNumber)
                && str_contains($text, '150,00')
                && str_contains($text, 'pendiente de validación')
                && str_contains($text, '/pedido/'.$orderNumber);
        });
    }

    public function test_confirmation_notification_includes_payment_instructions(): void
    {
        Http::fake(fn () => Http::response(['key' => ['id' => 'mid-confirmed']], 200));

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'base_url' => 'https://evo.example',
                'api_key' => 'secret',
                'instance' => 'instConfirmed',
                'payment_alias' => 'resto.alias',
                'payment_cbu' => '0000003100012345678901',
            ],
        ]);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => 'Ana',
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle 1',
            'subtotal' => 100,
            'delivery_fee' => 50,
            'total' => 150,
        ]);

        $result = app(WhatsAppNotificationService::class)->notifyStatusChange($order, 'accepted');

        $this->assertTrue($result['success']);

        Http::assertSent(function (Request $request) {
            $text = (string) $request['text'];

            return $request->url() === 'https://evo.example/message/sendText/instConfirmed'
                && $request['number'] === '5491100000000'
                && str_contains($text, 'confirmado')
                && str_contains($text, 'resto.alias')
                && str_contains($text, '0000003100012345678901')
                && str_contains($text, 'comprobante');
        });
    }

    public function test_web_status_notification_includes_payment_data_and_public_tracking_link(): void
    {
        config(['app.url' => 'https://publico.example']);

        Http::fake(fn () => Http::response(['key' => ['id' => 'mid-web-status']], 200));

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'base_url' => 'https://evo.example',
                'api_key' => 'secret',
                'instance' => 'instWebStatus',
                'public_url' => 'http://host.docker.internal:8000',
                'payment_alias' => 'resto.alias',
                'payment_cbu' => '0000003100012345678901',
            ],
        ]);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => 'Ana',
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle 1',
            'subtotal' => 100,
            'delivery_fee' => 50,
            'total' => 150,
            'estimated_minutes' => 30,
        ]);

        $result = app(WhatsAppNotificationService::class)->notifyStatusChange($order, 'preparing');

        $this->assertTrue($result['success']);
        $this->assertSame('preparando', $result['context']['status']);
        $this->assertSame('web', $result['context']['source']);

        Http::assertSent(function (Request $request) use ($order) {
            $text = (string) $request['text'];
            $tracking = 'https://publico.example/pedido/'.$order->order_number;

            return $request->url() === 'https://evo.example/message/sendText/instWebStatus'
                && str_contains($text, 'Datos de pago')
                && str_contains($text, 'resto.alias')
                && str_contains($text, '0000003100012345678901')
                && str_contains($text, 'comprobante')
                && str_contains($text, 'preparación: ~15 min')
                && str_contains($text, 'Seguimiento: '.$tracking)
                && ! str_contains($text, 'host.docker.internal');
        });
    }

    public function test_whatsapp_status_notification_omits_payment_data_but_keeps_tracking_and_eta(): void
    {
        Http::fake(fn () => Http::response(['key' => ['id' => 'mid-wa-status']], 200));

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'base_url' => 'https://evo.example',
                'api_key' => 'secret',
                'instance' => 'instWaStatus',
                'public_url' => 'https://pedidos.example',
                'payment_alias' => 'resto.alias',
                'payment_cbu' => '0000003100012345678901',
            ],
        ]);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'whatsapp',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => 'Ana',
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle 1',
            'subtotal' => 100,
            'delivery_fee' => 50,
            'total' => 150,
            'estimated_minutes' => 30,
        ]);

        $result = app(WhatsAppNotificationService::class)->notifyStatusChange($order, 'preparing');

        $this->assertTrue($result['success']);
        $this->assertSame('whatsapp', $result['context']['source']);

        Http::assertSent(function (Request $request) use ($order) {
            $text = (string) $request['text'];
            $tracking = 'https://pedidos.example/pedido/'.$order->order_number;

            return $request->url() === 'https://evo.example/message/sendText/instWaStatus'
                && ! str_contains($text, 'Datos de pago')
                && ! str_contains($text, 'comprobante')
                && str_contains($text, 'preparación: ~15 min')
                && str_contains($text, 'Seguimiento: '.$tracking);
        });
    }

    public function test_status_notification_uses_status_specific_eta_and_no_eta_when_finished(): void
    {
        config(['app.url' => 'https://publico.example']);

        $messages = [];

        Http::fake(function (Request $request) use (&$messages) {
            $messages[] = (string) ($request['text'] ?? '');

            return Http::response(['key' => ['id' => 'mid-'.count($messages)]], 200);
        });

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'base_url' => 'https://evo.example',
                'api_key' => 'secret',
                'instance' => 'instEta',
            ],
        ]);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => 'Ana',
            'customer_phone' => '5491100000000',
            'customer_address' => 'Calle 1',
            'subtotal' => 100,
            'delivery_fee' => 50,
            'total' => 150,
            'estimated_minutes' => 40,
        ]);

        $service = app(WhatsAppNotificationService::class);
        $service->notifyStatusChange($order, 'ready');
        $service->notifyStatusChange($order, 'en_camino');
        $service->notifyStatusChange($order, 'delivered');
        $service->notifyStatusChange($order, 'cancelled');

        $find = fn (string $needle): ?string => collect($messages)->first(fn (string $message): bool => str_contains($message, $needle));

        $ready = $find('está listo');
        $onTheWay = $find('va en camino');
        $delivered = $find('fue entregado');
        $cancelled = $find('fue cancelado');

        $this->assertNotNull($ready);
        $this->assertNotNull($onTheWay);
        $this->assertNotNull($delivered);
        $this->assertNotNull($cancelled);

        $tracking = 'https://publico.example/pedido/'.$order->order_number;

        $this->assertStringContainsString('entrega: ~10 min', $ready);
        $this->assertStringContainsString('llegada: ~10 min', $onTheWay);
        $this->assertStringContainsString('Seguimiento: '.$tracking, $ready);
        $this->assertStringContainsString('Seguimiento: '.$tracking, $onTheWay);
        $this->assertStringNotContainsString('Tiempo estimado', $delivered);
        $this->assertStringNotContainsString('Tiempo estimado', $cancelled);
        $this->assertStringContainsString('Seguimiento: '.$tracking, $delivered);
        $this->assertStringContainsString('Seguimiento: '.$tracking, $cancelled);
    }
}
