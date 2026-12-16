<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\Subscription;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PromotionPricingAndCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '573153403148';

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

    private function restaurant(): Restaurant
    {
        $business = Business::query()->create([
            'name' => 'El Pacífico Promo',
            'slug' => 'el-pacifico-promo-'.uniqid(),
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

        return Restaurant::query()->create([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
            'whatsapp_provider' => 'evolution',
            'whatsapp' => '+5491111111111',
            'phone' => '+5491199999999',
            'whatsapp_config' => [
                'instance' => 'instPromo',
                'base_url' => 'https://evo-promo.example',
                'api_key' => 'secret-promo',
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);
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

    private function product(Restaurant $restaurant, Category $category, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'category_id' => $category->id,
            'name' => 'Pargo frito',
            'description' => 'Pargo fresco',
            'price' => 100000,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 15,
            'sort_order' => 0,
        ], $attributes));
    }

    private function promotion(Restaurant $restaurant, Product $product, array $attributes = []): Promotion
    {
        return Promotion::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'name' => 'Pargo 2x1',
            'discount_type' => 'percentage',
            'discount_value' => 20,
            'scope' => 'product',
            'product_id' => $product->id,
            'min_quantity' => 2,
            'active' => true,
        ], $attributes));
    }

    private function table(Restaurant $restaurant): RestaurantTable
    {
        return RestaurantTable::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Mesa 1',
            'code' => 'M1-'.uniqid(),
            'token' => 'table-promo-'.uniqid(),
            'active' => true,
        ]);
    }

    private function zone(Restaurant $restaurant): Zone
    {
        return Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 10000,
            'estimated_minutes' => 20,
            'active' => true,
        ]);
    }

    private function aiPayload(string $text, string $id): array
    {
        return [
            'event' => 'MESSAGES_UPSERT',
            'instance' => 'instPromo',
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
                'instance' => 'instPromo',
            ],
        ];
    }

    private function fakeWhatsAppAndFallbackAi(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
            'https://evo-promo.example/*' => Http::response(['key' => ['id' => 'mid-promo']], 200),
        ]);
    }

    public function test_web_order_applies_promotion_discount_and_snapshots_it_with_idempotency(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant);
        $product = $this->product($restaurant, $category);
        $promotion = $this->promotion($restaurant, $product);
        $table = $this->table($restaurant);

        $payload = [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'idempotency_key' => 'promo-web-1',
        ];

        $this->postJson(route('order.flow.dine_in', $table->token), $payload)
            ->assertCreated()
            ->assertJsonPath('subtotal', 200000)
            ->assertJsonPath('discount_total', 40000)
            ->assertJsonPath('total', 160000);

        $order = Order::query()->firstOrFail();

        $this->assertSame(200000.0, (float) $order->subtotal);
        $this->assertSame(40000.0, (float) $order->discount_total);
        $this->assertSame(160000.0, (float) $order->total);
        $this->assertSame('Pargo 2x1', $order->promotion_label);
        $this->assertSame($promotion->id, $order->promotion_id);
        $this->assertSame(40000.0, (float) $order->items()->firstOrFail()->discount_total);

        $promotion->update(['discount_value' => 90]);

        $this->postJson(route('order.flow.dine_in', $table->token), $payload)
            ->assertOk()
            ->assertJsonPath('total', 160000)
            ->assertJsonPath('discount_total', 40000);

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(40000.0, (float) $order->fresh()->discount_total);
        $this->assertSame('Pargo 2x1', $order->fresh()->promotion_label);
    }

    public function test_web_and_whatsapp_calculate_the_same_promotion_total(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant);
        $product = $this->product($restaurant, $category);
        $this->promotion($restaurant, $product);
        $zone = $this->zone($restaurant);
        $this->fakeWhatsAppAndFallbackAi();

        $this->post(route('order.flow.delivery'), [
            'restaurant_id' => $restaurant->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'zone_id' => $zone->id,
            'delivery_latitude' => 4.7110,
            'delivery_longitude' => -74.0721,
            'customer_name' => 'Juan',
            'customer_phone' => '3001234567',
            'customer_address' => 'Calle 123',
            'payment_method' => 'efectivo',
            'idempotency_key' => 'promo-web-parity',
        ])->assertCreated();

        $webOrder = Order::query()->latest('id')->firstOrFail();

        $this->postJson('/webhooks/evolution/instPromo', $this->aiPayload(
            'Quiero 2 pargo frito para domicilio en Centro, mi dirección es Calle 123, me llamo Juan, pago efectivo',
            'promo-wa-1',
        ))->assertOk();

        $this->assertSame(1, Order::query()->count());

        $summary = (string) collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/'))
            ->map(fn (array $pair) => (string) ($pair[0]['text'] ?? ''))
            ->last();

        $this->assertStringContainsString('Pargo 2x1', $summary);
        $this->assertStringContainsString('Total: $170.000', $summary);

        $this->postJson('/webhooks/evolution/instPromo', $this->aiPayload('Sí', 'promo-wa-2'))
            ->assertOk();

        $waOrder = Order::query()->latest('id')->firstOrFail();

        $this->assertSame(2, Order::query()->count());
        $this->assertSame((float) $webOrder->subtotal, (float) $waOrder->subtotal);
        $this->assertSame((float) $webOrder->discount_total, (float) $waOrder->discount_total);
        $this->assertSame((float) $webOrder->total, (float) $waOrder->total);
        $this->assertSame('Pargo 2x1', $waOrder->promotion_label);
    }

    public function test_catalog_and_menu_expose_active_promotions_with_etag(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant);
        $product = $this->product($restaurant, $category);
        $this->promotion($restaurant, $product);

        $catalog = $this->get(route('public.menu.catalog', $restaurant->business->slug));
        $catalog->assertOk()
            ->assertJsonPath('promotions.0.label', 'Pargo 2x1')
            ->assertJsonPath('categories.0.products.0.promotion.label', 'Pargo 2x1')
            ->assertJsonPath('categories.0.products.0.promotion.min_quantity', 2);

        $etag = (string) $catalog->headers->get('ETag');
        $this->assertNotSame('', $etag);

        $this->withHeader('If-None-Match', $etag)
            ->get(route('public.menu.catalog', $restaurant->business->slug))
            ->assertStatus(304);

        $this->get(route('public.menu', $restaurant->business->slug))
            ->assertOk()
            ->assertSee('Pargo 2x1')
            ->assertSee('Ahorra');
    }

    public function test_inactive_or_out_of_window_promotions_are_not_exposed_or_charged(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant);
        $product = $this->product($restaurant, $category);
        $this->promotion($restaurant, $product, ['active' => false]);

        $this->get(route('public.menu.catalog', $restaurant->business->slug))
            ->assertOk()
            ->assertJsonPath('promotions', [])
            ->assertJsonPath('categories.0.products.0.promotion', null);

        $table = $this->table($restaurant);

        $this->postJson(route('order.flow.dine_in', $table->token), [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'idempotency_key' => 'promo-inactive',
        ])->assertCreated();

        $order = Order::query()->firstOrFail();

        $this->assertSame(0.0, (float) $order->discount_total);
        $this->assertSame(200000.0, (float) $order->total);
        $this->assertNull($order->promotion_label);
    }

    public function test_fixed_category_promotion_applies_to_matching_lines(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant);
        $productA = $this->product($restaurant, $category);
        $productB = $this->product($restaurant, $category, [
            'name' => 'Camarones',
            'price' => 50000,
        ]);
        $table = $this->table($restaurant);

        Promotion::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Categoría con $20.000 menos',
            'discount_type' => 'fixed',
            'discount_value' => 20000,
            'scope' => 'category',
            'category_id' => $category->id,
            'min_quantity' => 2,
            'active' => true,
        ]);

        $this->postJson(route('order.flow.dine_in', $table->token), [
            'items' => [
                ['product_id' => $productA->id, 'quantity' => 1],
                ['product_id' => $productB->id, 'quantity' => 1],
            ],
            'idempotency_key' => 'promo-category-fixed',
        ])->assertCreated();

        $order = Order::query()->firstOrFail();

        $this->assertSame(150000.0, (float) $order->subtotal);
        $this->assertSame(20000.0, (float) $order->discount_total);
        $this->assertSame(130000.0, (float) $order->total);
        $this->assertSame('Categoría con $20.000 menos', $order->promotion_label);
        $this->assertSame(20000.0, (float) $order->items()->sum('discount_total'));
    }

    public function test_promotion_respects_days_and_time_window(): void
    {
        Carbon::setTestNow('2026-12-13 12:00:00');

        try {
            $restaurant = $this->restaurant();
            $category = $this->category($restaurant);
            $product = $this->product($restaurant, $category);
            $promotion = $this->promotion($restaurant, $product, [
                'days_of_week' => [7],
                'starts_time' => '11:00',
                'ends_time' => '13:00',
            ]);

            $this->get(route('public.menu.catalog', $restaurant->business->slug))
                ->assertOk()
                ->assertJsonPath('promotions.0.label', 'Pargo 2x1');

            $promotion->update([
                'starts_time' => '14:00',
                'ends_time' => '15:00',
            ]);

            $this->get(route('public.menu.catalog', $restaurant->business->slug))
                ->assertOk()
                ->assertJsonPath('promotions', []);

            $promotion->update([
                'starts_time' => '11:00',
                'ends_time' => '13:00',
                'days_of_week' => [6],
            ]);

            $this->get(route('public.menu.catalog', $restaurant->business->slug))
                ->assertOk()
                ->assertJsonPath('promotions', []);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_legacy_menu_order_route_uses_the_shared_pricing_service(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant);
        $product = $this->product($restaurant, $category);
        $this->promotion($restaurant, $product);
        $table = $this->table($restaurant);

        $this->withSession([
            'customer_table_'.$restaurant->id => [
                'id' => $table->id,
                'expires_at' => now()->addHour()->timestamp,
            ],
        ])->postJson(route('public.order.store', $restaurant->business->slug), [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'notes' => 'Sin cubiertos',
        ])->assertOk()
            ->assertJsonPath('ok', true);

        $order = Order::query()->firstOrFail();

        $this->assertSame(160000.0, (float) $order->total);
        $this->assertSame(40000.0, (float) $order->discount_total);
        $this->assertSame('Pargo 2x1', $order->promotion_label);
    }

    public function test_whatsapp_summary_suggests_the_missing_quantity_for_a_near_promotion(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant);
        $product = $this->product($restaurant, $category);
        $this->promotion($restaurant, $product);
        $this->zone($restaurant);
        $this->fakeWhatsAppAndFallbackAi();

        $this->postJson('/webhooks/evolution/instPromo', $this->aiPayload(
            'Quiero 1 pargo frito para domicilio en Centro, mi dirección es Calle 123, me llamo Juan, pago efectivo',
            'promo-hint-1',
        ))->assertOk();

        $summary = (string) collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/message/sendText/'))
            ->map(fn (array $pair) => (string) ($pair[0]['text'] ?? ''))
            ->last();

        $this->assertSame(0, Order::query()->count());
        $this->assertStringContainsString('Promo Pargo 2x1', $summary);
        $this->assertStringContainsString('agrega 1 unidad más', $summary);
        $this->assertStringContainsString('ahorra hasta $40.000', $summary);
    }
}
