<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\WhatsAppIdentity;
use App\Models\Zone;
use App\Services\AI\WhatsAppConversationStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppAiOrderAssistTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '573153403148';

    protected function setUp(): void
    {
        parent::setUp();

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
            'services.ai.first_contact_greeting' => false,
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
                'instance' => 'instAssist',
                'base_url' => 'https://evo-assist.example',
                'api_key' => 'secret-assist',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ], $attributes));
    }

    private function product(Restaurant $restaurant, string $name, float $price, int $sortOrder = 0, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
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
        ], $attributes));
    }

    private function zone(Restaurant $restaurant, array $attributes = []): Zone
    {
        return Zone::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 25,
            'estimated_minutes' => 20,
            'active' => true,
        ], $attributes));
    }

    private function payload(string $text, string $id, string $pushName = 'Cliente Prueba'): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => 'instAssist',
            'data' => [
                'key' => [
                    'remoteJid' => self::PHONE.'@s.whatsapp.net',
                    'remoteJidAlt' => self::PHONE.'@s.whatsapp.net',
                    'senderPn' => self::PHONE.'@s.whatsapp.net',
                    'fromMe' => false,
                    'id' => $id,
                ],
                'pushName' => $pushName,
                'messageType' => 'extendedTextMessage',
                'message' => [
                    'extendedTextMessage' => ['text' => $text],
                ],
                'instance' => 'instAssist',
            ],
        ];
    }

    private function fakeFallback(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-assist.example/*' => Http::response(['key' => ['id' => 'mid-assist']], 200),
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

    public function test_choosing_option_two_lists_dishes_with_prices_in_order(): void
    {
        config(['services.ai.first_contact_greeting' => true]);
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 35000, 1);
        $this->product($restaurant, 'Pizza Mía', 45000, 2);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Hola', 'assist-menu-1'))
            ->assertOk();

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('2', 'assist-menu-2'))
            ->assertOk()
            ->assertJsonPath('replied', true)
            ->assertJsonPath('used_ai', false);

        $menu = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('Menú disponible', $menu);
        $this->assertStringContainsString('Pargo frito', $menu);
        $this->assertStringContainsString('$35.000', $menu);
        $this->assertStringContainsString('Pizza Mía', $menu);
        $this->assertStringContainsString('$45.000', $menu);
        $this->assertStringContainsString('¿Qué plato quieres pedir y qué cantidad?', $menu);

        $this->assertLessThan(
            mb_strpos($menu, 'Pizza Mía'),
            mb_strpos($menu, 'Pargo frito'),
            'Los platos deben mostrarse en el orden configurado del menú.'
        );

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_menu_lists_sold_out_and_unavailable_dishes_as_agotado(): void
    {
        config(['services.ai.first_contact_greeting' => true]);
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 35000, 1);
        $this->product($restaurant, 'Pizza Mía', 45000, 2, ['is_sold_out' => true]);
        $this->product($restaurant, 'Jugo natural', 10000, 3, ['available' => false]);
        $this->product($restaurant, 'Postre del día', 12000, 4, ['stock' => 0]);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Hola', 'assist-sold-1'))
            ->assertOk();

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('2', 'assist-sold-2'))
            ->assertOk();

        $menu = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('Pargo frito', $menu);
        $this->assertStringContainsString('Pizza Mía', $menu);
        $this->assertStringContainsString('Jugo natural', $menu);
        $this->assertStringContainsString('Postre del día', $menu);
        $this->assertSame(3, substr_count($menu, '(AGOTADO)'));
        $this->assertSame(1, substr_count($menu, '$35.000'));
    }

    public function test_product_names_and_free_text_never_become_customer_name(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 100);
        $this->product($restaurant, 'Pizza Mía', 100);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload(
            'Quiero 1 pargo frito para domicilio en Centro, mi dirección es Calle 123',
            'assist-name-iso-1',
            'Pargo frito',
        ))->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertSame('', trim((string) $draft['customer_name']));
        $this->assertStringContainsString('a nombre de quién', strtolower((string) $this->outgoingTexts()->last()));

        // Responder con otro plato no debe guardarse como nombre.
        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Pizza Mía', 'assist-name-iso-2', 'Pargo frito'))
            ->assertOk();

        $this->assertSame('', trim((string) $this->draft($restaurant)['customer_name']));
        $this->assertStringContainsString('a nombre de quién', strtolower((string) $this->outgoingTexts()->last()));

        // Solo la respuesta directa a la solicitud del nombre se guarda.
        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Pedro', 'assist-name-iso-3', 'Pargo frito'))
            ->assertOk();

        $this->assertSame('Pedro', $this->draft($restaurant)['customer_name']);
        $this->assertSame(0, Order::count());
    }

    public function test_command_push_name_is_not_saved_as_customer_name(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 100);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload(
            'Quiero 1 pargo frito para domicilio en Centro, mi dirección es Calle 123',
            'assist-command-name-1',
            'menu',
        ))->assertOk();

        $this->assertSame('', trim((string) $this->draft($restaurant)['customer_name']));
        $this->assertStringContainsString('a nombre de quién', strtolower((string) $this->outgoingTexts()->last()));
    }

    public function test_ai_prevents_ordering_sold_out_or_over_stock_products(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 100, 1, ['stock' => 0, 'is_sold_out' => true]);
        $this->product($restaurant, 'Pizza Mía', 100, 2, ['stock' => 2]);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Quiero 1 pargo frito', 'assist-stock-1'))
            ->assertOk();

        $this->assertSame(0, Order::count());
        $this->assertCount(0, $this->draft($restaurant)['items']);
        $this->assertStringContainsString('agotado', strtolower((string) $this->outgoingTexts()->last()));

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Quiero 3 pizzas', 'assist-stock-2'))
            ->assertOk();

        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('solo quedan 2', strtolower((string) $this->outgoingTexts()->last()));

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('cambia la pizza a 2', 'assist-stock-3'))
            ->assertOk();

        $this->assertSame(2, (int) $this->draft($restaurant)['items'][0]['quantity']);
    }

    public function test_flow_always_asks_name_even_with_a_valid_push_name(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 100);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload(
            'Quiero 1 pargo frito para domicilio en Centro, mi dirección es Calle 123',
            'assist-always-name-1',
            'Cliente Prueba',
        ))->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertSame('', trim((string) $draft['customer_name']));
        $this->assertTrue((bool) $draft['awaiting_name']);
        $this->assertStringContainsString('a nombre de quién', strtolower((string) $this->outgoingTexts()->last()));

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Pedro', 'assist-always-name-2', 'Cliente Prueba'))
            ->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertSame('Pedro', $draft['customer_name']);
        $this->assertFalse((bool) $draft['awaiting_name']);
    }

    public function test_stock_one_is_deducted_to_zero_and_ai_warns_on_next_order(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $product = $this->product($restaurant, 'Pargo frito', 100, 1, ['stock' => 1]);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Quiero 1 pargo frito para retirar en el local', 'assist-stock-one-1'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Juan', 'assist-stock-one-2'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instAssist', $this->payload('efectivo', 'assist-stock-one-3'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Sí', 'assist-stock-one-3b'))
            ->assertOk();

        $this->assertSame(1, Order::count());

        $product->refresh();

        $this->assertSame(0, (int) $product->stock);
        $this->assertTrue((bool) $product->is_sold_out);
        $this->assertFalse((bool) $product->is_available);
        $this->assertFalse((bool) $product->available);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Quiero 1 pargo frito para retirar en el local', 'assist-stock-one-4'))
            ->assertOk();

        $this->assertSame(1, Order::count());
        $this->assertStringContainsString('agotado', strtolower((string) $this->outgoingTexts()->last()));
    }

    public function test_products_without_stock_limit_order_normally(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $product = $this->product($restaurant, 'Pargo frito', 100);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Quiero 1 pargo frito para retirar en el local', 'assist-no-stock-1'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Juan', 'assist-no-stock-2'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instAssist', $this->payload('efectivo', 'assist-no-stock-3'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Sí', 'assist-no-stock-3b'))
            ->assertOk();

        $this->assertSame(1, Order::count());

        $product->refresh();

        $this->assertNull($product->stock);
        $this->assertTrue((bool) $product->is_available);
        $this->assertSame('Juan', Order::query()->firstOrFail()->customer_name);
    }

    public function test_asking_what_a_dish_contains_answers_without_adding_it(): void
    {
        config(['services.ai.first_contact_greeting' => true]);
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 35000, 1, [
            'description' => 'Pargo frito con patacón, ensalada y limón.',
        ]);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('¿Qué trae el pargo frito?', 'assist-detail-1'))
            ->assertOk();

        $draft = $this->draft($restaurant);
        $reply = (string) $this->outgoingTexts()->last();

        $this->assertCount(0, $draft['items']);
        $this->assertNull($draft['order_type']);
        $this->assertStringContainsString('patacón', $reply);
        $this->assertStringContainsString('ensalada', $reply);
        $this->assertStringContainsString('¿Quieres pedirlo?', $reply);
        $this->assertSame(0, Order::count());
    }

    public function test_replacing_a_dish_updates_the_cart_and_the_order(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 35000);
        $this->product($restaurant, 'Ceviche mixto', 42000);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Quiero 1 pargo frito para retirar en el local', 'assist-replace-1'))
            ->assertOk();

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Cámbialo por ceviche mixto', 'assist-replace-2'))
            ->assertOk();

        $draft = $this->draft($restaurant);
        $reply = (string) $this->outgoingTexts()->last();

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Ceviche mixto', $draft['items'][0]['name']);
        $this->assertSame(1, (int) $draft['items'][0]['quantity']);
        $this->assertStringContainsString('Cambié Pargo frito por Ceviche mixto', $reply);
        $this->assertStringContainsString('Ceviche mixto', $reply);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Juan', 'assist-replace-3'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instAssist', $this->payload('efectivo', 'assist-replace-4'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Sí', 'assist-replace-4b'))
            ->assertOk();

        $order = Order::query()->firstOrFail();

        $this->assertSame('Ceviche mixto', $order->items()->firstOrFail()->product_name);
        $this->assertSame(1, (int) $order->items()->firstOrFail()->quantity);
    }

    public function test_agent_understands_corrections_for_customer_data_and_order_type(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 35000);
        $this->zone($restaurant);
        $north = $this->zone($restaurant, ['name' => 'Norte', 'delivery_fee' => 30]);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload(
            'Quiero 1 pargo frito para domicilio en Centro, mi dirección es Calle 123',
            'assist-correct-1',
        ))->assertOk();

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('No me llamo Pedro, me llamo Luisa', 'assist-correct-2'))
            ->assertOk();

        $this->assertSame('Luisa', $this->draft($restaurant)['customer_name']);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('En realidad mi número es 3001112233', 'assist-correct-3'))
            ->assertOk();

        $this->assertSame('3001112233', $this->draft($restaurant)['customer_phone']);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('La dirección correcta es Calle 99', 'assist-correct-4'))
            ->assertOk();

        $this->assertStringContainsString('calle 99', strtolower((string) $this->draft($restaurant)['customer_address']));

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('La zona correcta es Norte', 'assist-correct-5'))
            ->assertOk();

        $this->assertSame((int) $north->id, (int) $this->draft($restaurant)['zone_id']);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('No, no es domicilio, es para retirar', 'assist-correct-6'))
            ->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertSame('dine_in', $draft['order_type']);
        $this->assertSame('Luisa', $draft['customer_name']);
        $this->assertSame('3001112233', $draft['customer_phone']);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('efectivo', 'assist-correct-7'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Sí', 'assist-correct-7b'))
            ->assertOk();

        $order = Order::query()->firstOrFail();

        $this->assertSame('dine_in', $order->order_type);
        $this->assertSame('Pargo frito', $order->items()->firstOrFail()->product_name);
    }

    public function test_agent_understands_natural_item_corrections_like_no_mejor(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Encocado de camarón', 50000);
        $this->product($restaurant, 'Pargo frito', 35000);
        $this->product($restaurant, 'Ceviche mixto', 42000);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Encocado', 'assist-natural-1'))
            ->assertOk();

        $this->assertSame('Encocado de camarón', $this->draft($restaurant)['items'][0]['name']);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('No mejor un pargo frito', 'assist-natural-2'))
            ->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo frito', $draft['items'][0]['name']);
        $this->assertStringContainsString('Cambié Encocado de camarón por Pargo frito', (string) $this->outgoingTexts()->last());

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Te dije que un ceviche mixto', 'assist-natural-3'))
            ->assertOk();

        $this->assertSame('Ceviche mixto', $this->draft($restaurant)['items'][0]['name']);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Te dije que un pargo grito', 'assist-natural-4'))
            ->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo frito', $draft['items'][0]['name']);
    }

    public function test_agent_understands_no_solo_as_leaving_only_that_dish(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Encocado de camarón', 50000);
        $this->product($restaurant, 'Pargo frito', 35000);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Encocado', 'assist-only-1'))
            ->assertOk();

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('no solo un pargo frito', 'assist-only-2'))
            ->assertOk();

        $draft = $this->draft($restaurant);
        $reply = (string) $this->outgoingTexts()->last();

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo frito', $draft['items'][0]['name']);
        $this->assertSame(1, (int) $draft['items'][0]['quantity']);
        $this->assertStringContainsString('Dejé solo 1 x Pargo frito', $reply);
    }

    public function test_confirmation_phrase_push_name_is_never_saved_and_name_is_requested(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 100);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload(
            'Quiero 1 pargo frito para domicilio en Centro, mi dirección es Calle 123',
            'assist-name-1',
            'Ya la marque',
        ))->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertSame('', trim((string) $draft['customer_name']));
        $this->assertNotSame('Ya la marque', $draft['customer_name']);
        $this->assertFalse(WhatsAppIdentity::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('customer_name', 'Ya la marque')
            ->exists());

        $askReply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('a nombre de quién', $askReply);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Pedro', 'assist-name-2', 'Ya la marque'))
            ->assertOk();

        $this->assertSame('Pedro', $this->draft($restaurant)['customer_name']);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('efectivo', 'assist-name-3', 'Ya la marque'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Sí', 'assist-name-3b', 'Ya la marque'))
            ->assertOk();

        $order = Order::query()->firstOrFail();

        $this->assertSame('Pedro', $order->customer_name);
        $this->assertNotSame('Ya la marque', $order->customer_name);
    }

    public function test_received_order_confirmation_ends_with_tracking_link(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 100);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload(
            'Quiero 1 pargo frito para retirar en el local, me llamo Juan, pago efectivo',
            'assist-link-1',
        ))->assertOk();

        // Antes de crear el pedido se muestra el resumen con confirmación.
        $this->assertSame(0, Order::count());

        $summary = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('resumen de tu pedido', $summary);
        $this->assertStringContainsString('confirmamos el pedido', $summary);
        $this->assertStringContainsString('sí', $summary);

        $response = $this->postJson('/webhooks/evolution/instAssist', $this->payload('Sí', 'assist-link-2'))
            ->assertOk();

        $order = Order::query()->firstOrFail();

        $response->assertJsonPath('order_id', $order->id)
            ->assertJsonPath('order_number', $order->order_number);

        $confirmation = trim((string) $this->outgoingTexts()->last());
        $trackingUrl = url('/pedido/'.$order->order_number);

        $this->assertStringContainsString('PEDIDO '.$order->order_number.' RECIBIDO', $confirmation);
        $this->assertStringContainsString('Cliente: Juan', $confirmation);
        $this->assertStringContainsString('Teléfono: '.self::PHONE, $confirmation);
        $this->assertStringContainsString($trackingUrl, $confirmation);
        $this->assertStringEndsWith($trackingUrl, $confirmation);
    }

    public function test_order_for_another_person_asks_for_name_and_phone_and_waits_for_confirmation(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 100);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload(
            'Quiero 1 pargo frito para domicilio en Centro para mi mamá, mi dirección es Calle 123',
            'assist-other-1',
            'Cliente Prueba',
        ))->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertTrue((bool) $draft['recipient_is_other']);
        $this->assertSame('', trim((string) $draft['customer_name']));
        $this->assertSame('', trim((string) $draft['customer_phone']));
        $this->assertStringContainsString('a nombre de quién', strtolower((string) $this->outgoingTexts()->last()));

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('María', 'assist-other-2', 'Cliente Prueba'))
            ->assertOk();

        $this->assertSame('María', $this->draft($restaurant)['customer_name']);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('3001112233', 'assist-other-3', 'Cliente Prueba'))
            ->assertOk();

        $this->assertSame('3001112233', $this->draft($restaurant)['customer_phone']);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('efectivo', 'assist-other-4', 'Cliente Prueba'))
            ->assertOk();

        // Aún no se crea el pedido: primero se muestran todos los datos de
        // entrega (incluido el teléfono) para que el cliente pueda cambiarlos.
        $this->assertSame(0, Order::count());

        $summary = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('María', $summary);
        $this->assertStringContainsString('3001112233', $summary);
        $this->assertStringContainsString('Calle 123', $summary);
        $this->assertStringContainsString('Centro', $summary);
        $this->assertStringContainsString('¿Confirmamos el pedido', $summary);

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('cambia el nombre a Luisa', 'assist-other-5', 'Cliente Prueba'))
            ->assertOk();

        $this->assertSame(0, Order::count());
        $this->assertSame('Luisa', $this->draft($restaurant)['customer_name']);
        $this->assertStringContainsString('Luisa', (string) $this->outgoingTexts()->last());

        $this->postJson('/webhooks/evolution/instAssist', $this->payload('Sí', 'assist-other-6', 'Cliente Prueba'))
            ->assertOk();

        $order = Order::query()->firstOrFail();

        $this->assertSame('Luisa', $order->customer_name);
        $this->assertSame('3001112233', $order->customer_phone);
        $this->assertStringContainsString('calle 123', strtolower((string) $order->customer_address));
    }
}
