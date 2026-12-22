<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\Zone;
use App\Services\AI\WhatsAppConversationStore;
use App\Support\PublicUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppDeliveryLocationCaptureTest extends TestCase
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

    private function fakeServices(): void
    {
        Http::fake([
            // Forzamos el respaldo determinístico del flujo conversacional.
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-location.example/*' => Http::response(['key' => ['id' => 'mid-location']], 200),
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
            'latitude' => 4.7110,
            'longitude' => -74.0721,
            'whatsapp_config' => [
                'instance' => 'instLocation',
                'base_url' => 'https://evo-location.example',
                'api_key' => 'secret-location',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ], $attributes));
    }

    private function product(Restaurant $restaurant): Product
    {
        return Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => 'Pizza Mía',
            'description' => '',
            'price' => 100,
            'available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 0,
            'sort_order' => 0,
        ]);
    }

    private function zone(Restaurant $restaurant): Zone
    {
        return Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 25,
            'estimated_minutes' => 20,
            'active' => true,
        ]);
    }

    private function textPayload(string $text, string $id, string $pushName = 'Cliente Prueba'): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => 'instLocation',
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
                'instance' => 'instLocation',
            ],
        ];
    }

    private function locationPayload(float $latitude, float $longitude, string $id, string $messageType = 'locationMessage'): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => 'instLocation',
            'data' => [
                'key' => [
                    'remoteJid' => self::PHONE.'@s.whatsapp.net',
                    'remoteJidAlt' => self::PHONE.'@s.whatsapp.net',
                    'senderPn' => self::PHONE.'@s.whatsapp.net',
                    'fromMe' => false,
                    'id' => $id,
                ],
                'pushName' => 'Cliente Prueba',
                'messageType' => $messageType,
                'message' => [
                    $messageType => [
                        'degreesLatitude' => $latitude,
                        'degreesLongitude' => $longitude,
                    ],
                ],
                'instance' => 'instLocation',
            ],
        ];
    }

    /**
     * Arranca un pedido a domicilio con platos, zona y nombre ya capturados.
     * Queda pendiente la dirección y el pago.
     */
    private function startDeliveryDraft(Restaurant $restaurant): void
    {
        $this->postJson('/webhooks/evolution/instLocation', $this->textPayload('Quiero 1 pizza para domicilio en Centro', 'loc-start-1'))
            ->assertOk();

        $this->postJson('/webhooks/evolution/instLocation', $this->textPayload('Me llamo Juan', 'loc-start-2'))
            ->assertOk();
    }

    private function sentWhatsAppTexts(): Collection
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

    private function finishDeliveryOrder(): Order
    {
        $this->postJson('/webhooks/evolution/instLocation', $this->textPayload('Mi dirección es Calle 123, barrio La Paz', 'loc-finish-1'))
            ->assertOk();

        $this->postJson('/webhooks/evolution/instLocation', $this->textPayload('Pago en efectivo', 'loc-finish-2'))
            ->assertOk();

        $this->postJson('/webhooks/evolution/instLocation', $this->textPayload('Si, confirmo', 'loc-finish-3'))
            ->assertOk();

        return Order::query()->latest('id')->firstOrFail();
    }

    public function test_location_message_saves_coordinates_in_draft_and_order(): void
    {
        $this->fakeServices();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        $this->startDeliveryDraft($restaurant);

        $this->postJson(
            '/webhooks/evolution/instLocation',
            $this->locationPayload(4.7110, -74.0721, 'loc-location-1'),
        )
            ->assertOk()
            ->assertJsonPath('restaurant_id', $restaurant->id)
            ->assertJsonPath('replied', true);

        $draft = $this->draft($restaurant);

        $this->assertEqualsWithDelta(4.7110, (float) $draft['delivery_latitude'], 0.0000001);
        $this->assertEqualsWithDelta(-74.0721, (float) $draft['delivery_longitude'], 0.0000001);

        $order = $this->finishDeliveryOrder();

        $this->assertSame('delivery', $order->order_type);
        $this->assertEqualsWithDelta(4.7110, (float) $order->delivery_latitude, 0.0000001);
        $this->assertEqualsWithDelta(-74.0721, (float) $order->delivery_longitude, 0.0000001);
    }

    public function test_live_location_message_saves_coordinates_in_draft(): void
    {
        $this->fakeServices();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        $this->startDeliveryDraft($restaurant);

        $this->postJson(
            '/webhooks/evolution/instLocation',
            $this->locationPayload(4.6500, -74.0900, 'loc-live-1', 'liveLocationMessage'),
        )
            ->assertOk()
            ->assertJsonPath('replied', true);

        $draft = $this->draft($restaurant);

        $this->assertEqualsWithDelta(4.6500, (float) $draft['delivery_latitude'], 0.0000001);
        $this->assertEqualsWithDelta(-74.0900, (float) $draft['delivery_longitude'], 0.0000001);
    }

    public function test_google_maps_link_in_text_saves_coordinates_in_draft_and_order(): void
    {
        $this->fakeServices();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        $this->startDeliveryDraft($restaurant);

        $this->postJson(
            '/webhooks/evolution/instLocation',
            $this->textPayload('Aquí está mi ubicación: https://www.google.com/maps/place/Casa/@4.7110,-74.0721,17z/data=abc', 'loc-maps-1'),
        )
            ->assertOk()
            ->assertJsonPath('replied', true);

        $draft = $this->draft($restaurant);

        $this->assertEqualsWithDelta(4.7110, (float) $draft['delivery_latitude'], 0.0000001);
        $this->assertEqualsWithDelta(-74.0721, (float) $draft['delivery_longitude'], 0.0000001);

        $order = $this->finishDeliveryOrder();

        $this->assertEqualsWithDelta(4.7110, (float) $order->delivery_latitude, 0.0000001);
        $this->assertEqualsWithDelta(-74.0721, (float) $order->delivery_longitude, 0.0000001);
    }

    public function test_mini_map_link_saves_coordinates_in_draft_and_order(): void
    {
        $this->fakeServices();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        $this->startDeliveryDraft($restaurant);

        $mapUrl = $this->sentWhatsAppTexts()
            ->map(fn (string $text): ?string => preg_match('~https?://\S+/u/\S+~', $text, $match) === 1 ? $match[0] : null)
            ->filter()
            ->last();

        $this->assertNotNull($mapUrl, 'La IA debe compartir el enlace rápido al mini mapa cuando faltan coordenadas.');

        $this->post($mapUrl, [
            'latitude' => 4.7110,
            'longitude' => -74.0721,
            'reference' => 'Casa de Juan, portón negro',
        ])->assertRedirect();

        $draft = $this->draft($restaurant);

        $this->assertEqualsWithDelta(4.7110, (float) $draft['delivery_latitude'], 0.0000001);
        $this->assertEqualsWithDelta(-74.0721, (float) $draft['delivery_longitude'], 0.0000001);
        $this->assertSame('Casa de Juan, portón negro', $draft['delivery_reference']);

        $order = $this->finishDeliveryOrder();

        $this->assertSame('delivery', $order->order_type);
        $this->assertEqualsWithDelta(4.7110, (float) $order->delivery_latitude, 0.0000001);
        $this->assertEqualsWithDelta(-74.0721, (float) $order->delivery_longitude, 0.0000001);
        $this->assertSame('Casa de Juan, portón negro', $order->delivery_reference);
    }

    public function test_delivery_flow_is_sequential_from_zone_to_location_to_name(): void
    {
        $this->fakeServices();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        // Paso 1 — solo zona: sin dirección ni enlace. pushName vacío.
        $this->postJson(
            '/webhooks/evolution/instLocation',
            $this->textPayload('Quiero 1 pizza para domicilio', 'seq-1', ''),
        )->assertOk();

        $step1 = strtolower((string) $this->sentWhatsAppTexts()->last());

        $this->assertStringContainsString('zona de envío', $step1);
        $this->assertStringContainsString('centro', $step1);
        $this->assertStringContainsString('1.', $step1);
        $this->assertStringNotContainsString('dirección', $step1);
        $this->assertStringNotContainsString('/u/', $step1);

        $draft1 = $this->draft($restaurant);

        $this->assertSame('', trim((string) $draft1['customer_name']));
        $this->assertSame(self::PHONE, $draft1['customer_phone']);

        // Paso 2 — elige zona: confirma la zona y pide solo ubicación/dirección.
        $this->postJson(
            '/webhooks/evolution/instLocation',
            $this->textPayload('Centro', 'seq-2', ''),
        )->assertOk();

        $step2 = (string) $this->sentWhatsAppTexts()->last();
        $step2Lower = strtolower($step2);

        $this->assertStringContainsString('zona elegida', $step2Lower);
        $this->assertStringContainsString('centro', $step2Lower);
        $this->assertStringContainsString('dirección', $step2Lower);
        $this->assertStringNotContainsString('a nombre de', $step2Lower);
        $this->assertSame(1, substr_count($step2, '/u/'));

        $mapUrl = preg_match('~https?://\S+/u/\S+~', $step2, $match) === 1 ? $match[0] : null;
        $this->assertNotNull($mapUrl);

        // Guardar la ubicación completa la dirección y avanza al nombre.
        $this->post($mapUrl, [
            'latitude' => 4.7110,
            'longitude' => -74.0721,
            'reference' => 'Casa de Juan, portón negro',
        ])->assertRedirect();

        $step3 = strtolower((string) $this->sentWhatsAppTexts()->last());

        $this->assertStringContainsString('a nombre de quién', $step3);
        $this->assertStringNotContainsString('/u/', $step3);
        $this->assertStringNotContainsString('dirección', $step3);

        $afterLocation = $this->draft($restaurant);

        $this->assertEqualsWithDelta(4.7110, (float) $afterLocation['delivery_latitude'], 0.0000001);
        $this->assertSame('', trim((string) $afterLocation['customer_name']));
        $this->assertSame(self::PHONE, $afterLocation['customer_phone']);

        // Paso 3 — nombre y luego pago, sin repetir el enlace.
        $this->postJson(
            '/webhooks/evolution/instLocation',
            $this->textPayload('Pedro', 'seq-3', ''),
        )->assertOk();

        $paymentPrompt = strtolower((string) $this->sentWhatsAppTexts()->last());

        $this->assertStringContainsString('pagar', $paymentPrompt);
        $this->assertStringNotContainsString('/u/', $paymentPrompt);

        $this->postJson(
            '/webhooks/evolution/instLocation',
            $this->textPayload('Pago en efectivo', 'seq-4', ''),
        )->assertOk();
        $this->postJson(
            '/webhooks/evolution/instLocation',
            $this->textPayload('Sí', 'seq-4b', ''),
        )->assertOk();

        $order = Order::query()->latest('id')->firstOrFail();

        $this->assertSame('Pedro', $order->customer_name);
        $this->assertSame(self::PHONE, $order->customer_phone);
        $this->assertEqualsWithDelta(4.7110, (float) $order->delivery_latitude, 0.0000001);
    }

    public function test_mini_map_link_requires_a_valid_signature(): void
    {
        $restaurant = $this->restaurant();

        $this->postJson('/ubicacion/'.$restaurant->id.'?recipient='.self::PHONE, [
            'latitude' => 4.7110,
            'longitude' => -74.0721,
        ])->assertForbidden();
    }

    public function test_location_link_uses_public_app_url_when_webhook_comes_from_docker(): void
    {
        config(['app.url' => 'http://127.0.0.1:8000']);

        $this->fakeServices();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        $this->postJson(
            '/webhooks/evolution/instLocation',
            $this->textPayload('Quiero 1 pizza para domicilio en Centro', 'docker-start-1'),
        )->assertOk();

        // El webhook entra desde Docker con un host interno que el cliente no
        // puede resolver; el enlace enviado debe usar APP_URL.
        $this->withHeaders(['Host' => 'host.docker.internal:8000'])
            ->postJson(
                '/webhooks/evolution/instLocation',
                $this->textPayload('Me llamo Juan', 'docker-start-2'),
            )
            ->assertOk();

        $mapUrl = $this->sentWhatsAppTexts()
            ->map(fn (string $text): ?string => preg_match('~https?://\S+/u/\S+~', $text, $match) === 1 ? $match[0] : null)
            ->filter()
            ->last();

        $this->assertNotNull($mapUrl, 'Debe enviarse el enlace de ubicación al cliente.');
        $this->assertStringStartsWith('http://127.0.0.1:8000/u/', $mapUrl);
        $this->assertStringNotContainsString('host.docker.internal', $mapUrl);

        // El enlace firmado debe abrir sin 403 usando el host público.
        $this->withHeaders(['Host' => '127.0.0.1:8000'])
            ->get($mapUrl)
            ->assertOk()
            ->assertSee('Confirma tu ubicación');
    }

    public function test_short_location_link_is_clean_and_rejects_invalid_codes(): void
    {
        $restaurant = $this->restaurant();

        $shortUrl = PublicUrl::shortLocationUrl($restaurant->id, self::PHONE, now()->addHour()->getTimestamp());

        $this->assertNotNull($shortUrl);
        $this->assertStringContainsString('/u/', $shortUrl);
        $this->assertStringNotContainsString('signature=', $shortUrl);
        $this->assertStringNotContainsString('recipient=', $shortUrl);

        $this->withHeaders(['Host' => '127.0.0.1:8000'])
            ->get($shortUrl)
            ->assertOk()
            ->assertSee('Confirma tu ubicación');

        $this->get('/u/not-a-valid-code')->assertNotFound();
    }

    public function test_location_link_is_not_repeated_in_the_next_turn(): void
    {
        $this->fakeServices();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        $this->postJson(
            '/webhooks/evolution/instLocation',
            $this->textPayload('Quiero 1 pizza para domicilio en Centro', 'no-repeat-1', ''),
        )->assertOk();

        $first = (string) $this->sentWhatsAppTexts()->last();

        $this->assertSame(1, substr_count($first, '/u/'));

        // Siguiente turno: la dirección sigue pendiente, pero el enlace ya se
        // envió y no debe repetirse.
        $this->postJson(
            '/webhooks/evolution/instLocation',
            $this->textPayload('¿Cuánto cuesta el envío?', 'no-repeat-2', ''),
        )->assertOk();

        $second = (string) $this->sentWhatsAppTexts()->last();

        $this->assertStringNotContainsString('/u/', $second);
        $this->assertStringContainsString('dirección', strtolower($second));
    }

    public function test_location_page_guides_mobile_users_and_returns_to_whatsapp_after_confirmation(): void
    {
        $restaurant = $this->restaurant();
        $shortUrl = PublicUrl::shortLocationUrl($restaurant->id, self::PHONE, now()->addHour()->getTimestamp());

        $this->assertNotNull($shortUrl);

        $path = parse_url($shortUrl, PHP_URL_PATH) ?: '/';

        $this->withHeaders(['Host' => '127.0.0.1:8000'])
            ->get($path)
            ->assertOk()
            ->assertSee('Confirma tu ubicación')
            ->assertSee('loc-guide', false)
            ->assertSee('Mueve el pin', false)
            ->assertSee('loc-quick', false)
            ->assertSee('Usar mi ubicación')
            ->assertSee('data-auto-submit="1"', false)
            ->assertSee('Se guarda automáticamente', false)
            ->assertSee('enterkeyhint="search"', false)
            ->assertSee('loc-submit-bar', false)
            ->assertSee('form="locationForm"', false)
            ->assertSee('position:fixed', false)
            ->assertSee('z-index:999', false)
            ->assertSee('safe-area-inset-bottom', false)
            ->assertSee('Enviar dirección por texto')
            ->assertSee('Confirmar ubicación');

        $response = $this->post($path, [
            'latitude' => 4.7110,
            'longitude' => -74.0721,
            'reference' => 'Casa verde, portón negro',
        ]);

        $response->assertRedirect();

        $location = (string) $response->headers->get('Location');
        $decoded = urldecode($location);

        $this->assertStringStartsWith('https://wa.me/', $location);
        $this->assertStringContainsString('UBI-', $decoded);
        $this->assertStringContainsString('Casa verde, portón negro', $decoded);

        $saved = $this->withHeaders(['Host' => '127.0.0.1:8000'])->get($path);

        $saved->assertOk()
            ->assertSee('Ubicación guardada')
            ->assertSee('Código de ubicación')
            ->assertSee('UBI-', false)
            ->assertSee('Volver a WhatsApp', false)
            ->assertSee('https://wa.me/', false)
            ->assertSee('Casa verde, portón negro');
    }
}
