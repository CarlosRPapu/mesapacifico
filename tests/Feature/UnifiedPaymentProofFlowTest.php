<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use App\Services\PaymentProofService;
use App\Services\WhatsAppNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UnifiedPaymentProofFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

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
            'services.ai.first_contact_greeting' => false,
        ]);

        $this->partialMock(WhatsAppNotificationService::class, function ($mock) {
            $mock->shouldReceive('send')->andReturn(['success' => false, 'driver' => 'wa_me'])->byDefault();
            $mock->shouldReceive('notifyOrderReceived')->andReturn(['success' => false])->byDefault();
            $mock->shouldReceive('notifyStatusChange')->andReturn(['success' => false])->byDefault();
        });
    }

    private function restaurant(array $attributes = []): Restaurant
    {
        $business = Business::query()->create([
            'name' => 'Negocio '.uniqid(),
            'slug' => 'negocio-'.uniqid(),
            'type' => 'restaurant',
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
            'whatsapp' => '+5491111111111',
            'phone' => '+5491199999999',
            'whatsapp_config' => [],
        ], $attributes));
    }

    private function product(Restaurant $restaurant, float $price = 32000): Product
    {
        return Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => 'Pargo frito',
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

    private function zone(Restaurant $restaurant): Zone
    {
        return Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 0,
            'estimated_minutes' => 20,
            'active' => true,
        ]);
    }

    private function user(Restaurant $restaurant, string $role = User::ROLE_CASHIER): User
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

    private function payload(string $instance, string $text, string $id): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => $instance,
            'data' => [
                'key' => [
                    'remoteJid' => '142988487446682@lid',
                    'remoteJidAlt' => null,
                    'senderPn' => null,
                    'fromMe' => false,
                    'id' => $id,
                ],
                'pushName' => 'Cliente Prueba',
                'messageType' => 'extendedTextMessage',
                'message' => ['extendedTextMessage' => ['text' => $text]],
                'instance' => $instance,
            ],
        ];
    }

    private function imagePayload(string $instance, string $id): array
    {
        return [
            'event' => 'messages.upsert',
            'instance' => $instance,
            'data' => [
                'key' => [
                    'remoteJid' => '142988487446682@lid',
                    'remoteJidAlt' => null,
                    'senderPn' => null,
                    'fromMe' => false,
                    'id' => $id,
                ],
                'messageType' => 'imageMessage',
                'message' => [
                    'imageMessage' => [
                        'mimetype' => 'image/jpeg',
                        'caption' => 'Comprobante de transferencia',
                        'url' => 'https://mmg.whatsapp.net/fake-encrypted',
                    ],
                ],
                'pushName' => 'Cliente',
            ],
        ];
    }

    public function test_web_transfer_proof_is_stored_pending_for_validation(): void
    {
        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'accepts_transfer' => true,
                'accepts_cash' => false,
                'payment_proof_required' => true,
            ],
        ]);
        $product = $this->product($restaurant);
        $zone = $this->zone($restaurant);

        $response = $this->post(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'payment_method' => 'transferencia',
            'payment_proof' => UploadedFile::fake()->create('comprobante.jpg', 100, 'image/jpeg'),
            'idempotency_key' => 'web-proof-1',
        ]);

        $response->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();

        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('transferencia', $order->payment_method);
        $this->assertNotEmpty($order->payment_proof_path);
        $this->assertTrue(Storage::disk(PaymentProofService::DISK)->exists((string) $order->payment_proof_path));
        $this->assertTrue($order->histories()->get()->contains(
            fn ($history) => str_contains((string) $history->note, 'Comprobante recibido desde la web')
                && str_contains((string) $history->note, 'pendiente de validación')
        ));
    }

    public function test_whatsapp_image_proof_is_stored_pending_for_validation(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-proof.example/chat/getBase64FromMediaMessage/*' => Http::response([
                'base64' => base64_encode('fake-receipt-binary'),
                'mimetype' => 'image/jpeg',
            ], 200),
            'https://evo-proof.example/*' => Http::response(['key' => ['id' => 'mid-proof']], 201),
        ]);

        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'instance' => 'instProof',
                'base_url' => 'https://evo-proof.example',
                'api_key' => 'secret-proof',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);
        $this->product($restaurant);
        $this->zone($restaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instProof', $this->payload('instProof', $text, $id))->assertOk();

        $send('Quiero 1 Pargo frito para domicilio en Centro, mi dirección es Calle 123', 'unified-1');
        $send('Carlos Alberto', 'unified-2');
        $send('3001234567', 'unified-3');
        $send('Transferencia', 'unified-4');

        $this->postJson('/webhooks/evolution/instProof', $this->imagePayload('instProof', 'unified-5'))->assertOk();

        $order = Order::query()->latest('id')->firstOrFail();

        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('whatsapp', $order->source);
        $this->assertNotEmpty($order->payment_proof_path);
        $this->assertTrue(Storage::disk(PaymentProofService::DISK)->exists((string) $order->payment_proof_path));
        $this->assertTrue($order->histories()->get()->contains(
            fn ($history) => str_contains((string) $history->note, 'Comprobante recibido por WhatsApp')
                && str_contains((string) $history->note, 'pendiente de validación')
        ));
    }

    public function test_web_and_whatsapp_proofs_share_the_same_validation_state(): void
    {
        $webRestaurant = $this->restaurant([
            'whatsapp_config' => [
                'accepts_transfer' => true,
                'accepts_cash' => false,
                'payment_proof_required' => true,
            ],
        ]);
        $webProduct = $this->product($webRestaurant);
        $webZone = $this->zone($webRestaurant);

        $this->post(route('order.flow.delivery'), [
            'restaurant_id' => $webRestaurant->id,
            'items' => [['product_id' => $webProduct->id, 'quantity' => 1]],
            'zone_id' => $webZone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'payment_method' => 'transferencia',
            'payment_proof' => UploadedFile::fake()->create('web.jpg', 100, 'image/jpeg'),
            'idempotency_key' => 'parity-web',
        ])->assertCreated();

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-parity.example/chat/getBase64FromMediaMessage/*' => Http::response([
                'base64' => base64_encode('fake-receipt-binary'),
                'mimetype' => 'image/jpeg',
            ], 200),
            'https://evo-parity.example/*' => Http::response(['key' => ['id' => 'mid-proof']], 201),
        ]);

        $waRestaurant = $this->restaurant([
            'whatsapp_config' => [
                'instance' => 'instParity',
                'base_url' => 'https://evo-parity.example',
                'api_key' => 'secret-parity',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);
        $this->product($waRestaurant);
        $this->zone($waRestaurant);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instParity', $this->payload('instParity', $text, $id))->assertOk();

        $send('Quiero 1 Pargo frito para domicilio en Centro, mi dirección es Calle 123', 'parity-1');
        $send('Carlos Alberto', 'parity-2');
        $send('3001234567', 'parity-3');
        $send('Transferencia', 'parity-4');
        $this->postJson('/webhooks/evolution/instParity', $this->imagePayload('instParity', 'parity-5'))->assertOk();

        $webOrder = Order::query()->where('restaurant_id', $webRestaurant->id)->firstOrFail();
        $waOrder = Order::query()->where('restaurant_id', $waRestaurant->id)->firstOrFail();

        foreach ([$webOrder, $waOrder] as $order) {
            $this->assertSame('pending', $order->payment_status);
            $this->assertSame('pending', $order->status);
            $this->assertNotEmpty($order->payment_proof_path);
            $this->assertTrue(Storage::disk(PaymentProofService::DISK)->exists((string) $order->payment_proof_path));
        }
    }

    public function test_payment_decision_can_be_applied_from_the_orders_modal_without_redirect(): void
    {
        $restaurant = $this->restaurant();
        $cashier = $this->user($restaurant, User::ROLE_CASHIER);

        $approve = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'transferencia',
            'payment_proof_path' => 'payment-proofs/'.$restaurant->id.'/approve.jpg',
            'payment_proof_name' => 'approve.jpg',
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'subtotal' => 32000,
            'delivery_fee' => 0,
            'total' => 32000,
        ]);

        $this->actingAsUser($cashier)
            ->patchJson(route('restaurant.operations.orders.payment', $approve->id), [
                'decision' => 'approve',
            ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'decision' => 'approve',
                'payment_status' => 'paid',
                'status' => 'preparing',
            ]);

        $approve->refresh();
        $this->assertSame('paid', $approve->payment_status);
        $this->assertSame('preparing', $approve->status);

        $reject = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'whatsapp',
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'transferencia',
            'payment_proof_path' => 'payment-proofs/'.$restaurant->id.'/reject.jpg',
            'payment_proof_name' => 'reject.jpg',
            'customer_name' => 'Luis',
            'customer_phone' => '3007654321',
            'customer_address' => 'Calle 2',
            'subtotal' => 32000,
            'delivery_fee' => 0,
            'total' => 32000,
        ]);

        $this->actingAsUser($cashier)
            ->patchJson(route('restaurant.operations.orders.payment', $reject->id), [
                'decision' => 'reject',
                'note' => 'No se ve claro',
            ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'decision' => 'reject',
                'payment_status' => 'failed',
                'status' => 'pending',
            ]);

        $reject->refresh();
        $this->assertSame('failed', $reject->payment_status);
        $this->assertSame('pending', $reject->status);
    }

    public function test_orders_list_exposes_inline_proof_modal_for_pending_proofs(): void
    {
        $restaurant = $this->restaurant();
        $cashier = $this->user($restaurant, User::ROLE_CASHIER);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'transferencia',
            'payment_proof_path' => 'payment-proofs/'.$restaurant->id.'/proof.jpg',
            'payment_proof_name' => 'comprobante.jpg',
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'subtotal' => 32000,
            'delivery_fee' => 0,
            'total' => 32000,
        ]);

        $this->actingAsUser($cashier)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee('data-proof-open', false)
            ->assertSee('data-proof-target="proof-'.$order->id.'"', false)
            ->assertSee('id="proof-'.$order->id.'"', false)
            ->assertSee('data-payment-url="'.route('restaurant.operations.orders.payment', $order->id).'"', false)
            ->assertSee(route('restaurant.operations.orders.proof', $order->id));
    }
}
