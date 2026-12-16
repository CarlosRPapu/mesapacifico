<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AI\MenuImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MenuImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Por defecto la IA queda deshabilitada para que las pruebas del
        // parser determinista no dependan de la red.
        $this->disableAi();
    }

    private function restaurant(string $name = 'El Pacífico'): Restaurant
    {
        $business = Business::query()->create([
            'name' => $name,
            'slug' => 'el-pacifico-'.uniqid(),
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
            'whatsapp' => '+573000000000',
            'phone' => '+573000000000',
            'whatsapp_config' => [
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ]);
    }

    private function user(Restaurant $restaurant, string $role): User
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

    private function category(Restaurant $restaurant, string $name): Category
    {
        return Category::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => $name,
            'sort_order' => 0,
            'active' => true,
        ]);
    }

    private function disableAi(): void
    {
        config([
            'services.ai.provider' => 'opencode',
            'services.ai.api_key' => '',
            'services.ai.model' => '',
            'services.ai.base_url' => '',
            'services.ai.timeout' => 8,
            'services.ai.connect_timeout' => 3,
            'services.ai.max_output_tokens' => 800,
        ]);
    }

    private function enableAi(): void
    {
        config([
            'services.ai.provider' => 'opencode',
            'services.ai.api_key' => 'test-ai-key',
            'services.ai.model' => 'qwen3.8-flash',
            'services.ai.base_url' => 'https://opencode.ai/inference/openai/v1',
            'services.ai.timeout' => 8,
            'services.ai.connect_timeout' => 3,
            'services.ai.max_output_tokens' => 800,
        ]);
    }

    public function test_owner_can_view_the_import_page(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);

        $this->actingAsUser($owner)
            ->get(route('restaurant.products.import'))
            ->assertOk()
            ->assertSee('Importar carta desde texto')
            ->assertSee('Analizar texto');
    }

    public function test_employees_cannot_access_the_importer(): void
    {
        $restaurant = $this->restaurant();

        foreach ([User::ROLE_CASHIER, User::ROLE_WAITER, User::ROLE_KITCHEN, User::ROLE_DELIVERY] as $role) {
            $employee = $this->user($restaurant, $role);

            $this->actingAsUser($employee)
                ->get(route('restaurant.products.import'))
                ->assertForbidden();

            $this->actingAsUser($employee)
                ->post(route('restaurant.products.import.preview'), ['menu_text' => 'Arroz marinero $28.000'])
                ->assertForbidden();

            $this->actingAsUser($employee)
                ->post(route('restaurant.products.import.store'), [
                    'items' => [
                        ['selected' => '1', 'category' => 'Bebidas', 'name' => 'Limonada', 'price' => '6000'],
                    ],
                ])
                ->assertForbidden();
        }
    }

    public function test_deterministic_parser_supports_multiple_formats(): void
    {
        $text = implode("\n", [
            'Entradas',
            'Empanada de carne $5.000',
            'Patacones - 8.000',
            '',
            'Bebidas',
            'Limonada natural: 6.000',
            'Jugo de lulo 7.500',
        ]);

        $items = app(MenuImportService::class)->parse($text);

        $this->assertCount(4, $items);

        $this->assertSame('Entradas', $items[0]['category']);
        $this->assertSame('Empanada de carne', $items[0]['name']);
        $this->assertSame(5000.0, $items[0]['price']);

        $this->assertSame('Entradas', $items[1]['category']);
        $this->assertSame('Patacones', $items[1]['name']);
        $this->assertSame(8000.0, $items[1]['price']);

        $this->assertSame('Bebidas', $items[2]['category']);
        $this->assertSame('Limonada natural', $items[2]['name']);
        $this->assertSame(6000.0, $items[2]['price']);

        $this->assertSame('Bebidas', $items[3]['category']);
        $this->assertSame('Jugo de lulo', $items[3]['name']);
        $this->assertSame(7500.0, $items[3]['price']);

        foreach ($items as $item) {
            $this->assertSame(15, $item['prep_minutes']);
            $this->assertGreaterThanOrEqual(0, $item['price']);
        }
    }

    public function test_parser_extracts_optional_description(): void
    {
        $items = app(MenuImportService::class)->parse('Arroz marinero $28.000 Delicioso con mariscos y coco');

        $this->assertCount(1, $items);
        $this->assertSame('Arroz marinero', $items[0]['name']);
        $this->assertSame(28000.0, $items[0]['price']);
        $this->assertSame('Delicioso con mariscos y coco', $items[0]['description']);
    }

    public function test_parser_accepts_formatted_prices_from_the_edit_form(): void
    {
        $service = app(MenuImportService::class);

        $this->assertSame(28000.0, $service->toPrice('28.000'));
        $this->assertSame(6000.0, $service->toPrice('6.000'));
        $this->assertSame(25000.0, $service->toPrice(25000));
        $this->assertSame(1500.5, $service->toPrice('1500.50'));
        $this->assertNull($service->toPrice(''));
    }

    public function test_falls_back_to_deterministic_when_ai_fails(): void
    {
        $this->enableAi();

        Http::fake([
            'https://opencode.ai/*' => Http::response(['error' => 'boom'], 500),
        ]);

        $text = implode("\n", [
            'Entradas',
            'Empanada de carne $5.000',
            'Bebidas',
            'Limonada natural: 6.000',
        ]);

        $items = app(MenuImportService::class)->parse($text);

        $this->assertCount(2, $items);
        $this->assertSame('Empanada de carne', $items[0]['name']);
        $this->assertSame(5000.0, $items[0]['price']);
        $this->assertSame('Limonada natural', $items[1]['name']);
        $this->assertSame(6000.0, $items[1]['price']);
    }

    public function test_falls_back_to_deterministic_when_ai_returns_invalid_json(): void
    {
        $this->enableAi();

        Http::fake([
            'https://opencode.ai/*' => Http::response([
                'choices' => [[
                    'message' => ['content' => 'Lo siento, no puedo ayudarte con eso.'],
                ]],
            ], 200),
        ]);

        $items = app(MenuImportService::class)->parse('Bebidas'."\n".'Limonada natural: 6.000');

        $this->assertCount(1, $items);
        $this->assertSame('Limonada natural', $items[0]['name']);
        $this->assertSame(6000.0, $items[0]['price']);
    }

    public function test_valid_ai_json_only_completes_missing_data_from_deterministic_parser(): void
    {
        $this->enableAi();

        Http::fake([
            'https://opencode.ai/*' => Http::response([
                'choices' => [[
                    'message' => ['content' => json_encode([
                        [
                            'category' => 'Bebidas',
                            'name' => 'Limonada natural',
                            'description' => 'Fresca y recién hecha',
                            'price' => 9999,
                        ],
                    ])],
                ]],
            ], 200),
        ]);

        $items = app(MenuImportService::class)->parse('Bebidas'."\n".'Limonada natural: 6.000');

        $this->assertCount(1, $items);
        // El precio determinista manda; la IA solo aporta la descripción.
        $this->assertSame(6000.0, $items[0]['price']);
        $this->assertSame('Fresca y recién hecha', $items[0]['description']);
    }

    public function test_owner_previews_and_imports_creating_categories_and_products(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);

        $text = implode("\n", [
            'Entradas',
            'Empanada de carne $5.000',
            'Bebidas',
            'Limonada natural: 6.000',
        ]);

        $this->actingAsUser($owner)
            ->post(route('restaurant.products.import.preview'), ['menu_text' => $text])
            ->assertRedirect(route('restaurant.products.import'))
            ->assertSessionHas('menu_import_rows', fn ($rows): bool => is_array($rows) && count($rows) === 2);

        $this->actingAsUser($owner)
            ->get(route('restaurant.products.import'))
            ->assertOk()
            ->assertSee('Empanada de carne')
            ->assertSee('Limonada natural')
            ->assertSee('Importar seleccionados');

        $this->actingAsUser($owner)
            ->post(route('restaurant.products.import.store'), [
                'items' => [
                    ['selected' => '1', 'category' => 'Entradas', 'name' => 'Empanada de carne', 'description' => '', 'price' => '5000', 'prep_minutes' => 15],
                    ['selected' => '1', 'category' => 'Bebidas', 'name' => 'Limonada natural', 'description' => 'Fresca', 'price' => '6000', 'prep_minutes' => 15],
                ],
            ])
            ->assertRedirect(route('restaurant.products'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('categories', 2);
        $this->assertDatabaseCount('products', 2);

        $entradas = Category::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('name', 'Entradas')
            ->firstOrFail();

        $product = Product::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('name', 'Empanada de carne')
            ->firstOrFail();

        $this->assertSame($entradas->id, $product->category_id);
        $this->assertSame(5000.0, (float) $product->price);
        $this->assertSame(15, (int) $product->prep_minutes);
        $this->assertTrue((bool) $product->is_available);
        $this->assertTrue((bool) $product->available);
        $this->assertFalse((bool) $product->is_sold_out);
    }

    public function test_import_skips_unselected_rows_and_reuses_existing_categories(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $existing = $this->category($restaurant, 'Bebidas');

        $this->actingAsUser($owner)
            ->post(route('restaurant.products.import.store'), [
                'items' => [
                    ['selected' => '1', 'category' => 'Bebidas', 'name' => 'Limonada natural', 'price' => '6000'],
                    ['category' => 'Postres', 'name' => 'Flan de coco', 'price' => '9000'],
                ],
            ])
            ->assertRedirect(route('restaurant.products'))
            ->assertSessionHasNoErrors();

        // La fila sin seleccionar no se guarda y no crea la categoría "Postres".
        $this->assertDatabaseCount('categories', 1);
        $this->assertDatabaseCount('products', 1);

        $product = Product::query()->firstOrFail();
        $this->assertSame('Limonada natural', $product->name);
        $this->assertSame($existing->id, $product->category_id);
    }

    public function test_import_requires_at_least_one_selected_row(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);

        $this->actingAsUser($owner)
            ->post(route('restaurant.products.import.store'), [
                'items' => [
                    ['category' => 'Bebidas', 'name' => 'Limonada natural', 'price' => '6000'],
                ],
            ])
            ->assertSessionHasErrors('items');

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('categories', 0);
    }
}
