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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Cubre la resolución/persistencia del teléfono desde Evolution API
 * (@s.whatsapp.net y @lid) y el autocompletado de ubicación con confirmación.
 */
class WhatsAppPhoneIdentityAndLocationAutocompleteTest extends TestCase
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
                'instance' => 'instPhone',
                'base_url' => 'https://evo-phone.example',
                'api_key' => 'secret-phone',
                'accepts_transfer' => true,
                'accepts_cash' => true,
                'city' => 'Bogotá',
                'country' => 'Colombia',
                'country_code' => 'co',
            ],
        ], $attributes));
    }

    private function product(Restaurant $restaurant): Product
    {
        return Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => 'Pizza Mía',
            'description' => 'Pizza con queso',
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

    private function payload(string $text, string $id, array $key = [], string $pushName = 'Cliente Prueba'): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => 'instPhone',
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
                'instance' => 'instPhone',
            ],
        ];
    }

    private function fakeServices(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://nominatim.openstreetmap.org/*' => Http::response([
                ['lat' => '4.7110000', 'lon' => '-74.0721000'],
            ], 200),
            'https://evo-phone.example/*' => Http::response(['key' => ['id' => 'mid-phone']], 200),
        ]);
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

    private function assertNeverAsksForPhone(Collection $texts): void
    {
        foreach ($texts as $text) {
            $lower = strtolower($text);

            $this->assertStringNotContainsString('número de contacto', $lower, 'No debe volver a pedir el teléfono: '.$text);
            $this->assertStringNotContainsString('numero de contacto', $lower, 'No debe volver a pedir el teléfono: '.$text);
            $this->assertStringNotContainsString('teléfono de contacto', $lower, 'No debe volver a pedir el teléfono: '.$text);
            $this->assertStringNotContainsString('telefono de contacto', $lower, 'No debe volver a pedir el teléfono: '.$text);
        }
    }

    public function test_whatsapp_net_phone_is_taken_from_payload_and_order_closes_with_si_after_autocomplete(): void
    {
        $this->fakeServices();

        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson(
            '/webhooks/evolution/instPhone',
            $this->payload($text, $id),
        )->assertOk();

        $send('Quiero 2 pizzas', 'net-1');
        $send('Para domicilio en Centro', 'net-2');

        // El teléfono ya viene resuelto del JID @s.whatsapp.net: nunca se pide.
        $draft = $this->draft($restaurant);
        $this->assertSame(self::PHONE, $draft['customer_phone']);

        // Referencia textual: se detecta la zona, se geocodifica y se autocompleta.
        $send('Centro, portón negro', 'net-3');

        $draft = $this->draft($restaurant);

        $this->assertSame(self::PHONE, $draft['customer_phone']);
        $this->assertNotNull($draft['zone_id']);
        $this->assertStringContainsString('portón negro', strtolower((string) $draft['customer_address']));
        $this->assertEqualsWithDelta(4.7110, (float) $draft['delivery_latitude'], 0.0000001);
        $this->assertEqualsWithDelta(-74.0721, (float) $draft['delivery_longitude'], 0.0000001);
        $this->assertTrue((bool) $draft['confirmation_required']);

        $send('Juan', 'net-3b');

        $send('Pago en efectivo', 'net-4');

        $this->assertSame(0, Order::count());

        $summary = strtolower((string) $this->outgoingTexts()->last());

        $this->assertStringContainsString('resumen de tu pedido', $summary);
        $this->assertStringContainsString('cliente:', $summary);
        $this->assertStringContainsString('teléfono:', $summary);
        $this->assertStringContainsString('zona/envío:', $summary);
        $this->assertStringContainsString('dirección/referencia:', $summary);
        $this->assertStringContainsString('total:', $summary);
        $this->assertStringContainsString('sí', $summary);

        $send('Sí', 'net-5');

        $order = Order::query()->firstOrFail();

        $this->assertSame(self::PHONE, $order->customer_phone);
        $this->assertSame('delivery', $order->order_type);
        $this->assertEqualsWithDelta(4.7110, (float) $order->delivery_latitude, 0.0000001);
        $this->assertEqualsWithDelta(-74.0721, (float) $order->delivery_longitude, 0.0000001);

        $this->assertNeverAsksForPhone($this->outgoingTexts());
    }

    public function test_lid_chat_does_not_require_phone_and_accepts_it_when_given(): void
    {
        $this->fakeServices();

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'instance' => 'instPhone',
                'base_url' => 'https://evo-phone.example',
                'api_key' => 'secret-phone',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);
        $this->product($restaurant);
        $this->zone($restaurant);

        $lidKey = [
            'remoteJid' => self::LID,
            'remoteJidAlt' => null,
            'senderPn' => null,
        ];

        $send = fn (string $text, string $id) => $this->postJson(
            '/webhooks/evolution/instPhone',
            $this->payload($text, $id, $lidKey, 'Cliente LID'),
        )->assertOk();

        $send('Quiero 2 pizzas para domicilio en Centro', 'lid-1');

        // En un chat @lid no se exige ni se pide el teléfono: se usa el
        // WhatsApp del cliente como contacto. El mensaje solo pide ubicación.
        $firstQuestion = strtolower((string) $this->outgoingTexts()->last());
        $this->assertStringContainsString('dirección', $firstQuestion);
        $this->assertStringNotContainsString('teléfono de contacto', $firstQuestion);
        $this->assertStringNotContainsString('número de contacto', $firstQuestion);

        $draft = $this->draft($restaurant, self::LID);
        $this->assertTrue((bool) $draft['customer_phone_is_whatsapp']);
        $this->assertSame(strtolower(self::LID), strtolower((string) $draft['customer_phone']));

        // La dirección con coma se conserva completa.
        $send('Calle 123, barrio La Paz', 'lid-2');

        $draft = $this->draft($restaurant, self::LID);
        $this->assertStringContainsString('calle 123, barrio la paz', strtolower((string) $draft['customer_address']));
        $this->assertTrue((bool) $draft['customer_phone_is_whatsapp']);

        // Si el cliente decide escribir su celular, se guarda y se recuerda.
        $send('mi teléfono es 3001234567', 'lid-3');

        $draft = $this->draft($restaurant, self::LID);
        $this->assertSame('3001234567', $draft['customer_phone']);
        $this->assertFalse((bool) $draft['customer_phone_is_whatsapp']);

        $identity = WhatsAppIdentity::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('jid', self::LID)
            ->first();

        $this->assertNotNull($identity, 'El teléfono debe quedar vinculado al @lid.');
        $this->assertSame('3001234567', $identity->phone);

        $send('Juan', 'lid-3b');

        $send('Transferencia', 'lid-4');

        $draft = $this->draft($restaurant, self::LID);
        $this->assertSame('transferencia', $draft['payment_method']);
        $this->assertSame(0, Order::count());

        $transferSummary = strtolower((string) $this->outgoingTexts()->last());
        $this->assertStringContainsString('transferencia', $transferSummary);
        $this->assertStringContainsString('comprobante', $transferSummary);
        $this->assertStringContainsString('3001234567', $transferSummary);

        // Nunca se pidió el teléfono en el chat @lid.
        $asked = $this->outgoingTexts()->filter(function (string $text): bool {
            $lower = strtolower($text);

            return str_contains($lower, 'teléfono de contacto')
                || str_contains($lower, 'telefono de contacto')
                || str_contains($lower, 'número de contacto')
                || str_contains($lower, 'numero de contacto');
        });

        $this->assertCount(0, $asked);

        // Un pedido nuevo desde el mismo @lid reutiliza el teléfono guardado.
        app(WhatsAppConversationStore::class)->forget($restaurant->id, self::LID);

        $send('Quiero 1 pizza para domicilio en Centro', 'lid-5');

        $draft = $this->draft($restaurant, self::LID);
        $this->assertSame('3001234567', $draft['customer_phone']);

        $afterNewOrderQuestion = strtolower((string) $this->outgoingTexts()->last());
        $this->assertStringNotContainsString('teléfono de contacto', $afterNewOrderQuestion);
        $this->assertStringNotContainsString('número de contacto', $afterNewOrderQuestion);
    }
}
