<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\Zone;
use App\Services\AI\WhatsAppConversationStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Cubre el pulido del mensaje de "Zona de envío", el parser de dirección con
 * comas, el manejo de teléfono en chats @lid y la geocodificación automática.
 */
class WhatsAppDeliveryRequestPolishingTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '3241848185';

    private const LID = '142988487446682@lid';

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
            'services.geocoding.enabled' => true,
            'services.geocoding.nominatim_url' => 'https://nominatim.openstreetmap.org/search',
            'services.geocoding.nominatim_reverse_url' => 'https://nominatim.openstreetmap.org/reverse',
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
            'whatsapp_provider' => 'evolution',
            'whatsapp' => '+573001112233',
            'phone' => '+573004445566',
            'address' => 'Av. Principal 100',
            'latitude' => 4.7110,
            'longitude' => -74.0721,
            'whatsapp_config' => [
                'instance' => 'instPolish',
                'base_url' => 'https://evo-polish.example',
                'api_key' => 'secret-polish',
                'accepts_transfer' => true,
                'accepts_cash' => true,
                'city' => 'Bogotá',
                'country' => 'Colombia',
                'country_code' => 'co',
            ],
        ], $attributes));
    }

    private function product(Restaurant $restaurant, string $name = 'Pizza Mía', float $price = 100): Product
    {
        return Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => $name,
            'description' => 'Producto de prueba',
            'price' => $price,
            'available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 0,
            'sort_order' => 0,
        ]);
    }

    private function zone(Restaurant $restaurant, string $name, float $fee): Zone
    {
        return Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => $name,
            'delivery_fee' => $fee,
            'estimated_minutes' => 20,
            'active' => true,
        ]);
    }

    private function payload(string $text, string $id, array $key = [], string $pushName = 'Cliente Prueba'): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => 'instPolish',
            'data' => [
                'key' => array_merge([
                    'remoteJid' => self::PHONE.'@s.whatsapp.net',
                    'remoteJidAlt' => self::PHONE.'@s.whatsapp.net',
                    'senderPn' => self::PHONE.'@s.whatsapp.net',
                    'fromMe' => false,
                    'id' => $id,
                ], $key),
                'pushName' => $pushName,
                'messageType' => 'extendedTextMessage',
                'message' => [
                    'extendedTextMessage' => ['text' => $text],
                ],
                'instance' => 'instPolish',
            ],
        ];
    }

    private function locationPayload(float $latitude, float $longitude, string $id, array $key = []): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => 'instPolish',
            'data' => [
                'key' => array_merge([
                    'remoteJid' => self::PHONE.'@s.whatsapp.net',
                    'remoteJidAlt' => self::PHONE.'@s.whatsapp.net',
                    'senderPn' => self::PHONE.'@s.whatsapp.net',
                    'fromMe' => false,
                    'id' => $id,
                ], $key),
                'pushName' => 'Cliente Prueba',
                'messageType' => 'locationMessage',
                'message' => [
                    'locationMessage' => [
                        'degreesLatitude' => $latitude,
                        'degreesLongitude' => $longitude,
                    ],
                ],
                'instance' => 'instPolish',
            ],
        ];
    }

    private function fakeServices(string $reverseName = 'Calle Norte 123, Bogotá, Colombia'): void
    {
        Http::fake(function (Request $request) use ($reverseName) {
            $url = $request->url();

            if (str_contains($url, 'generativelanguage.googleapis.com')) {
                return Http::response(['error' => 'Service Unavailable'], 503);
            }

            if (str_contains($url, 'nominatim.openstreetmap.org/reverse')) {
                return Http::response(['display_name' => $reverseName, 'address' => []], 200);
            }

            if (str_contains($url, 'nominatim.openstreetmap.org')) {
                return Http::response([
                    ['lat' => '4.7110000', 'lon' => '-74.0721000'],
                ], 200);
            }

            return Http::response(['key' => ['id' => 'mid-polish']], 200);
        });
    }

    private function outgoingTexts(): Collection
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/'))
            ->map(fn (array $pair) => (string) ($pair[0]['text'] ?? ''))
            ->values();
    }

    private function draft(Restaurant $restaurant, string $recipient = self::PHONE): array
    {
        return app(WhatsAppConversationStore::class)
            ->get($restaurant->id, $recipient)['draft'];
    }

    public function test_delivery_zone_request_is_numbered_and_lid_does_not_require_phone(): void
    {
        $this->fakeServices();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $centro = $this->zone($restaurant, 'Centro', 4000);
        $norte = $this->zone($restaurant, 'Norte / Urbanización', 6000);

        $lidKey = [
            'remoteJid' => self::LID,
            'remoteJidAlt' => null,
            'senderPn' => null,
        ];

        $send = fn (string $text, string $id) => $this->postJson(
            '/webhooks/evolution/instPolish',
            $this->payload($text, $id, $lidKey, 'Cliente LID'),
        )->assertOk();

        $send('Quiero 1 pizza para domicilio', 'zone-1');

        $request = (string) $this->outgoingTexts()->last();
        $requestLower = strtolower($request);

        $this->assertStringContainsString('zona de envío', $requestLower);
        $this->assertStringContainsString('1. centro — $4.000', $requestLower);
        $this->assertStringContainsString('2. norte / urbanización — $6.000', $requestLower);
        $this->assertStringContainsString('por favor elija una zona', $requestLower);
        $this->assertStringContainsString('número o el nombre', $requestLower);
        $this->assertStringNotContainsString('dirección', $requestLower);
        $this->assertStringNotContainsString('/ubicacion/', $requestLower);
        $this->assertStringNotContainsString('teléfono de contacto', $requestLower);
        $this->assertStringNotContainsString('número de contacto', $requestLower);

        $draft = $this->draft($restaurant, self::LID);
        $this->assertNull($draft['zone_id']);
        $this->assertTrue((bool) $draft['customer_phone_is_whatsapp']);

        // La zona se puede elegir por su número en la lista.
        $send('2', 'zone-2');

        $draft = $this->draft($restaurant, self::LID);
        $this->assertSame($norte->id, $draft['zone_id']);
        $this->assertNotSame($centro->id, $draft['zone_id']);
    }

    public function test_address_with_comma_is_preserved_and_geocoded_before_summary(): void
    {
        $this->fakeServices();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant, 'Centro', 4000);

        $send = fn (string $text, string $id) => $this->postJson(
            '/webhooks/evolution/instPolish',
            $this->payload($text, $id),
        )->assertOk();

        $send('Quiero 1 pizza para domicilio', 'comma-1');
        $send('Centro', 'comma-2');

        // Una dirección con coma no se parte: "Av, la playa" queda completa.
        $send('Av, la playa', 'comma-3');
        $send('Juan', 'comma-3b');

        $draft = $this->draft($restaurant);

        $this->assertSame('Juan', $draft['customer_name']);
        $this->assertSame('Av, la playa', $draft['customer_address']);
        $this->assertEqualsWithDelta(4.7110, (float) $draft['delivery_latitude'], 0.0000001);
        $this->assertEqualsWithDelta(-74.0721, (float) $draft['delivery_longitude'], 0.0000001);
        $this->assertTrue((bool) $draft['confirmation_required']);

        // El resumen final ya sale con las coordenadas geocodificadas.
        $send('Efectivo', 'comma-4');

        $summary = strtolower((string) $this->outgoingTexts()->last());
        $this->assertStringContainsString('resumen de tu pedido', $summary);
        $this->assertStringContainsString('dirección/referencia: av, la playa', $summary);
        $this->assertStringContainsString('sí', $summary);
        $this->assertSame(0, Order::count());

        $send('Sí', 'comma-5');

        $order = Order::query()->firstOrFail();
        $this->assertSame('Av, la playa', $order->customer_address);
        $this->assertSame('Juan', $order->customer_name);
        $this->assertEqualsWithDelta(4.7110, (float) $order->delivery_latitude, 0.0000001);
        $this->assertEqualsWithDelta(-74.0721, (float) $order->delivery_longitude, 0.0000001);
    }

    public function test_dish_named_with_question_mark_is_added_and_items_are_not_reasked(): void
    {
        $this->fakeServices();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);

        $send = fn (string $text, string $id) => $this->postJson(
            '/webhooks/evolution/instPolish',
            $this->payload($text, $id),
        )->assertOk();

        // El cliente responde con un signo de interrogación porque está
        // confirmando el plato que le ofrecieron.
        $send('Un pargo frito?', 'item-q-1');

        $draft = $this->draft($restaurant);

        $this->assertCount(1, $draft['items']);
        $this->assertSame('Pargo frito', $draft['items'][0]['name']);
        $this->assertSame(1, (int) $draft['items'][0]['quantity']);

        $reply = strtolower((string) $this->outgoingTexts()->last());
        $this->assertStringNotContainsString('qué platos', $reply);
        $this->assertStringNotContainsString('que platos', $reply);
    }

    public function test_availability_question_does_not_add_the_item(): void
    {
        $this->fakeServices();

        $restaurant = $this->restaurant();
        $this->product($restaurant, 'Pargo frito', 32000);

        $this->postJson(
            '/webhooks/evolution/instPolish',
            $this->payload('¿Tienen pargo frito?', 'availability-1'),
        )->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertCount(0, $draft['items']);
        $this->assertSame(0, Order::count());
    }

    public function test_question_while_zone_pending_answers_and_reasks_zone_to_advance(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, 'generativelanguage.googleapis.com')) {
                return Http::response([
                    'candidates' => [
                        ['content' => ['parts' => [['text' => 'Abrimos de 11:00 a 22:00.']]]],
                    ],
                ], 200);
            }

            if (str_contains($url, 'nominatim.openstreetmap.org')) {
                return Http::response([['lat' => '4.7110000', 'lon' => '-74.0721000']], 200);
            }

            return Http::response(['key' => ['id' => 'mid-zone-reask']], 200);
        });

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant, 'Centro', 4000);
        $this->zone($restaurant, 'Morro', 6000);

        $send = fn (string $text, string $id) => $this->postJson(
            '/webhooks/evolution/instPolish',
            $this->payload($text, $id),
        )->assertOk();

        $send('Quiero 1 pizza para domicilio', 'reask-1');

        // El cliente pregunta otra cosa en lugar de elegir la zona.
        $send('¿A qué hora abren?', 'reask-2');

        $last = strtolower((string) $this->outgoingTexts()->last());

        // Se responde la duda y se vuelve a pedir elegir la zona para avanzar.
        $this->assertStringContainsString('abrimos', $last);
        $this->assertStringContainsString('zona de envío', $last);
        $this->assertStringContainsString('por favor elija', $last);
        $this->assertStringContainsString('1. centro', $last);
        $this->assertStringContainsString('2. morro', $last);
    }

    public function test_location_pin_autodetects_zone_and_reference(): void
    {
        $this->fakeServices('Calle Norte 123, Bogotá, Colombia');

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant, 'Centro', 4000);
        $norte = $this->zone($restaurant, 'Norte / Urbanización', 6000);

        $this->postJson('/webhooks/evolution/instPolish', $this->payload('Quiero 1 pizza para domicilio', 'pin-1'))
            ->assertOk();

        $this->postJson(
            '/webhooks/evolution/instPolish',
            $this->locationPayload(4.7300, -74.0500, 'pin-2'),
        )->assertOk();

        $draft = $this->draft($restaurant);

        $this->assertSame($norte->id, $draft['zone_id']);
        $this->assertEqualsWithDelta(4.7300, (float) $draft['delivery_latitude'], 0.0000001);
        $this->assertEqualsWithDelta(-74.0500, (float) $draft['delivery_longitude'], 0.0000001);
        $this->assertStringContainsString('norte', strtolower((string) $draft['delivery_reference']));
        $this->assertNotSame('Ubicación compartida por WhatsApp', $draft['delivery_reference']);
    }
}
