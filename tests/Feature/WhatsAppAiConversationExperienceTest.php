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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppAiConversationExperienceTest extends TestCase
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
                'instance' => 'instExp',
                'base_url' => 'https://evo-exp.example',
                'api_key' => 'secret-exp',
                'accepts_transfer' => true,
                'accepts_cash' => true,
                'horarios' => 'Lunes a domingo de 11:00 a 22:00',
            ],
        ], $attributes));
    }

    private function product(Restaurant $restaurant, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => 'Pizza Mía',
            'description' => 'Pizza con queso, tomate y albahaca',
            'price' => 100,
            'available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 15,
            'sort_order' => 0,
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

    private function payload(string $text, string $id, string $phone = self::PHONE, string $pushName = 'Cliente Prueba'): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => 'instExp',
            'data' => [
                'key' => [
                    'remoteJid' => $phone.'@s.whatsapp.net',
                    'remoteJidAlt' => $phone.'@s.whatsapp.net',
                    'senderPn' => $phone.'@s.whatsapp.net',
                    'fromMe' => false,
                    'id' => $id,
                ],
                'pushName' => $pushName,
                'messageType' => 'extendedTextMessage',
                'message' => [
                    'extendedTextMessage' => ['text' => $text],
                ],
                'instance' => 'instExp',
            ],
        ];
    }

    private function fakeFallback(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-exp.example/*' => Http::response(['key' => ['id' => 'mid-exp']], 200),
        ]);
    }

    private function fakeAiQuestionAnswer(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                $body = (string) data_get($request->data(), 'contents.0.parts.0.text', '');

                if (str_contains($body, 'ingredientes')) {
                    return Http::response($this->gemini('La pizza lleva queso, tomate y albahaca. ¿Seguimos con tu pedido?'), 200);
                }

                return Http::response($this->gemini('Perfecto, sigo con tu pedido.'), 200);
            }

            return Http::response(['key' => ['id' => 'mid-exp']], 200);
        });
    }

    private function gemini(string $text): array
    {
        return [
            'candidates' => [
                ['content' => ['parts' => [['text' => $text]]]],
            ],
        ];
    }

    private function outgoingTexts(): Collection
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/'))
            ->map(fn (array $pair) => (string) ($pair[0]['text'] ?? ''))
            ->values();
    }

    private function draft(Restaurant $restaurant, string $phone = self::PHONE): array
    {
        return app(WhatsAppConversationStore::class)
            ->get($restaurant->id, $phone)['draft'];
    }

    public function test_intermediate_question_uses_business_context_and_preserves_draft(): void
    {
        $this->fakeAiQuestionAnswer();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Quiero 2 pizzas para domicilio en Centro', 'exp-q-1'))
            ->assertOk();

        $before = $this->draft($restaurant);

        $this->assertSame(2, (int) $before['items'][0]['quantity']);
        $this->assertNotNull($before['zone_id']);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('¿Qué ingredientes tiene la pizza?', 'exp-q-2'))
            ->assertOk();

        $after = $this->draft($restaurant);

        $this->assertSame(2, (int) $after['items'][0]['quantity']);
        $this->assertSame($before['zone_id'], $after['zone_id']);
        $this->assertSame(0, Order::count());

        $reply = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('queso', strtolower($reply));
        $this->assertStringContainsString('albahaca', strtolower($reply));

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return false;
            }

            $body = (string) data_get($request->data(), 'contents.0.parts.0.text', '');

            return str_contains($body, 'Pizza con queso')
                && str_contains($body, 'Centro')
                && str_contains($body, 'ingredientes');
        });

        // El estado del pedido se conserva y se puede cerrar después.
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Me llamo Juan, mi dirección es Calle 123', 'exp-q-3'))
            ->assertOk();

        $this->postJson('/webhooks/evolution/instExp', $this->payload('efetivo', 'exp-q-4'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Sí', 'exp-q-5'))
            ->assertOk();

        $order = Order::query()->firstOrFail();

        $this->assertSame(2, (int) $order->items()->firstOrFail()->quantity);
        $this->assertSame('efectivo', $order->payment_method);
        $this->assertSame(self::PHONE, $order->customer_phone);
    }

    public function test_typo_efetivo_shows_summary_before_confirming(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'instance' => 'instExp',
                'base_url' => 'https://evo-exp.example',
                'api_key' => 'secret-exp',
                'accepts_transfer' => false,
                'accepts_cash' => true,
            ],
        ]);

        $this->product($restaurant, ['name' => 'Pargo frito', 'price' => 100, 'description' => 'Pargo frito con patacón']);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Quiero 1 pargo frito para domicilio en Centro', 'typo-cash-1'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Me llamo Juan', 'typo-cash-2'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Mi dirección es Calle 123', 'typo-cash-3'))->assertOk();

        $this->assertSame(0, Order::count());

        $this->postJson('/webhooks/evolution/instExp', $this->payload('efetivo', 'typo-cash-4'))->assertOk();

        // El typo "efetivo" elige efectivo, pero primero se muestra el resumen.
        $this->assertSame(0, Order::count());
        $this->assertSame('efectivo', $this->draft($restaurant)['payment_method']);

        $summary = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('resumen de tu pedido', $summary);
        $this->assertStringContainsString('confirmamos el pedido', $summary);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Sí', 'typo-cash-5'))->assertOk();

        $order = Order::query()->firstOrFail();

        $this->assertSame('efectivo', $order->payment_method);
        $this->assertSame(self::PHONE, $order->customer_phone);
    }

    public function test_typo_neki_and_transf_are_recognized_as_payment_methods(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'instance' => 'instExp',
                'base_url' => 'https://evo-exp.example',
                'api_key' => 'secret-exp',
                'accepts_transfer' => true,
                'accepts_cash' => true,
                'payment_methods' => ['efectivo', 'nequi', 'daviplata', 'transferencia'],
            ],
        ]);

        $this->product($restaurant, ['name' => 'Pargo frito', 'price' => 100, 'description' => 'Pargo frito con patacón']);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Quiero 1 pargo frito', 'typo-neki-1', '573000000001'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Carlos Alberto', 'typo-neki-2', '573000000001'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('neki', 'typo-neki-3', '573000000001'))->assertOk();

        $this->assertSame('nequi', $this->draft($restaurant, '573000000001')['payment_method']);
        $this->assertSame(0, Order::count());

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Quiero 1 pargo frito', 'typo-transf-1', '573000000002'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Ana María', 'typo-transf-2', '573000000002'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('transf', 'typo-transf-3', '573000000002'))->assertOk();

        $this->assertSame('transferencia', $this->draft($restaurant, '573000000002')['payment_method']);
        $this->assertSame(0, Order::count());
    }

    public function test_grouped_delivery_message_shows_summary_before_confirming(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'instance' => 'instExp',
                'base_url' => 'https://evo-exp.example',
                'api_key' => 'secret-exp',
                'accepts_transfer' => false,
                'accepts_cash' => true,
            ],
        ]);

        $this->product($restaurant);
        $this->zone($restaurant);

        $this->postJson(
            '/webhooks/evolution/instExp',
            $this->payload('Hola, quiero 2 pizzas para domicilio en Centro, me llamo Juan, vivo en Calle 123, pago efetivo', 'grouped-1'),
        )->assertOk();

        // Se muestra el resumen y se pide confirmación, sin crear la orden aún.
        $this->assertSame(0, Order::count());

        $summary = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('juan', $summary);
        $this->assertStringContainsString('calle 123', $summary);
        $this->assertStringContainsString('efectivo', $summary);
        $this->assertStringContainsString('confirmamos el pedido', $summary);
        $this->assertStringNotContainsString('/u/', $summary);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Sí', 'grouped-2'))->assertOk();

        $order = Order::query()->firstOrFail();

        $this->assertSame(2, (int) $order->items()->firstOrFail()->quantity);
        $this->assertSame('Juan', $order->customer_name);
        $this->assertStringContainsString('calle 123', strtolower((string) $order->customer_address));
        $this->assertSame('efectivo', $order->payment_method);
        $this->assertSame(self::PHONE, $order->customer_phone);

        $confirmation = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString($order->order_number, $confirmation);
        $this->assertStringNotContainsString('/u/', $confirmation);
    }

    public function test_delivery_flow_asks_zone_then_address_one_at_a_time(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Quiero 2 pizzas para domicilio', 'seq-flow-1'))
            ->assertOk();

        $zonePrompt = strtolower((string) $this->outgoingTexts()->last());

        $this->assertSame(0, Order::count());
        $this->assertStringContainsString('zona de envío', $zonePrompt);
        $this->assertStringContainsString('centro', $zonePrompt);
        $this->assertStringNotContainsString('dirección', $zonePrompt);
        $this->assertStringNotContainsString('/u/', $zonePrompt);

        // Paso 2: elige zona y solo se pide ubicación/dirección.
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Centro', 'seq-flow-2'))
            ->assertOk();

        $addressPrompt = (string) $this->outgoingTexts()->last();
        $addressPromptLower = strtolower($addressPrompt);

        $this->assertStringContainsString('zona elegida', $addressPromptLower);
        $this->assertStringContainsString('dirección', $addressPromptLower);
        $this->assertStringNotContainsString('a nombre de', $addressPromptLower);
        $this->assertSame(1, substr_count($addressPrompt, '/u/'));

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Calle 123', 'seq-flow-3'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Juan', 'seq-flow-3b'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('efetivo', 'seq-flow-4'))
            ->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Sí', 'seq-flow-4b'))
            ->assertOk();

        $order = Order::query()->firstOrFail();

        $this->assertSame('Juan', $order->customer_name);
        $this->assertStringContainsString('calle 123', strtolower((string) $order->customer_address));
        $this->assertSame('efectivo', $order->payment_method);
        $this->assertSame(self::PHONE, $order->customer_phone);
    }

    public function test_no_after_item_keeps_cart_and_advances_to_delivery_data(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'instance' => 'instExp',
                'base_url' => 'https://evo-exp.example',
                'api_key' => 'secret-exp',
                'accepts_transfer' => false,
                'accepts_cash' => true,
            ],
        ]);

        $this->product($restaurant, ['name' => 'Pargo frito', 'price' => 100, 'description' => 'Pargo frito con patacón']);
        $this->zone($restaurant);

        // El cliente elige un plato.
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Pargo frito', 'no-item-1'))->assertOk();

        // Y responde la cantidad.
        $this->postJson('/webhooks/evolution/instExp', $this->payload('1', 'no-item-2'))->assertOk();

        // Cuando el asistente pregunta si quiere agregar algo más, responde "No".
        $this->postJson('/webhooks/evolution/instExp', $this->payload('No', 'no-item-3'))->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame(1, (int) $draft['items'][0]['quantity']);
        $this->assertSame(0, Order::count());

        $reply = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringNotContainsString('qué platos', $reply);
        $this->assertStringNotContainsString('qué platos y cantidades', $reply);
        $this->assertTrue(
            str_contains($reply, 'domicilio')
                || str_contains($reply, 'retirar')
                || str_contains($reply, 'zona')
                || str_contains($reply, 'dirección'),
            'Debe avanzar al siguiente paso sin reiniciar el menú: '.$reply
        );

        // El pedido se puede completar y conserva el ítem original.
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Es para domicilio en Centro, me llamo Juan, vivo en Calle 123', 'no-item-4'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('efetivo', 'no-item-5'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Sí', 'no-item-5b'))->assertOk();

        $order = Order::query()->firstOrFail();

        $this->assertSame('Pargo frito', $order->items()->firstOrFail()->product_name);
        $this->assertSame(1, (int) $order->items()->firstOrFail()->quantity);
    }

    public function test_nada_mas_solo_eso_y_listo_keep_cart_and_advance(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, ['name' => 'Pargo frito', 'price' => 100, 'description' => 'Pargo frito con patacón']);
        $this->zone($restaurant);

        $cases = [
            '573000000010' => 'Nada más',
            '573000000011' => 'Solo eso',
            '573000000012' => 'Listo',
        ];

        foreach ($cases as $phone => $phrase) {
            $this->postJson('/webhooks/evolution/instExp', $this->payload('Pargo frito', 'more-'.$phone.'-1', $phone))->assertOk();
            $this->postJson('/webhooks/evolution/instExp', $this->payload($phrase, 'more-'.$phone.'-2', $phone))->assertOk();

            $draft = $this->draft($restaurant, $phone);

            $this->assertCount(1, $draft['items']);
            $this->assertSame(1, (int) $draft['items'][0]['quantity']);

            $reply = strtolower((string) $this->outgoingTexts()->last());

            $this->assertStringNotContainsString('qué platos', $reply);
        }

        $this->assertSame(0, Order::count());
    }

    public function test_ai_transient_failure_is_retried_before_fallback(): void
    {
        config(['services.ai.retry_delay_ms' => 0]);

        $calls = 0;

        Http::fake(function (Request $request) use (&$calls) {
            if (str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                $calls++;

                if ($calls === 1) {
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }

                return Http::response($this->gemini('Respuesta tras el reintento.'), 200);
            }

            return Http::response(['key' => ['id' => 'mid-retry']], 200);
        });

        $restaurant = $this->restaurant();
        $this->product($restaurant);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Hola, quiero hacer un pedido', 'retry-1'))
            ->assertOk()
            ->assertJsonPath('used_ai', true)
            ->assertJsonPath('replied', true);

        $this->assertSame(2, $calls);
        $this->assertStringContainsString('Respuesta tras el reintento.', (string) $this->outgoingTexts()->last());
    }

    public function test_question_is_answered_with_context_when_ai_is_unavailable(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('¿A qué zonas hacen domicilio?', 'faq-zones-1'))
            ->assertOk();

        $reply = (string) $this->outgoingTexts()->last();

        $this->assertStringContainsString('Centro', $reply);
        $this->assertStringNotContainsString('asistente automático', strtolower($reply));
    }

    public function test_name_and_address_are_kept_separate(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, ['name' => 'Pargo frito', 'price' => 100]);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Quiero 1 pargo frito para domicilio en Centro', 'name-addr-1'))->assertOk();

        // Mientras se pide la dirección, un nombre suelto no debe guardarse.
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Carlos Alberto', 'name-addr-2'))->assertOk();

        $afterName = $this->draft($restaurant);

        $this->assertSame('', trim((string) $afterName['customer_name']));
        $this->assertSame('', trim((string) $afterName['customer_address']));

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Calle 20 # 5-40, barrio La Playa', 'name-addr-3'))->assertOk();

        // Cuando el flujo pide el nombre, la respuesta directa sí se guarda.
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Carlos Alberto', 'name-addr-4'))->assertOk();

        $afterAddress = $this->draft($restaurant);

        $this->assertSame('Carlos Alberto', $afterAddress['customer_name']);
        $this->assertStringContainsString('Calle 20', (string) $afterAddress['customer_address']);
    }

    public function test_combined_name_and_address_message_keeps_name_out_of_address(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, ['name' => 'Pargo frito', 'price' => 100]);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Quiero 1 pargo frito para domicilio en Centro', 'combined-1'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Me llamo Juan, mi dirección es Calle 123', 'combined-2'))->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertSame('Juan', $draft['customer_name']);
        $this->assertStringContainsString('Calle 123', (string) $draft['customer_address']);
        $this->assertStringNotContainsString('Juan', (string) $draft['customer_address']);
    }

    public function test_customer_can_correct_saved_name_address_and_phone(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, ['name' => 'Pargo frito', 'price' => 100]);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Quiero 1 pargo frito para domicilio en Centro', 'correct-1'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Carlos Alberto', 'correct-2'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Calle 20 # 5-40', 'correct-3'))->assertOk();

        $this->postJson('/webhooks/evolution/instExp', $this->payload('cambia el nombre a Pedro', 'correct-4'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('mi dirección es Calle 99 # 1-2', 'correct-5'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('mi teléfono es 3001234567', 'correct-6'))->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertSame('Pedro', $draft['customer_name']);
        $this->assertStringContainsString('Calle 99', (string) $draft['customer_address']);
        $this->assertSame('3001234567', $draft['customer_phone']);
    }

    public function test_missing_push_name_asks_for_name_once_and_saves_it_in_order(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, ['name' => 'Pargo frito', 'price' => 100]);
        $this->zone($restaurant);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Quiero 1 pargo frito para domicilio en Centro', 'noname-1', self::PHONE, ''))->assertOk();

        // El cliente entrega la dirección sin dar su nombre: no debe usarse como
        // nombre del pedido.
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Calle 20 # 5-40, barrio La Playa', 'noname-2', self::PHONE, ''))->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertSame('', trim((string) $draft['customer_name']));
        $this->assertStringContainsString('calle 20', strtolower((string) $draft['customer_address']));

        $askReply = strtolower((string) $this->outgoingTexts()->last());
        $this->assertStringContainsString('a nombre de quién', $askReply);

        // Al responder el nombre queda guardado y no se vuelve a pedir.
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Pedro', 'noname-3', self::PHONE, ''))->assertOk();

        $this->assertSame('Pedro', $this->draft($restaurant)['customer_name']);
        $this->assertTrue(
            WhatsAppIdentity::query()
                ->where('restaurant_id', $restaurant->id)
                ->where('customer_name', 'Pedro')
                ->exists()
        );

        $this->postJson('/webhooks/evolution/instExp', $this->payload('efectivo', 'noname-4', self::PHONE, ''))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('Sí', 'noname-4b', self::PHONE, ''))->assertOk();

        $order = Order::query()->firstOrFail();

        $this->assertSame('Pedro', $order->customer_name);
        $this->assertStringNotContainsString('a nombre de quién', strtolower((string) $this->outgoingTexts()->last()));
    }

    public function test_labeled_grouped_delivery_reply_parses_name_zone_and_address(): void
    {
        $this->fakeFallback();

        $restaurant = $this->restaurant();
        $this->product($restaurant, ['name' => 'Pargo frito', 'price' => 100]);
        $this->zone($restaurant, ['name' => 'Centro', 'delivery_fee' => 25]);
        $north = $this->zone($restaurant, ['name' => 'Norte', 'delivery_fee' => 30]);

        $this->postJson('/webhooks/evolution/instExp', $this->payload('Quiero 1 pargo frito para domicilio', 'labeled-1'))->assertOk();
        $this->postJson('/webhooks/evolution/instExp', $this->payload('nombre: Juan, zona: 2, dirección: Calle 20 # 5-40', 'labeled-2'))->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertSame('Juan', $draft['customer_name']);
        $this->assertSame((int) $north->id, (int) $draft['zone_id']);
        $this->assertStringContainsString('calle 20', strtolower((string) $draft['customer_address']));
    }
}
