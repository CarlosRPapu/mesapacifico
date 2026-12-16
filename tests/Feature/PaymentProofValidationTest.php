<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use App\Services\WhatsAppNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaymentProofValidationTest extends TestCase
{
    use RefreshDatabase;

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
            'whatsapp_config' => [],
        ], $attributes));
    }

    private function product(Restaurant $restaurant, string $name, float $price): void
    {
        Product::query()->create([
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

    private function user(Restaurant $restaurant, string $role = User::ROLE_OWNER): User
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

    private function order(Restaurant $restaurant, array $attributes = []): Order
    {
        return Order::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'dine_in',
            'source' => 'whatsapp',
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'transferencia',
            'payment_proof_path' => 'payment-proofs/'.$restaurant->id.'/proof.jpg',
            'payment_proof_name' => 'comprobante.jpg',
            'customer_name' => 'Carlos',
            'customer_phone' => '3001234567',
            'subtotal' => 32000,
            'delivery_fee' => 0,
            'total' => 32000,
        ], $attributes));
    }

    private function payload(string $instance, string $text, string $id, array $keyOverrides = []): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => $instance,
            'data' => [
                'key' => array_merge([
                    'remoteJid' => '142988487446682@lid',
                    'remoteJidAlt' => null,
                    'senderPn' => null,
                    'fromMe' => false,
                    'id' => $id,
                ], $keyOverrides),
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

    public function test_whatsapp_transfer_proof_is_attached_to_order_and_visible_in_panel(): void
    {
        Storage::fake('local');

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
        $this->product($restaurant, 'Pargo frito', 32000);
        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 0,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instProof', $this->payload('instProof', $text, $id))->assertOk();

        $send('Quiero 1 Pargo frito para domicilio en Centro, mi dirección es Calle 123', 'proof-1');
        $send('Carlos Alberto', 'proof-2');
        $send('3001234567', 'proof-3');
        $send('Transferencia', 'proof-4');

        $this->postJson('/webhooks/evolution/instProof', $this->imagePayload('instProof', 'proof-5'))->assertOk();

        $order = Order::query()->firstOrFail();

        $this->assertSame('pending', $order->payment_status);
        $this->assertNotNull($order->payment_proof_path);
        $this->assertTrue(Storage::disk('local')->exists((string) $order->payment_proof_path));

        $owner = $this->user($restaurant);

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders.show', $order->id))
            ->assertOk()
            ->assertSee('Comprobante adjunto')
            ->assertSee(route('restaurant.operations.orders.proof', $order->id));

        $this->actingAsUser($owner)
            ->get(route('restaurant.operations.orders.proof', $order->id))
            ->assertOk();
    }

    public function test_cashier_can_approve_payment_and_order_goes_to_preparing(): void
    {
        $restaurant = $this->restaurant();
        $cashier = $this->user($restaurant, User::ROLE_CASHIER);
        $order = $this->order($restaurant);

        $this->actingAsUser($cashier)
            ->patch(route('restaurant.operations.orders.payment', $order->id), ['decision' => 'approve'])
            ->assertRedirect();

        $order->refresh();

        $this->assertSame('paid', $order->payment_status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame('preparing', $order->status);
        $this->assertStringContainsString('Pago validado', (string) $order->histories()->first()?->note);
    }

    public function test_rejecting_proof_notifies_customer_and_keeps_order_pending(): void
    {
        $restaurant = $this->restaurant();
        $cashier = $this->user($restaurant, User::ROLE_CASHIER);
        $order = $this->order($restaurant);
        $sent = null;

        $this->mock(WhatsAppNotificationService::class, function ($mock) use (&$sent) {
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(function ($r, $to, $text, $context) use (&$sent) {
                    $sent = ['to' => $to, 'text' => $text, 'context' => $context];

                    return true;
                })
                ->andReturn(['success' => true]);
        });

        $this->actingAsUser($cashier)
            ->patch(route('restaurant.operations.orders.payment', $order->id), [
                'decision' => 'reject',
                'note' => 'No se ve claro',
            ])
            ->assertRedirect();

        $order->refresh();

        $this->assertSame('failed', $order->payment_status);
        $this->assertSame('pending', $order->status);
        $this->assertSame('payment-proofs/'.$restaurant->id.'/proof.jpg', $order->payment_proof_path);
        $this->assertStringContainsString('Pago rechazado', (string) $order->histories()->first()?->note);
        $this->assertStringContainsString('No se ve claro', (string) $order->histories()->first()?->note);

        $this->assertNotNull($sent);
        $this->assertSame('3001234567', $sent['to']);
        $this->assertStringContainsString('comprobante', strtolower($sent['text']));
        $this->assertStringContainsString('no se ve claro', strtolower($sent['text']));
        $this->assertStringContainsString('efectivo', strtolower($sent['text']));
        $this->assertStringContainsString('revisión', strtolower($sent['text']));
    }

    public function test_reuploaded_proof_after_rejection_resets_payment_to_pending(): void
    {
        Storage::fake('local');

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
        $this->product($restaurant, 'Pargo frito', 32000);
        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 0,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $send = fn (string $text, string $id) => $this->postJson('/webhooks/evolution/instProof', $this->payload('instProof', $text, $id))->assertOk();

        $send('Quiero 1 Pargo frito para domicilio en Centro, mi dirección es Calle 123', 'reproof-1');
        $send('Carlos Alberto', 'reproof-2');
        $send('3001234567', 'reproof-3');
        $send('Transferencia', 'reproof-4');
        $this->postJson('/webhooks/evolution/instProof', $this->imagePayload('instProof', 'reproof-5'))->assertOk();

        $order = Order::query()->firstOrFail();
        $cashier = $this->user($restaurant, User::ROLE_CASHIER);

        $this->actingAsUser($cashier)
            ->patch(route('restaurant.operations.orders.payment', $order->id), ['decision' => 'reject'])
            ->assertRedirect();

        $this->assertSame('failed', $order->fresh()->payment_status);

        $this->postJson('/webhooks/evolution/instProof', $this->imagePayload('instProof', 'reproof-6'))->assertOk();

        $order->refresh();

        $this->assertSame('pending', $order->payment_status);
        $this->assertNotNull($order->payment_proof_path);
        $this->assertTrue($order->histories()->get()->contains(
            fn ($history) => str_contains((string) $history->note, 'Comprobante recibido por WhatsApp')
        ));
    }
}
