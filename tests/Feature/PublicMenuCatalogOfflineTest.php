<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicMenuCatalogOfflineTest extends TestCase
{
    use RefreshDatabase;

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
            'whatsapp' => '+573001112233',
            'phone' => '+573004445566',
        ], $attributes));
    }

    private function category(Restaurant $restaurant, array $attributes = []): Category
    {
        return Category::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'name' => 'Categoría',
            'sort_order' => 0,
            'active' => true,
        ], $attributes));
    }

    private function product(Restaurant $restaurant, ?Category $category, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'category_id' => $category?->id,
            'name' => 'Producto',
            'description' => '',
            'price' => 10000.0,
            'image_path' => null,
            'available' => true,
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
            'code' => 'M1',
            'token' => 'table-token-'.uniqid(),
            'active' => true,
        ]);
    }

    public function test_catalog_endpoint_returns_only_own_orderable_products(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant, ['name' => 'Pescados', 'sort_order' => 1]);
        $active = $this->product($restaurant, $category, [
            'name' => 'Pargo frito',
            'price' => 32000.0,
            'featured' => true,
        ]);
        $soldOut = $this->product($restaurant, $category, [
            'name' => 'Agotado',
            'is_sold_out' => true,
            'available' => false,
        ]);

        $other = $this->restaurant();
        $otherCategory = $this->category($other, ['name' => 'Otra carta']);
        $otherProduct = $this->product($other, $otherCategory, ['name' => 'Ajeno']);

        $response = $this->getJson(route('public.menu.catalog', $restaurant->business->slug));

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('restaurant.id', $restaurant->id)
            ->assertJsonPath('categories.0.name', 'Pescados')
            ->assertJsonPath('categories.0.products.0.id', $active->id)
            ->assertJsonPath('categories.0.products.0.name', 'Pargo frito')
            ->assertJsonPath('categories.0.products.0.featured', true);

        $this->assertSame(32000.0, (float) $response->json('categories.0.products.0.price'));

        $ids = collect($response->json('categories'))
            ->flatMap(fn (array $group): array => collect($group['products'] ?? [])->pluck('id')->all())
            ->all();

        $this->assertContains($active->id, $ids);
        $this->assertNotContains($soldOut->id, $ids);
        $this->assertNotContains($otherProduct->id, $ids);
    }

    public function test_catalog_endpoint_is_cacheable_and_supports_etag(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant);
        $this->product($restaurant, $category);

        $first = $this->getJson(route('public.menu.catalog', $restaurant->business->slug));

        $first->assertOk();
        $cacheControl = (string) $first->headers->get('Cache-Control');
        $this->assertStringContainsString('max-age=60', $cacheControl);
        $this->assertStringContainsString('stale-while-revalidate=300', $cacheControl);

        $etag = $first->headers->get('ETag');
        $this->assertMatchesRegularExpression('/^"[a-f0-9]{32}"$/', (string) $etag);
        $this->assertNotEmpty($first->json('version'));

        $second = $this->withHeaders(['If-None-Match' => $etag])
            ->getJson(route('public.menu.catalog', $restaurant->business->slug));

        $second->assertStatus(304);
        $this->assertSame($etag, $second->headers->get('ETag'));
    }

    public function test_catalog_uses_table_context_from_the_session(): void
    {
        $restaurant = $this->restaurant([
            'whatsapp_config' => [
                'accepts_cash' => true,
                'accepts_transfer' => false,
                'payment_proof_required' => false,
            ],
        ]);
        $table = $this->table($restaurant);

        $response = $this->withSession([
            'customer_table_'.$restaurant->id => ['id' => $table->id, 'expires_at' => now()->addHour()->timestamp],
        ])->getJson(route('public.menu.catalog', $restaurant->business->slug));

        $response->assertOk()
            ->assertJsonPath('table.id', $table->id)
            ->assertJsonPath('payment.proof_required', false);

        $this->assertIsArray($response->json('payment.methods'));
        $this->assertArrayHasKey('cash_window_label', $response->json('payment'));
        $this->assertTrue($response->json('service.accepting_orders'));
    }

    public function test_menu_page_is_private_cacheable_and_ships_offline_hooks(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant);
        $this->product($restaurant, $category, ['image_path' => 'products/foo.webp']);

        $response = $this->get(route('public.menu', $restaurant->business->slug));

        $response->assertOk()
            ->assertSee('data-catalog-url', false)
            ->assertSee('offline-banner', false)
            ->assertSee('order-queue', false)
            ->assertSee('loading="lazy"', false)
            ->assertSee('decoding="async"', false);

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('max-age=30', $cacheControl);
        $this->assertStringContainsString('stale-while-revalidate=120', $cacheControl);
    }

    public function test_catalog_returns_404_for_unknown_restaurant(): void
    {
        $this->getJson(route('public.menu.catalog', 'no-existe'))->assertNotFound();
    }
}
