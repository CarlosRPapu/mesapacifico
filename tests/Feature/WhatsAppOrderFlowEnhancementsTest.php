<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppOrderFlowEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        config([
            'services.whatsapp.auto_notify' => false,
            'services.ai.provider' => 'gemini',
            'services.ai.api_key' => 'test-ai-key',
            'services.ai.model' => 'gemini-test',
            'services.ai.base_url' => 'https://generativelanguage.googleapis.com',
            'services.ai.timeout' => 7,
            'services.ai.connect_timeout' => 3,
            'services.ai.max_output_tokens' => 500,
            'services.ai.max_attempts' => 2,
            'services.ai.retry_delay_ms' => 0,
            'services.ai.first_contact_greeting' => true,
        ]);
    }

    private function restaurant(array $attributes = []): Restaurant
    {
        $business = Business::query()->create([
            'name' => $attributes['business_name'] ?? 'Negocio '.uniqid(),
            'slug' => $attributes['slug'] ?? 'negocio-'.uniqid(),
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

        unset($attributes['business_name'], $attributes['slug']);

        return Restaurant::query()->create(array_merge([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
            'whatsapp_provider' => 'evolution',
            'whatsapp' => '+5491111111111',
            'phone' => '+5491199999999',
            'whatsapp_config' => [
                'instance' => 'instA',
                'base_url' => 'https://evo-flow.example',
                'api_key' => 'secret-flow',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ], $attributes));
    }

    private function product(Restaurant $restaurant, string $name, float $price): Product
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
            'sort_order' => 0,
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

    private function payload(string $instance, string $text, string $id, string $phone = '573153403148'): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => $instance,
            'data' => [
                'key' => [
                    'remoteJid' => $phone.'@s.whatsapp.net',
                    'remoteJidAlt' => $phone.'@s.whatsapp.net',
                    'senderPn' => $phone.'@s.whatsapp.net',
                    'fromMe' => false,
                    'id' => $id,
                ],
                'pushName' => 'Cliente Prueba',
                'messageType' => 'extendedTextMessage',
                'message' => [
                    'extendedTextMessage' => ['text' => $text],
                ],
                'instance' => $instance,
            ],
        ];
    }

    private function fakeAiAndWhatsApp(string $aiReply = 'Respuesta de la IA'): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => $aiReply]]]],
                ],
            ], 200),
            'https://evo-flow.example/*' => Http::response(['key' => ['id' => 'mid-flow']], 200),
        ]);
    }

    private function sentWhatsAppTexts(): \Illuminate\Support\Collection
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/'))
            ->map(fn (array $pair) => (string) ($pair[0]['text'] ?? ''))
            ->values();
    }

    public function test_first_contact_presents_menu_or_assistant_options(): void
    {
        $this->fakeAiAndWhatsApp();

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-primer-contacto',
        ]);

        $this->product($restaurant, 'Pizza Mía', 100);

        $this->postJson('/webhooks/evolution/instA', $this->payload('instA', 'Hola', 'fc-1'))
            ->assertOk()
            ->assertJsonPath('restaurant_id', $restaurant->id)
            ->assertJsonPath('replied', true)
            ->assertJsonPath('used_ai', false);

        $texts = $this->sentWhatsAppTexts();

        $this->assertTrue($texts->contains(function (string $text) use ($restaurant): bool {
            return str_contains($text, '/pedidos/delivery/'.$restaurant->id)
                && str_contains($text, '*1)* Ver el menú digital completo')
                && str_contains($text, '*2)* Armar tu pedido aquí mismo por chat')
                && str_contains($text, '_Responde *1* o *2* para empezar._');
        }));

        $this->assertSame(0, Order::query()->count());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_first_contact_does_not_promise_ordering_when_closed(): void
    {
        $this->fakeAiAndWhatsApp();

        $restaurant = $this->restaurant([
            'business_name' => 'El Pacífico',
            'slug' => 'pacifico-cerrado',
            'status' => 'closed',
        ]);

        $this->product($restaurant, 'Pizza Mía', 100);

        $this->postJson('/webhooks/evolution/instA', $this->payload('instA', 'Hola', 'closed-1'))
            ->assertOk()
            ->assertJsonPath('replied', true);

        $text = (string) $this->sentWhatsAppTexts()->last();

        $this->assertStringContainsString('no estamos recibiendo pedidos', $text);
        $this->assertStringNotContainsString('*2)* Armar tu pedido', $text);
        $this->assertStringContainsString('/pedidos/delivery/'.$restaurant->id, $text);
    }

    public function test_repeated_greeting_keeps_scripted_flow_instead_of_generic_ai(): void
    {
        $this->fakeAiAndWhatsApp('¡Hola! ¿Cómo estás?');

        $restaurant = $this->restaurant([
            'business_name' => 'Pizzería Central',
            'slug' => 'pizzeria-saludo-repetido',
        ]);

        $this->product($restaurant, 'Pizza Mía', 100);

        $this->postJson('/webhooks/evolution/instA', $this->payload('instA', 'Hola', 'greet-1'))
            ->assertOk()
            ->assertJsonPath('used_ai', false);

        $first = (string) $this->sentWhatsAppTexts()->last();
        $this->assertStringContainsString('*1)* Ver el menú digital completo', $first);

        $this->postJson('/webhooks/evolution/instA', $this->payload('instA', 'Hola', 'greet-2'))
            ->assertOk()
            ->assertJsonPath('used_ai', false);

        $second = (string) $this->sentWhatsAppTexts()->last();
        $this->assertStringContainsString('*1)* Ver el menú digital completo', $second);
        $this->assertStringContainsString('*2)* Armar tu pedido aquí mismo por chat', $second);
        $this->assertStringNotContainsString('¿Cómo estás?', $second);
    }

    public function test_first_contact_does_not_stop_a_direct_order(): void
    {
        $this->fakeAiAndWhatsApp();

        $restaurant = $this->restaurant(['slug' => 'pizzeria-directa']);
        $this->product($restaurant, 'Pizza Mía', 100);

        $this->postJson('/webhooks/evolution/instA', $this->payload('instA', 'Hola, quiero un pedido delivery con 2 pizzas', 'direct-1'))
            ->assertOk()
            ->assertJsonPath('replied', true);

        $welcomeSent = $this->sentWhatsAppTexts()->contains(
            fn (string $text): bool => str_contains($text, '1)* Ver el menú digital completo')
        );

        $this->assertFalse($welcomeSent);

        // Un pedido directo se atiende con el siguiente paso determinístico
        // (zona o alternativa), en lugar de detenerse en la bienvenida.
        $reply = strtolower((string) $this->sentWhatsAppTexts()->last());
        $this->assertStringContainsString('domicilio', $reply);
    }

    public function test_order_is_created_awaiting_validation_with_code_and_detail(): void
    {
        $this->fakeAiAndWhatsApp();

        $restaurant = $this->restaurant(['slug' => 'pizzeria-pedido-espera']);
        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 25,
            'estimated_minutes' => 20,
            'active' => true,
        ]);
        $this->product($restaurant, 'Pizza Mía', 100);

        $send = fn (string $text, string $id) => $this->postJson(
            '/webhooks/evolution/instA',
            $this->payload('instA', $text, $id),
        )->assertOk();

        $send('Hola, quiero hacer un pedido', 'ord-1');
        $send('Quiero 2 pizzas', 'ord-2');
        $send('Es para domicilio en la zona Centro, me llamo Juan, mi teléfono es 3001234567 y mi dirección es Calle 123', 'ord-3');
        $send('Pago en efectivo', 'ord-4');
        $send('Si, confirmo', 'ord-5');

        $order = Order::query()->firstOrFail();

        $this->assertSame('pending', $order->status);
        $this->assertSame('whatsapp', $order->source);
        $this->assertSame(2, (int) $order->items()->firstOrFail()->quantity);
        $this->assertEqualsWithDelta(225.0, (float) $order->total, 0.01);

        $confirmation = $this->sentWhatsAppTexts()->first(
            fn (string $text): bool => str_contains($text, $order->order_number)
        );

        $this->assertNotNull($confirmation);
        $this->assertStringContainsString('espera de validación', $confirmation);
        $this->assertStringContainsString('Pizza Mía', $confirmation);
        $this->assertStringContainsString('Total', $confirmation);
    }

    public function test_customer_can_query_order_status_on_whatsapp_and_web(): void
    {
        $this->fakeAiAndWhatsApp();

        $restaurant = $this->restaurant(['slug' => 'pizzeria-consulta']);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'whatsapp',
            'status' => 'preparing',
            'payment_status' => 'pending',
            'customer_name' => 'Juan',
            'customer_phone' => '573153403148',
            'customer_address' => 'Calle 123',
            'subtotal' => 100,
            'delivery_fee' => 25,
            'total' => 125,
        ]);

        $this->postJson('/webhooks/evolution/instA', $this->payload('instA', 'estado '.$order->order_number, 'status-1'))
            ->assertOk()
            ->assertJsonPath('replied', true)
            ->assertJsonPath('used_ai', false);

        $statusText = $this->sentWhatsAppTexts()->first(
            fn (string $text): bool => str_contains($text, $order->order_number)
        );

        $this->assertNotNull($statusText);
        $this->assertStringContainsString('En preparación', $statusText);
        $this->assertStringContainsString('Total', $statusText);

        $this->get('/pedido/'.$order->order_number)
            ->assertOk()
            ->assertSee($order->order_number);

        $this->getJson('/pedido/'.$order->tracking_token.'/status')
            ->assertOk()
            ->assertJsonPath('status', 'preparing');
    }

    public function test_status_change_sends_one_automatic_whatsapp_message_with_code_and_new_state(): void
    {
        config(['services.whatsapp.auto_notify' => true]);

        Http::fake([
            'https://evo-status.example/*' => Http::response(['key' => ['id' => 'mid-status']], 200),
        ]);

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'instance' => 'instStatus',
                'base_url' => 'https://evo-status.example',
                'api_key' => 'secret-status',
            ],
        ]);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'whatsapp',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => 'Juan',
            'customer_phone' => '142988487446682@lid',
            'customer_address' => 'Calle 123',
            'subtotal' => 100,
            'delivery_fee' => 25,
            'total' => 125,
        ]);

        $user = $this->owner($restaurant);

        $this->actingAs($user)
            ->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->patch(route('restaurant.operations.orders.status', $order->id), ['status' => 'preparing'])
            ->assertRedirect();

        $this->assertSame('preparing', $order->fresh()->status);

        $statusRequests = collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/instStatus'))
            ->filter(fn (array $pair) => ($pair[0]['number'] ?? '') === '142988487446682@lid')
            ->values();

        $this->assertCount(1, $statusRequests);

        $text = (string) ($statusRequests->first()[0]['text'] ?? '');

        $this->assertStringContainsString($order->order_number, $text);
        $this->assertStringContainsString('en preparación', $text);
        $this->assertStringContainsString('Estado:', $text);
    }

    public function test_status_change_notifies_every_state_including_ready_and_cancelled(): void
    {
        config(['services.whatsapp.auto_notify' => true]);

        Http::fake([
            'https://evo-status.example/*' => Http::response(['key' => ['id' => 'mid-status']], 200),
        ]);

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'instance' => 'instStatus',
                'base_url' => 'https://evo-status.example',
                'api_key' => 'secret-status',
            ],
        ]);

        $user = $this->owner($restaurant);
        $session = ['pin_verified' => true, 'pin_verified_at' => now()->timestamp];

        $readyOrder = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'dine_in',
            'source' => 'whatsapp',
            'status' => 'preparing',
            'payment_status' => 'pending',
            'customer_name' => 'Juan',
            'customer_phone' => '573153403148',
            'subtotal' => 100,
            'delivery_fee' => 0,
            'total' => 100,
        ]);

        $cancelledOrder = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'dine_in',
            'source' => 'whatsapp',
            'status' => 'preparing',
            'payment_status' => 'pending',
            'customer_name' => 'Ana',
            'customer_phone' => '573153403149',
            'subtotal' => 100,
            'delivery_fee' => 0,
            'total' => 100,
        ]);

        $this->actingAs($user)->withSession($session)
            ->patch(route('restaurant.operations.orders.status', $readyOrder->id), ['status' => 'ready'])
            ->assertRedirect();

        $this->actingAs($user)->withSession($session)
            ->patch(route('restaurant.operations.orders.status', $cancelledOrder->id), ['status' => 'cancelled', 'cancellation_reason' => 'Cliente canceló'])
            ->assertRedirect();

        $texts = $this->sentWhatsAppTexts();

        $this->assertTrue($texts->contains(fn (string $text) => str_contains($text, 'listo')));
        $this->assertTrue($texts->contains(fn (string $text) => str_contains($text, 'cancelado')));
    }
}
