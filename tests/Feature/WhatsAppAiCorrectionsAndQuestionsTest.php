<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\PaymentValidator;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use App\Services\AI\WhatsAppConversationStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppAiCorrectionsAndQuestionsTest extends TestCase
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
            'address' => 'Av. Principal 100',
            'whatsapp_config' => [
                'instance' => 'instFix',
                'base_url' => 'https://evo-fix.example',
                'api_key' => 'secret-fix',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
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

    private function payload(string $text, string $id): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => 'instFix',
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
                'instance' => 'instFix',
            ],
        ];
    }

    private function fakeFallback(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-fix.example/*' => Http::response(['key' => ['id' => 'mid-fix']], 200),
        ]);
    }

    private function fakeAi(string $answer): void
    {
        Http::fake(function (Request $request) use ($answer) {
            $url = $request->url();

            if (str_contains($url, 'generativelanguage.googleapis.com')) {
                return Http::response([
                    'candidates' => [
                        ['content' => ['parts' => [['text' => $answer]]]],
                    ],
                ], 200);
            }

            if (str_contains($url, 'nominatim.openstreetmap.org')) {
                return Http::response([], 200);
            }

            return Http::response(['key' => ['id' => 'mid-fix']], 200);
        });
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

    private function send(string $text, string $id): void
    {
        $this->postJson('/webhooks/evolution/instFix', $this->payload($text, $id))->assertOk();
    }

    public function test_correcting_a_dish_mid_flow_updates_pedido_and_keeps_flow(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 35000, 1);
        $this->product($restaurant, 'Ceviche mixto', 42000, 2);
        $this->zone($restaurant);

        $this->send('Quiero 1 pargo frito para domicilio en Centro, mi dirección es Calle 123', 'fix-dish-1');

        $this->assertSame('Pargo frito', $this->draft($restaurant)['items'][0]['name']);

        // El agente está pidiendo el nombre; el cliente se equivoca de plato.
        $this->send('me equivoqué, era un ceviche mixto', 'fix-dish-2');

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Ceviche mixto', $draft['items'][0]['name']);
        $this->assertSame(1, (int) $draft['items'][0]['quantity']);
        $this->assertSame('', trim((string) $draft['customer_name']));
        $this->assertSame(0, Order::count());

        $reply = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('Cambié Pargo frito por Ceviche mixto', $reply);
        $this->assertStringContainsString('a nombre de quién', strtolower($reply));

        // El pedido sigue su curso con el plato corregido.
        $this->send('Juan', 'fix-dish-3');
        $this->send('efectivo', 'fix-dish-4');
        $this->send('Si', 'fix-dish-5');

        $order = Order::query()->firstOrFail();

        $this->assertSame('Ceviche mixto', $order->items()->firstOrFail()->product_name);
        $this->assertSame('Juan', $order->customer_name);
    }

    public function test_correcting_the_zone_mid_flow_updates_pedido_and_keeps_flow(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pizza Mía', 45000);
        $centro = $this->zone($restaurant, 'Centro', 25);
        $norte = $this->zone($restaurant, 'Norte', 40);

        $this->send('Quiero 1 pizza para domicilio en Centro', 'fix-zone-1');

        $this->assertSame((int) $centro->id, (int) $this->draft($restaurant)['zone_id']);

        $this->send('me equivoqué, la zona es Norte', 'fix-zone-2');

        $draft = $this->draft($restaurant);

        $this->assertSame((int) $norte->id, (int) $draft['zone_id']);
        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pizza Mía', $draft['items'][0]['name']);

        // El flujo continúa pidiendo la dirección y luego cierra el pedido con
        // la zona corregida, sin reiniciar el pedido.
        $this->send('Calle 123', 'fix-zone-3');
        $this->send('Juan', 'fix-zone-4');
        $this->send('efectivo', 'fix-zone-5');
        $this->send('Si', 'fix-zone-6');

        $order = Order::query()->firstOrFail();

        $this->assertSame((int) $norte->id, (int) $order->zone_id);
        $this->assertSame('delivery', $order->order_type);
        $this->assertSame('Pizza Mía', $order->items()->firstOrFail()->product_name);
    }

    public function test_correcting_the_name_mid_flow_updates_pedido_and_keeps_flow(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pizza Mía', 45000);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 pizza para domicilio en Centro', 'fix-name-1');
        $this->send('Calle 123', 'fix-name-2');
        $this->send('Carlos', 'fix-name-3');

        $this->assertSame('Carlos', $this->draft($restaurant)['customer_name']);

        $this->send('me equivoqué, mi nombre es Luisa', 'fix-name-4');

        $draft = $this->draft($restaurant);

        $this->assertSame('Luisa', $draft['customer_name']);
        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pizza Mía', $draft['items'][0]['name']);
        $this->assertSame(0, Order::count());

        $this->send('efectivo', 'fix-name-5');
        $this->send('Si', 'fix-name-6');

        $this->assertSame('Luisa', Order::query()->firstOrFail()->customer_name);
    }

    public function test_question_mid_flow_answers_and_preserves_loaded_data(): void
    {
        $this->fakeAi('El envío a tu zona cuesta $25. ¿Cómo prefieres pagar?');

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pizza Mía', 45000);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 2 pizzas para domicilio en Centro', 'fix-q-1');
        $this->send('Calle 123', 'fix-q-2');
        $this->send('Me llamo Juan', 'fix-q-3');

        $before = $this->draft($restaurant);

        $this->assertSame(2, (int) $before['items'][0]['quantity']);
        $this->assertNotNull($before['zone_id']);
        $this->assertSame('Juan', $before['customer_name']);
        $this->assertStringContainsString('Calle 123', (string) $before['customer_address']);

        // Pregunta en medio del flujo (falta el pago).
        $this->send('¿Cuánto cuesta el envío?', 'fix-q-4');

        $after = $this->draft($restaurant);

        $this->assertSame(2, (int) $after['items'][0]['quantity']);
        $this->assertSame($before['zone_id'], $after['zone_id']);
        $this->assertSame('Juan', $after['customer_name']);
        $this->assertStringContainsString('Calle 123', (string) $after['customer_address']);
        $this->assertSame(0, Order::count());

        $reply = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('$25', $reply);
        $this->assertStringContainsString('pagar', strtolower($reply));

        // La IA recibió los datos ya cargados para responder con contexto y
        // retomar el pedido sin reiniciarlo.
        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return false;
            }

            $body = (string) data_get($request->data(), 'contents.0.parts.0.text', '');

            return str_contains($body, 'Platos: 2 x Pizza Mía')
                && str_contains($body, 'Nombre: Juan')
                && str_contains($body, 'Dirección: Calle 123');
        });

        // El pedido se puede cerrar después sin perder nada.
        $this->send('efectivo', 'fix-q-5');
        $this->send('Si', 'fix-q-6');

        $order = Order::query()->firstOrFail();

        $this->assertSame(2, (int) $order->items()->firstOrFail()->quantity);
        $this->assertSame('Juan', $order->customer_name);
        $this->assertStringContainsString('Calle 123', (string) $order->customer_address);
    }

    public function test_question_mid_flow_while_ai_is_unavailable_answers_and_reasks_next_step(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pizza Mía', 45000);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 2 pizzas para domicilio en Centro', 'fix-qdown-1');

        $before = $this->draft($restaurant);

        $this->assertSame(2, (int) $before['items'][0]['quantity']);
        $this->assertNotNull($before['zone_id']);

        // Con la IA caída la duda se responde con datos reales del restaurante
        // y, aun así, se retoma el pedido indicando el siguiente paso.
        $this->send('¿Cuánto cuesta el envío?', 'fix-qdown-2');

        $after = $this->draft($restaurant);

        $this->assertSame(2, (int) $after['items'][0]['quantity']);
        $this->assertSame($before['zone_id'], $after['zone_id']);
        $this->assertSame(0, Order::count());

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('centro', $reply);
        $this->assertStringContainsString('dirección', $reply);
        $this->assertStringNotContainsString('asistente automático', $reply);
    }

    public function test_side_words_are_not_counted_as_extra_dishes(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Arroz marinero', 30000, 2);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 pargo frito con patacones y arroz', 'fix-side-1');

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo frito', $draft['items'][0]['name']);
        $this->assertSame(1, (int) $draft['items'][0]['quantity']);

        foreach ($this->outgoingTexts() as $text) {
            $this->assertStringNotContainsString('Arroz marinero', $text);
        }
    }

    public function test_preference_mid_flow_is_saved_acknowledged_and_keeps_the_pedido(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);
        $centro = $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 pargo frito para domicilio', 'fix-pref-1');

        $this->assertNull($this->draft($restaurant)['zone_id']);

        // Preferencia expresada mientras el flujo espera la zona.
        $this->send('Acompañado con patacones', 'fix-pref-2');

        $draft = $this->draft($restaurant);

        $this->assertStringContainsString('patacones', strtolower((string) $draft['notes']));
        $this->assertCount(1, $draft['items']);
        $this->assertNull($draft['zone_id']);
        $this->assertSame(0, Order::count());

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('anoté', $reply);
        $this->assertStringContainsString('patacones', $reply);

        // El flujo sigue su curso y el pedido cierra con la preferencia.
        $this->send('Centro', 'fix-pref-3');
        $this->send('Calle 123', 'fix-pref-4');
        $this->send('Juan', 'fix-pref-5');
        $this->send('efectivo', 'fix-pref-6');
        $this->send('Si', 'fix-pref-7');

        $order = Order::query()->firstOrFail();

        $this->assertSame((int) $centro->id, (int) $order->zone_id);
        $this->assertStringContainsString('patacones', strtolower((string) $order->notes));
    }

    public function test_additional_with_other_words_is_acknowledged_and_shown_in_confirmation(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 pargo frito para domicilio en Centro', 'fix-add-1');
        $this->send('Calle 123', 'fix-add-2');
        $this->send('Juan', 'fix-add-3');

        // Falta el pago: el cliente pide un adicional con otra redacción.
        $this->send('Quiero un adicional de maduro', 'fix-add-4');

        $draft = $this->draft($restaurant);

        $this->assertStringContainsString('maduro', strtolower((string) $draft['notes']));
        $this->assertNull($draft['payment_method']);
        $this->assertSame(0, Order::count());

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('adicional', $reply);
        $this->assertStringContainsString('maduro', $reply);
        $this->assertStringContainsString('pagar', $reply);

        $this->send('efectivo', 'fix-add-5');
        $this->send('Si', 'fix-add-6');

        $order = Order::query()->firstOrFail();
        $confirmation = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('maduro', strtolower((string) $order->notes));
        $this->assertStringContainsString('adicional', $confirmation);
        $this->assertStringContainsString('maduro', $confirmation);
    }

    public function test_extra_preference_with_bare_con_phrase_is_acknowledged(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 pargo frito para domicilio', 'fix-extra-1');

        $this->send('con papas a la francesa', 'fix-extra-2');

        $draft = $this->draft($restaurant);

        $this->assertStringContainsString('papas a la francesa', strtolower((string) $draft['notes']));
        $this->assertCount(1, $draft['items']);
        $this->assertNull($draft['zone_id']);
        $this->assertSame(0, Order::count());

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('papas a la francesa', $reply);
    }

    public function test_additional_in_the_same_message_as_the_order_is_detected(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Arroz marinero', 30000, 2);
        $this->zone($restaurant, 'Centro', 25);

        // El cliente pone el pedido y el adicional juntos en un solo mensaje.
        $this->send('Quiero 1 pargo frito con patacones y arroz', 'fix-combined-1');

        $draft = $this->draft($restaurant);
        $notes = strtolower((string) $draft['notes']);

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo frito', $draft['items'][0]['name']);
        $this->assertStringContainsString('patacones', $notes);
        $this->assertStringContainsString('arroz', $notes);
        $this->assertSame(0, Order::count());

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('anoté', $reply);
        $this->assertStringContainsString('patacones', $reply);
    }

    public function test_combined_message_with_a_second_real_dish_is_not_saved_as_note(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Ceviche mixto', 42000, 2);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 pargo frito con ceviche mixto', 'fix-two-dishes-1');

        $draft = $this->draft($restaurant);
        $names = array_map(static fn (array $item): string => $item['name'], $draft['items']);

        $this->assertContains('Pargo frito', $names);
        $this->assertContains('Ceviche mixto', $names);
        $this->assertNull($draft['notes']);
    }

    public function test_zone_list_is_shown_only_once_per_message(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pizza Mía', 45000);
        $this->zone($restaurant, 'Centro', 25);
        $this->zone($restaurant, 'Norte', 40);

        $this->send('Quiero 2 pizzas para domicilio', 'fix-zone-once-1');

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertSame(1, substr_count($reply, 'zona de envío'));
        $this->assertSame(1, substr_count($reply, '1. centro'));
        $this->assertSame(1, substr_count($reply, '2. norte'));
    }

    public function test_ai_zone_answer_does_not_duplicate_the_zone_list(): void
    {
        $this->fakeAi('Hacemos domicilio a Centro ($25) y Norte ($40). ¿Cuál eliges?');

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pizza Mía', 45000);
        $this->zone($restaurant, 'Centro', 25);
        $this->zone($restaurant, 'Norte', 40);

        $this->send('Quiero 2 pizzas para domicilio', 'fix-zone-dup-1');
        $this->send('¿A cuánto el domicilio?', 'fix-zone-dup-2');

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertSame(1, substr_count($reply, 'centro'));
        $this->assertSame(1, substr_count($reply, 'norte'));
        $this->assertStringNotContainsString('por favor elija', $reply);
    }

    public function test_payment_selection_shows_summary_and_requires_confirmation(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 pargo frito para domicilio en Centro', 'fix-summary-1');
        $this->send('Calle 123', 'fix-summary-2');
        $this->send('Juan', 'fix-summary-3');

        // Al elegir el método de pago aún NO se crea el pedido.
        $this->send('efectivo', 'fix-summary-4');

        $this->assertSame(0, Order::count());

        $summary = (string) $this->outgoingTexts()->last();
        $summaryLower = strtolower($summary);

        $this->assertStringContainsString('Pargo frito', $summary);
        $this->assertStringContainsString('Envío:', $summary);
        $this->assertStringContainsString('Total', $summary);
        $this->assertStringContainsString('Centro', $summary);
        $this->assertStringContainsString('Calle 123', $summary);
        $this->assertStringContainsString('Cliente: Juan', $summary);
        $this->assertStringContainsString('Efectivo', $summary);
        $this->assertStringContainsString('confirmamos el pedido', $summaryLower);
        $this->assertStringContainsString('indícame si quieres cambiar algo', $summaryLower);

        // Con "Sí" se crea y el enlace de seguimiento queda al final.
        $this->send('Sí', 'fix-summary-5');

        $order = Order::query()->firstOrFail();
        $confirmation = trim((string) $this->outgoingTexts()->last());
        $trackingUrl = url('/pedido/'.$order->order_number);

        $this->assertSame('efectivo', $order->payment_method);
        $this->assertStringContainsString('PEDIDO '.$order->order_number.' RECIBIDO', $confirmation);
        $this->assertStringEndsWith($trackingUrl, $confirmation);
    }

    public function test_customer_can_change_something_after_summary_before_confirming(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 pargo frito para domicilio en Centro', 'fix-change-1');
        $this->send('Calle 123', 'fix-change-2');
        $this->send('Juan', 'fix-change-3');
        $this->send('efectivo', 'fix-change-4');

        $this->assertSame(0, Order::count());

        // Tras el resumen el cliente corrige la dirección, sin crear la orden.
        $this->send('cambia la dirección a Calle 999', 'fix-change-5');

        $this->assertSame(0, Order::count());

        $draft = $this->draft($restaurant);

        $this->assertStringContainsString('Calle 999', (string) $draft['customer_address']);

        $summary = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('Calle 999', $summary);
        $this->assertStringContainsString('confirmamos el pedido', strtolower($summary));

        $this->send('Sí', 'fix-change-6');

        $order = Order::query()->firstOrFail();

        $this->assertStringContainsString('Calle 999', (string) $order->customer_address);
    }

    public function test_ambiguous_item_asks_which_variant_without_adding(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Pargo a la plancha', 34000, 2);

        $this->send('Quiero un pargo', 'fix-amb-1');

        $draft = $this->draft($restaurant);

        $this->assertCount(0, $draft['items']);
        $this->assertSame(0, Order::count());

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('te refieres', $reply);
        $this->assertStringContainsString('pargo frito', $reply);
        $this->assertStringContainsString('pargo a la plancha', $reply);

        // Al aclarar con el nombre completo se agrega el plato correcto.
        $this->send('Pargo a la plancha', 'fix-amb-2');

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo a la plancha', $draft['items'][0]['name']);
        $this->assertNull($draft['pending_clarification']);
    }

    public function test_clarification_accepts_distinctive_word_and_clears_pending(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Pargo a la plancha', 34000, 2);

        $this->send('Quiero un pargo', 'fix-clar-1');

        $this->assertCount(0, $this->draft($restaurant)['items']);

        // "el frito" apunta sin ambigüedad a "Pargo frito".
        $this->send('el frito', 'fix-clar-2');

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo frito', $draft['items'][0]['name']);
        $this->assertNull($draft['pending_clarification']);
    }

    public function test_clarification_accepts_numeric_selection(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Pargo a la plancha', 34000, 2);

        $this->send('Quiero un pargo', 'fix-num-1');

        // "1" elige la primera opción ofrecida.
        $this->send('1', 'fix-num-2');

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo frito', $draft['items'][0]['name']);
        $this->assertNull($draft['pending_clarification']);
    }

    public function test_clarification_accepts_ordinal_second_option(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Pargo a la plancha', 34000, 2);

        $this->send('Quiero un pargo', 'fix-ord-1');

        // "el segundo" elige la segunda opción ofrecida.
        $this->send('el segundo', 'fix-ord-2');

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo a la plancha', $draft['items'][0]['name']);
        $this->assertNull($draft['pending_clarification']);
    }

    public function test_clarification_accepts_abbreviation_of_distinctive_word(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Pargo a la plancha', 34000, 2);

        $this->send('Quiero un pargo', 'fix-abbr-1');

        // "planch" es abreviatura de "plancha".
        $this->send('planch', 'fix-abbr-2');

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo a la plancha', $draft['items'][0]['name']);
        $this->assertNull($draft['pending_clarification']);
    }

    public function test_clarification_reasks_same_options_when_answer_does_not_match(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Pargo a la plancha', 34000, 2);

        $this->send('Quiero un pargo', 'fix-miss-1');

        // "sushi" no corresponde a ninguna opción: se vuelve a preguntar.
        $this->send('sushi', 'fix-miss-2');

        $draft = $this->draft($restaurant);

        $this->assertCount(0, $draft['items']);
        $this->assertNotNull($draft['pending_clarification']);

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('te refieres', $reply);
        $this->assertStringContainsString('pargo frito', $reply);
        $this->assertStringContainsString('pargo a la plancha', $reply);
    }

    public function test_repeated_ambiguity_escalates_to_manager(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $restaurant->update([
            'whatsapp_config' => array_merge((array) $restaurant->whatsapp_config, [
                'manager_phone' => '573009998877',
            ]),
        ]);

        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Pargo a la plancha', 34000, 2);

        $this->send('Quiero un pargo', 'fix-esc-1');
        $this->send('pargo', 'fix-esc-2');
        $this->send('pargo', 'fix-esc-3');

        $draft = $this->draft($restaurant);

        $this->assertTrue((bool) $draft['needs_review']);
        $this->assertStringContainsString('aclarar', strtolower((string) $draft['review_reason']));
        $this->assertStringContainsString('revisión', strtolower((string) $draft['notes']));
        $this->assertSame(0, Order::count());

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('revisión', $reply);
        $this->assertStringContainsString('encargado', $reply);

        $managerAlert = collect(Http::recorded())
            ->map(fn (array $pair): string => (string) ($pair[0]['text'] ?? ''))
            ->first(fn (string $text): bool => str_contains($text, 'Aviso'));

        $this->assertNotNull($managerAlert);
        $this->assertStringContainsString('Motivo', $managerAlert);
    }

    public function test_unrecognized_dish_while_zone_pending_lets_ai_clarify(): void
    {
        $this->fakeAi('No tenemos cóctel en el menú. ¿Quieres ver las opciones?');

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 Pargo frito para domicilio', 'fix-ai-1');
        $this->send('Quiero un cóctel', 'fix-ai-2');

        $draft = $this->draft($restaurant);

        // No reinicia ni pierde el plato ya anotado.
        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo frito', $draft['items'][0]['name']);

        // La IA responde al plato inexistente en vez de repetir solo la zona.
        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('no tenemos cóctel', $reply);
    }

    public function test_ambiguous_variant_while_zone_pending_asks_only_clarification(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Pargo a la plancha', 34000, 2);
        $this->product($restaurant, 'Arroz marinero', 30000, 3);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 Arroz marinero para domicilio', 'fix-clz-1');
        $this->send('Quiero un pargo', 'fix-clz-2');

        $draft = $this->draft($restaurant);

        // No agrega la variante ambigua: conserva lo ya pedido y pide aclarar.
        $this->assertCount(1, $draft['items']);
        $this->assertSame('Arroz marinero', $draft['items'][0]['name']);
        $this->assertNotNull($draft['pending_clarification']);

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('te refieres', $reply);
        $this->assertStringContainsString('pargo frito', $reply);
        $this->assertStringContainsString('pargo a la plancha', $reply);
    }

    public function test_out_of_common_request_while_zone_pending_marks_review_without_blocking(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $restaurant->update([
            'whatsapp_config' => array_merge((array) $restaurant->whatsapp_config, [
                'manager_phone' => '573009998877',
            ]),
        ]);

        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 Pargo frito para domicilio', 'fix-rare-1');
        $this->send('Quiero un descuento', 'fix-rare-2');

        $draft = $this->draft($restaurant);

        $this->assertTrue((bool) $draft['needs_review']);
        $this->assertSame('review', $draft['status']);
        $this->assertStringContainsString('revisión', strtolower((string) $draft['notes']));

        // No se bloquea el flujo: el plato ya anotado se conserva.
        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo frito', $draft['items'][0]['name']);

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('revisión', $reply);
        $this->assertStringContainsString('encargado', $reply);

        $managerAlert = collect(Http::recorded())
            ->map(fn (array $pair): string => (string) ($pair[0]['text'] ?? ''))
            ->first(fn (string $text): bool => str_contains($text, 'Aviso'));

        $this->assertNotNull($managerAlert);
    }

    public function test_explicit_human_request_marks_review_and_notifies_manager(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $restaurant->update([
            'whatsapp_config' => array_merge((array) $restaurant->whatsapp_config, [
                'manager_phone' => '573009998877',
            ]),
        ]);

        $this->product($restaurant, 'Pargo frito', 32000);

        $this->send('Quiero hablar con el encargado', 'fix-human-1');

        $draft = $this->draft($restaurant);

        $this->assertTrue((bool) $draft['needs_review']);
        $this->assertStringContainsString('encargado', strtolower((string) $draft['review_reason']));
        $this->assertStringContainsString('revisión', strtolower((string) $draft['notes']));

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('revisión', $reply);
        $this->assertStringContainsString('encargado', $reply);

        $managerAlert = collect(Http::recorded())
            ->map(fn (array $pair): string => (string) ($pair[0]['text'] ?? ''))
            ->first(fn (string $text): bool => str_contains($text, 'Aviso'));

        $this->assertNotNull($managerAlert);

        // No se bloquea el flujo: puede seguir con el pedido.
        $this->assertCount(0, $draft['items']);
    }

    public function test_multiline_order_adds_unambiguous_items_and_only_asks_about_ambiguous_one(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Pargo a la plancha', 34000, 2);
        $this->product($restaurant, 'Limonada natural', 6000, 3);
        $this->zone($restaurant, 'Centro', 25);

        $this->send("1 pargo\n1 limonada natural", 'multi-1');

        $draft = $this->draft($restaurant);
        $names = array_column($draft['items'], 'name');

        $this->assertContains('Limonada natural', $names);
        $this->assertNotContains('Pargo frito', $names);
        $this->assertNotContains('Pargo a la plancha', $names);
        $this->assertSame(1, (int) $draft['items'][0]['quantity']);
        $this->assertNotNull($draft['pending_clarification']);
        $this->assertEqualsCanonicalizing(
            ['Pargo frito', 'Pargo a la plancha'],
            array_column($draft['pending_clarification'], 'name'),
        );

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('pargo frito', $reply);
        $this->assertStringContainsString('pargo a la plancha', $reply);
        $this->assertStringNotContainsString('limonada', $reply);

        $this->send('el frito', 'multi-2');

        $draft = $this->draft($restaurant);
        $names = array_column($draft['items'], 'name');

        $this->assertContains('Pargo frito', $names);
        $this->assertContains('Limonada natural', $names);
        $this->assertCount(2, $draft['items']);
        $this->assertNull($draft['pending_clarification']);
    }

    public function test_multiline_order_parses_each_line_as_separate_item(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Limonada natural', 6000, 2);
        $this->zone($restaurant, 'Centro', 25);

        $this->send("1 pargo frito\n2 limonadas", 'multi-ok-1');

        $draft = $this->draft($restaurant);

        $this->assertCount(2, $draft['items']);
        $this->assertNull($draft['pending_clarification']);

        $items = collect($draft['items'])->keyBy('name');

        $this->assertSame(1, (int) $items['Pargo frito']['quantity']);
        $this->assertSame(2, (int) $items['Limonada natural']['quantity']);

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('zona', $reply);
    }

    public function test_human_escalation_sets_needs_human_and_notifies_restaurant_without_manager_phone(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);

        $this->send('Quiero hablar con el encargado', 'human-direct-1');

        $draft = $this->draft($restaurant);

        $this->assertTrue((bool) ($draft['needs_human'] ?? false));
        $this->assertTrue((bool) $draft['needs_review']);
        $this->assertStringContainsString('Quiero hablar con el encargado', (string) $draft['review_customer_message']);

        $alertsToRestaurant = collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/message/sendText/')
                && str_ends_with((string) ($pair[0]['number'] ?? ''), '5491199999999'))
            ->map(fn (array $pair): string => (string) ($pair[0]['text'] ?? ''));

        $this->assertTrue($alertsToRestaurant->contains(fn (string $text): bool => str_contains($text, 'Aviso')));

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('revisión', $reply);
        $this->assertStringContainsString('encargado', $reply);
    }

    public function test_human_request_notifies_payment_validators_and_appears_in_orders_panel(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $restaurant->update([
            'whatsapp_config' => array_merge((array) $restaurant->whatsapp_config, [
                'manager_phone' => '573009998877',
            ]),
        ]);

        PaymentValidator::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Ana',
            'phone' => '573001112233',
            'active' => true,
        ]);
        PaymentValidator::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Inactivo',
            'phone' => '573004445566',
            'active' => false,
        ]);

        $this->product($restaurant, 'Pargo frito', 32000);

        $this->send('Quiero hablar con el encargado', 'human-panel-1');

        $sentNumbers = collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/message/sendText/'))
            ->map(fn (array $pair): string => (string) ($pair[0]['number'] ?? ''));

        $this->assertTrue($sentNumbers->contains('573009998877'));
        $this->assertTrue($sentNumbers->contains('573001112233'));
        $this->assertTrue($sentNumbers->contains('+5491199999999'));
        $this->assertFalse($sentNumbers->contains('573004445566'));

        $alert = collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/message/sendText/'))
            ->map(fn (array $pair): string => (string) ($pair[0]['text'] ?? ''))
            ->first(fn (string $text): bool => str_contains($text, 'Aviso'));

        $this->assertNotNull($alert);
        $this->assertStringContainsString('Quiero hablar con el encargado', $alert);

        $owner = User::query()->create([
            'business_id' => $restaurant->business_id,
            'name' => 'Owner',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => bcrypt('0000'),
            'role' => User::ROLE_OWNER,
            'active' => true,
        ]);

        $this->actingAs($owner)
            ->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('Solicitud de atención humana')
            ->assertSee('Quiero hablar con el encargado');
    }

    public function test_inline_order_with_connector_adds_clear_item_and_asks_only_ambiguous_one(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Pargo a la plancha', 34000, 2);
        $this->product($restaurant, 'Limonada natural', 6000, 3);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('una limonada y un pargo', 'inline-1');

        $draft = $this->draft($restaurant);
        $names = array_column($draft['items'], 'name');

        $this->assertContains('Limonada natural', $names);
        $this->assertNotContains('Pargo frito', $names);
        $this->assertNotContains('Pargo a la plancha', $names);
        $this->assertNotNull($draft['pending_clarification']);
        $this->assertEqualsCanonicalizing(
            ['Pargo frito', 'Pargo a la plancha'],
            array_column($draft['pending_clarification'], 'name'),
        );

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('pargo frito', $reply);
        $this->assertStringContainsString('pargo a la plancha', $reply);
        $this->assertStringNotContainsString('limonada', $reply);

        $this->send('el frito', 'inline-2');

        $draft = $this->draft($restaurant);
        $names = array_column($draft['items'], 'name');

        $this->assertContains('Pargo frito', $names);
        $this->assertContains('Limonada natural', $names);
        $this->assertCount(2, $draft['items']);
    }

    public function test_order_separated_by_enter_or_inline_connector_recognizes_both_items(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000, 1);
        $this->product($restaurant, 'Limonada natural', 6000, 2);
        $this->zone($restaurant, 'Centro', 25);

        $this->send("una limonada\nun pargo frito", 'enter-order-1');

        $draft = $this->draft($restaurant);

        $this->assertCount(2, $draft['items']);
        $this->assertEqualsCanonicalizing(
            ['Pargo frito', 'Limonada natural'],
            array_column($draft['items'], 'name'),
        );

        app(WhatsAppConversationStore::class)->forget($restaurant->id, self::PHONE);

        $this->send('1 limonada, 1 pargo frito', 'comma-order-1');

        $draft2 = $this->draft($restaurant);

        $this->assertCount(2, $draft2['items']);
        $this->assertEqualsCanonicalizing(
            ['Pargo frito', 'Limonada natural'],
            array_column($draft2['items'], 'name'),
        );
    }

    public function test_ai_human_contact_promise_without_backend_is_replaced_by_direct_contact(): void
    {
        $this->fakeAi('Voy a contactar al encargado para que te ayude con eso.');

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);

        $this->send('¿Tienen servicio para eventos grandes?', 'ai-promise-1');

        $reply = (string) $this->outgoingTexts()->last();
        $lower = strtolower($reply);

        $this->assertStringNotContainsString('voy a contactar', $lower);
        $this->assertStringNotContainsString('contactaré al encargado', $lower);
        $this->assertStringContainsString('+5491199999999', $reply);
    }

    public function test_help_request_explains_how_to_order_and_use_location_link(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('No entiendo cómo pedir ni cómo usar el enlace', 'help-1');

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('uno por línea', $reply);
        $this->assertStringContainsString('confirmar ubicación', $reply);
        $this->assertStringContainsString('dirección', $reply);
        $this->assertCount(0, $this->draft($restaurant)['items']);
    }

    public function test_repeated_letters_confirm_the_order(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 pargo frito para domicilio en Centro', 'repeat-confirm-1');
        $this->send('Calle 123', 'repeat-confirm-2');
        $this->send('Juan', 'repeat-confirm-3');
        $this->send('efectivo', 'repeat-confirm-4');

        $this->assertSame(0, Order::count());

        $this->send('Siiii', 'repeat-confirm-5');

        $this->assertSame(1, Order::count());
    }

    public function test_repeated_letters_no_after_item_keeps_cart_and_advances(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 pargo frito', 'repeat-no-1');
        $this->send('Nooo', 'repeat-no-2');

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame(1, (int) $draft['items'][0]['quantity']);
        $this->assertSame(0, Order::count());

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertTrue(
            str_contains($reply, 'domicilio')
                || str_contains($reply, 'retirar')
                || str_contains($reply, 'zona')
                || str_contains($reply, 'dirección'),
            'Debe avanzar al siguiente paso sin reiniciar el menú: '.$reply
        );
    }

    public function test_typo_in_dish_name_adds_the_closest_product(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Encocado de camarón', 42000);

        $this->send('Quiero 1 enfocado de camaron', 'typo-dish-1');

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Encocado de camarón', $draft['items'][0]['name']);
        $this->assertSame(1, (int) $draft['items'][0]['quantity']);
    }

    public function test_uncertain_reply_offers_confirm_or_correct_and_option_one_creates_order(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 pargo frito para domicilio en Centro', 'choice-1-1');
        $this->send('Calle 123', 'choice-1-2');
        $this->send('Juan', 'choice-1-3');
        $this->send('efectivo', 'choice-1-4');

        $this->send('no se', 'choice-1-5');

        $reply = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('Sí, confirmar', $reply);
        $this->assertStringContainsString('No, corregir', $reply);
        $this->assertTrue((bool) $this->draft($restaurant)['confirmation_choice_required']);
        $this->assertSame(0, Order::count());

        $this->send('1', 'choice-1-6');

        $this->assertSame(1, Order::count());
    }

    public function test_uncertain_reply_option_two_does_not_create_order(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);
        $this->zone($restaurant, 'Centro', 25);

        $this->send('Quiero 1 pargo frito para domicilio en Centro', 'choice-2-1');
        $this->send('Calle 123', 'choice-2-2');
        $this->send('Juan', 'choice-2-3');
        $this->send('efectivo', 'choice-2-4');
        $this->send('no se', 'choice-2-5');
        $this->send('2', 'choice-2-6');

        $this->assertSame(0, Order::count());
        $this->assertFalse((bool) $this->draft($restaurant)['confirmation_choice_required']);
        $this->assertCount(1, $this->draft($restaurant)['items']);

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('qué quieres cambiar', $reply);
    }
}
