<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use App\Services\PaymentProofService;
use App\Services\WhatsAppNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OrderIdempotencyAndPaymentGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
        ]);

        $this->partialMock(WhatsAppNotificationService::class, function ($mock) {
            $mock->shouldReceive('send')->andReturn(['success' => false, 'driver' => 'wa_me'])->byDefault();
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
            'whatsapp' => '+5491111111111',
            'phone' => '+5491199999999',
            'whatsapp_config' => [
                'accepts_transfer' => true,
                'accepts_cash' => false,
                'payment_proof_required' => true,
            ],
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

    private function table(Restaurant $restaurant): RestaurantTable
    {
        return RestaurantTable::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Mesa 1',
            'code' => 'M1',
            'token' => 'table-token-'.uniqid(),
            'active' => true,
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

    private function proofFiles(Restaurant $restaurant): array
    {
        return Storage::disk(PaymentProofService::DISK)->files('payment-proofs/'.$restaurant->id);
    }

    private function actingAsUser(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    public function test_dine_in_replay_with_same_idempotency_key_returns_same_order_without_orphan_proof(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);
        $table = $this->table($restaurant);

        $payload = [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'transferencia',
            'payment_proof' => UploadedFile::fake()->create('comprobante.jpg', 100, 'image/jpeg'),
            'idempotency_key' => 'dine-in-replay-1',
        ];

        $first = $this->post(route('order.flow.dine_in', $table->token), $payload);
        $first->assertCreated();

        $firstId = $first->json('order.id');
        $this->assertNotNull($firstId);

        $second = $this->post(route('order.flow.dine_in', $table->token), $payload);
        $second->assertOk();
        $this->assertSame($firstId, $second->json('order.id'));

        $this->assertSame(1, Order::query()->where('restaurant_id', $restaurant->id)->count());
        $this->assertCount(1, $this->proofFiles($restaurant));
    }

    public function test_delivery_replay_with_same_idempotency_key_returns_same_order_without_orphan_proof(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);
        $zone = $this->zone($restaurant);

        $payload = [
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
            'idempotency_key' => 'delivery-replay-1',
        ];

        $first = $this->post(route('order.flow.delivery'), $payload);
        $first->assertCreated();

        $firstId = $first->json('order.id');
        $this->assertNotNull($firstId);

        $second = $this->post(route('order.flow.delivery'), $payload);
        $second->assertOk();
        $this->assertSame($firstId, $second->json('order.id'));

        $this->assertSame(1, Order::query()->where('restaurant_id', $restaurant->id)->count());
        $this->assertCount(1, $this->proofFiles($restaurant));
    }

    public function test_rejecting_a_paid_order_does_not_downgrade_its_payment_status(): void
    {
        $restaurant = $this->restaurant();
        $cashier = $this->user($restaurant);

        $order = Order::query()->create([
            'restaurant_id' => $restaurant->id,
            'order_type' => 'delivery',
            'source' => 'web',
            'status' => 'preparing',
            'payment_status' => 'paid',
            'payment_method' => 'transferencia',
            'paid_at' => now(),
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'subtotal' => 32000,
            'delivery_fee' => 0,
            'total' => 32000,
        ]);

        $this->actingAsUser($cashier)
            ->patchJson(route('restaurant.operations.orders.payment', $order->id), [
                'decision' => 'reject',
                'note' => 'Intento tardío',
            ])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'payment_status' => 'paid',
            ]);

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('preparing', $order->status);
    }
}
