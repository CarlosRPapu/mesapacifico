<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use App\Services\WhatsAppNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * El interruptor "Agotado hoy" del panel debe esconder/bloquear el plato de
 * inmediato en la carta web pública y en los flujos de pedido por WhatsApp.
 */
class SoldOutToggleSynchronizationTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '573153403148';

    /** @var array<int, string> */
    private array $commandMessages = [];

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
            'type' => 'restaurant',
            'active' => true,
        ]);

        Subscription::query()->create([
            'business_id' => $business->id,
            'plan_name' => 'full',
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
                'instance' => 'instSold',
                'base_url' => 'https://evo-sold.example',
                'api_key' => 'secret-sold',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ], $attributes));
    }

    private function category(Restaurant $restaurant): Category
    {
        return Category::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Platos fuertes',
            'sort_order' => 0,
            'active' => true,
        ]);
    }

    private function product(Restaurant $restaurant, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => 'Pargo frito',
            'description' => '',
            'price' => 32000,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 0,
            'sort_order' => 0,
        ], $attributes));
    }

    private function table(Restaurant $restaurant): RestaurantTable
    {
        return RestaurantTable::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Mesa 1',
            'code' => 'mesa-'.uniqid(),
            'token' => (string) \Illuminate\Support\Str::uuid(),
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

    private function owner(Restaurant $restaurant): User
    {
        return User::query()->create([
            'business_id' => $restaurant->business_id,
            'name' => 'Owner',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('0000'),
            'role' => User::ROLE_OWNER,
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

    private function toggleSoldOut(User $owner, Product $product): void
    {
        $this->actingAsUser($owner)
            ->patch(route('restaurant.products.availability', $product->id))
            ->assertRedirect();
    }

    private function fakeWhatsAppForCommands(): void
    {
        $this->commandMessages = [];

        $whatsapp = Mockery::mock(WhatsAppNotificationService::class);
        $whatsapp->shouldReceive('restaurantProvider')->andReturn('evolution')->byDefault();
        $whatsapp->shouldReceive('restaurantConfig')
            ->andReturnUsing(fn ($restaurant) => is_array($restaurant->getAttribute('whatsapp_config'))
                ? $restaurant->getAttribute('whatsapp_config')
                : [])
            ->byDefault();
        $whatsapp->shouldReceive('notifyOrderReceived')->andReturn(['success' => true])->byDefault();
        $whatsapp->shouldReceive('notifyStatusChange')->andReturn(['success' => true])->byDefault();
        $whatsapp->shouldReceive('send')
            ->andReturnUsing(function ($restaurant, $to, $message, $context = []) {
                $this->commandMessages[] = (string) $message;

                return ['success' => true];
            })
            ->byDefault();

        $this->app->instance(WhatsAppNotificationService::class, $whatsapp);
    }

    private function sendCommand(int $restaurantId, string $text, string $messageId): void
    {
        $this->postJson('/webhooks/whatsapp/evolution/'.$restaurantId, [
            'event' => 'messages.upsert',
            'instance' => 'instSold',
            'data' => [
                'key' => [
                    'remoteJid' => self::PHONE.'@s.whatsapp.net',
                    'fromMe' => false,
                    'id' => $messageId,
                ],
                'messageType' => 'conversation',
                'message' => ['conversation' => $text],
            ],
        ])->assertOk();
    }

    private function aiPayload(string $text, string $id): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => 'instSold',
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
                'instance' => 'instSold',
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

    public function test_toggle_hides_dish_from_public_menu_and_blocks_web_order(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);
        $category = $this->category($restaurant);
        $product = $this->product($restaurant, ['category_id' => $category->id]);
        $table = $this->table($restaurant);
        $zone = $this->zone($restaurant);
        $slug = $restaurant->business->slug;

        $this->get(route('public.menu', $slug))
            ->assertOk()
            ->assertSee('Pargo frito');

        $this->toggleSoldOut($owner, $product);

        $product->refresh();
        $this->assertFalse((bool) $product->is_available);
        $this->assertFalse((bool) $product->available);

        $this->get(route('public.menu', $slug))
            ->assertOk()
            ->assertDontSee('Pargo frito');

        $this->get(route('order.flow.dine_in.show', $table->token))
            ->assertOk()
            ->assertDontSee('Pargo frito');

        $this->get(route('order.flow.delivery.show', $restaurant->id))
            ->assertOk()
            ->assertDontSee('Pargo frito');

        $this->postJson(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Ana',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 1',
            'idempotency_key' => 'sold-out-web',
        ])->assertStatus(422);

        $this->assertSame(0, Order::query()->count());

        // Volver a activar el plato lo devuelve a la carta pública.
        $this->toggleSoldOut($owner, $product->fresh());

        $product->refresh();
        $this->assertTrue((bool) $product->is_available);
        $this->assertTrue((bool) $product->available);

        $this->get(route('public.menu', $slug))
            ->assertOk()
            ->assertSee('Pargo frito');
    }

    public function test_public_menu_uses_canonical_availability_even_if_legacy_field_desyncs(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant);
        $product = $this->product($restaurant, ['category_id' => $category->id]);

        // Simula una escritura masiva/import que no pasa por los eventos del
        // modelo y deja `available` viejo pero apaga `is_available`.
        Product::query()->whereKey($product->id)->update(['is_available' => false]);

        $product->refresh();
        $this->assertFalse((bool) $product->is_available);
        $this->assertTrue((bool) $product->available);

        $this->get(route('public.menu', $restaurant->business->slug))
            ->assertOk()
            ->assertDontSee('Pargo frito');
    }

    public function test_toggle_blocks_add_item_in_whatsapp_command_flow(): void
    {
        $this->fakeWhatsAppForCommands();

        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);
        $product = $this->product($restaurant);
        $table = $this->table($restaurant);

        $this->toggleSoldOut($owner, $product);

        $this->sendCommand($restaurant->id, 'dine_in '.$table->token, 'sold-cmd-1');
        $this->sendCommand($restaurant->id, 'agregar '.$product->id.' 1', 'sold-cmd-2');

        $this->assertStringContainsString('no disponible', strtolower((string) end($this->commandMessages)));
        $this->assertSame(0, Order::query()->count());

        $this->sendCommand($restaurant->id, 'menu', 'sold-cmd-3');
        $this->assertStringContainsString('agotado', strtolower((string) end($this->commandMessages)));
    }

    public function test_toggle_blocks_order_in_whatsapp_ai_flow(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-sold.example/*' => Http::response(['key' => ['id' => 'mid-sold']], 200),
        ]);

        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);
        $product = $this->product($restaurant);

        $this->toggleSoldOut($owner, $product);

        $this->postJson('/webhooks/evolution/instSold', $this->aiPayload('Quiero 1 Pargo frito', 'sold-ai-1'))
            ->assertOk();

        $this->assertSame(0, Order::query()->count());
        $this->assertStringContainsString('agotado', strtolower((string) $this->outgoingTexts()->last()));

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/message/sendText/'));
    }
}
