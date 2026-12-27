<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Combo;
use App\Models\ComboItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\User;
use App\Models\Zone;
use App\Services\PublicMenuCache;
use App\Support\AssetVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PublicMenuAssetsAndCacheTest extends TestCase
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

    private function zone(Restaurant $restaurant, array $attributes = []): Zone
    {
        return Zone::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 3000,
            'estimated_minutes' => 20,
            'active' => true,
        ], $attributes));
    }

    private function owner(Restaurant $restaurant): User
    {
        return User::query()->create([
            'business_id' => $restaurant->business_id,
            'name' => 'Owner',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('1234'),
            'role' => User::ROLE_OWNER,
            'active' => true,
        ]);
    }

    public function test_public_layout_versions_assets_and_renders_branded_loader(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant);
        $this->product($restaurant, $category, ['image_path' => 'products/foo.webp']);
        $this->zone($restaurant);

        $response = $this->get(route('public.menu', $restaurant->business->slug));

        $response->assertOk()
            ->assertSee('rel="manifest" href="/manifest.webmanifest"', false)
            ->assertSee('id="appLoader"', false)
            ->assertSee('app-loader-badge', false)
            ->assertSee('Cargando menú', false)
            ->assertSee('css/menu.css?v=', false)
            ->assertSee('js/pwa.js?v=', false)
            ->assertSee('js/menu.js?v=', false);

        $this->assertStringContainsString('--accent:#f6b73c', (string) $response->getContent());
    }

    public function test_asset_version_helper_only_versions_existing_files(): void
    {
        $expectedHash = substr((string) hash_file('sha256', public_path('css/menu.css')), 0, 12);

        $this->assertMatchesRegularExpression(
            '#/css/menu\.css\?v=[a-f0-9]+$#',
            AssetVersion::url('css/menu.css')
        );
        $this->assertSame(
            asset('css/menu.css').'?v='.$expectedHash,
            AssetVersion::url('css/menu.css')
        );
        $this->assertSame(
            asset('css/no-existe-xyz.css'),
            AssetVersion::url('css/no-existe-xyz.css')
        );
    }

    public function test_html_responses_are_not_cached_by_browser_or_hosting(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
    }

    public function test_delivery_and_dine_in_views_use_cached_data_and_loader(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant);
        $this->product($restaurant, $category, [
            'name' => 'Pargo frito',
            'image_path' => 'products/pargo.webp',
        ]);
        $this->zone($restaurant, ['name' => 'Zona Norte']);
        $table = RestaurantTable::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Mesa 1',
            'code' => 'M1',
            'token' => 'token-'.uniqid(),
            'active' => true,
        ]);

        $this->get(route('order.flow.delivery.show', $restaurant->id))
            ->assertOk()
            ->assertSee('id="appLoader"', false)
            ->assertSee('app-loader-badge', false)
            ->assertSee('Pargo frito')
            ->assertSee('data-has-zones="1"', false)
            ->assertSee('decoding="async"', false)
            ->assertSee('js/delivery.js?v=', false);

        $this->get(route('order.flow.dine_in.show', $table->token))
            ->assertOk()
            ->assertSee('id="appLoader"', false)
            ->assertSee('Pargo frito')
            ->assertSee('decoding="async"', false)
            ->assertSee('js/payment-methods.js?v=', false);
    }

    public function test_public_menu_cache_refreshes_when_catalog_models_change(): void
    {
        $restaurant = $this->restaurant();
        $category = $this->category($restaurant, ['name' => 'Pescados']);
        $product = $this->product($restaurant, $category, ['name' => 'Pargo']);

        // Calienta todas las secciones de la caché pública.
        $this->assertSame(['Pargo'], PublicMenuCache::products($restaurant)->pluck('name')->all());
        $this->assertSame(['Pescados'], PublicMenuCache::categories($restaurant)->pluck('name')->all());
        $this->assertCount(0, PublicMenuCache::zones($restaurant));
        $this->assertCount(0, PublicMenuCache::combos($restaurant));

        $newProduct = $this->product($restaurant, $category, ['name' => 'Ceviche']);
        $this->assertEqualsCanonicalizing(
            ['Pargo', 'Ceviche'],
            PublicMenuCache::products($restaurant)->pluck('name')->all()
        );

        $category->update(['name' => 'Mariscos']);
        $this->assertSame(['Mariscos'], PublicMenuCache::categories($restaurant)->pluck('name')->all());

        $zone = $this->zone($restaurant, ['name' => 'Centro']);
        $this->assertSame(['Centro'], PublicMenuCache::zones($restaurant)->pluck('name')->all());

        $combo = Combo::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Combo del día',
            'description' => '',
            'price' => 20000.0,
            'is_active' => true,
        ]);
        $this->assertCount(0, PublicMenuCache::combos($restaurant));

        ComboItem::query()->create([
            'combo_id' => $combo->id,
            'product_id' => $newProduct->id,
            'quantity' => 1,
        ]);
        $this->assertSame([$combo->id], PublicMenuCache::combos($restaurant)->pluck('id')->all());

        $product->update([
            'is_sold_out' => true,
            'is_available' => false,
            'available' => false,
        ]);
        $this->assertNotContains('Pargo', PublicMenuCache::products($restaurant)->pluck('name')->all());

        // La reactivación masiva no dispara eventos de modelo: el controlador
        // debe limpiar la caché de forma explícita.
        $this->actingAs($this->owner($restaurant))
            ->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->patch(route('restaurant.products.reactivate'))
            ->assertRedirect();

        $this->assertContains('Pargo', PublicMenuCache::products($restaurant)->pluck('name')->all());
    }

    public function test_service_worker_and_pwa_registration_use_network_first_public_strategy(): void
    {
        $sw = (string) file_get_contents(public_path('sw.js'));

        $this->assertStringContainsString("const VERSION = 'v10';", $sw);
        $this->assertStringContainsString('mesapacifico-', $sw);
        $this->assertStringContainsString('phygital-', $sw);
        $this->assertStringContainsString("const PUBLIC_EXACT = ['/', '/solicitar', '/prueba-gratis'", $sw);
        $this->assertStringContainsString("const PRIVATE_EXACT = ['/app', '/admin', '/login'", $sw);
        $this->assertStringContainsString("const PRIVATE_PREFIXES = ['/app/', '/admin/', '/webhooks/', '/api/']", $sw);
        $this->assertStringContainsString('networkFirst(request)', $sw);
        $this->assertStringContainsString('staleWhileRevalidate(request)', $sw);
        $this->assertStringContainsString('self.skipWaiting()', $sw);

        $pwa = (string) file_get_contents(public_path('js/pwa.js'));
        $this->assertStringContainsString("register('/sw.js', { updateViaCache: 'none' })", $pwa);
        $this->assertStringContainsString('visibilitychange', $pwa);

        $htaccess = (string) file_get_contents(public_path('.htaccess'));
        $this->assertStringContainsString('sw\\.js|manifest\\.webmanifest', $htaccess);
        $this->assertStringContainsString('no-store', $htaccess);
    }
}
