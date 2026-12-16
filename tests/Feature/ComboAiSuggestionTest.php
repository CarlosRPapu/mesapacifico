<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Combo;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AI\ComboAiSuggestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ComboAiSuggestionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ai.provider' => 'gemini',
            'services.ai.api_key' => 'test-ai-key',
            'services.ai.model' => 'gemini-test',
            'services.ai.base_url' => 'https://generativelanguage.googleapis.com',
            'services.ai.timeout' => 7,
            'services.ai.connect_timeout' => 3,
            'services.ai.max_output_tokens' => 800,
            'services.ai.max_attempts' => 1,
            'services.ai.retry_delay_ms' => 0,
        ]);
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

    private function product(Restaurant $restaurant, ?int $categoryId, string $name, float $price, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'category_id' => $categoryId,
            'name' => $name,
            'description' => '',
            'price' => $price,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 10,
            'sort_order' => 0,
        ], $attributes));
    }

    /**
     * Menú típico de El Pacífico: platos fuertes, bebida y postre.
     *
     * @return array{restaurant: Restaurant, products: array<string, Product>}
     */
    private function pacificoMenu(): array
    {
        $restaurant = $this->restaurant();
        $seafood = $this->category($restaurant, 'Mariscos');
        $fish = $this->category($restaurant, 'Pescados');
        $drinks = $this->category($restaurant, 'Bebidas');
        $desserts = $this->category($restaurant, 'Postres');

        return [
            'restaurant' => $restaurant,
            'products' => [
                'pargo' => $this->product($restaurant, $fish->id, 'Pargo frito', 32000),
                'ceviche' => $this->product($restaurant, $seafood->id, 'Ceviche mixto', 24000),
                'arroz' => $this->product($restaurant, $seafood->id, 'Arroz marinero', 30000),
                'limonada' => $this->product($restaurant, $drinks->id, 'Limonada natural', 8000),
                'torta' => $this->product($restaurant, $desserts->id, 'Torta de chocolate', 12000),
            ],
        ];
    }

    private function fakeGemini(array $combos): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode($combos)]]],
                ]],
            ], 200),
        ]);
    }

    public function test_service_builds_validated_proposals_from_ai(): void
    {
        ['restaurant' => $restaurant, 'products' => $p] = $this->pacificoMenu();

        $this->fakeGemini([
            [
                'name' => 'Combo Pargo + Limonada',
                'description' => 'Pargo frito con limonada natural.',
                'items' => [
                    ['product_id' => $p['pargo']->id, 'quantity' => 1],
                    ['product_id' => $p['limonada']->id, 'quantity' => 1],
                ],
                'price' => 34000,
            ],
            [
                'name' => 'Combo Ceviche + Torta',
                'description' => 'Ceviche mixto con torta de chocolate.',
                'items' => [
                    ['product_id' => $p['ceviche']->id, 'quantity' => 1],
                    ['product_id' => $p['torta']->id, 'quantity' => 1],
                ],
                'price' => 30000,
            ],
            [
                'name' => 'Combo Arroz + Limonada',
                'description' => 'Arroz marinero con limonada.',
                'items' => [
                    ['product_id' => $p['arroz']->id, 'quantity' => 2],
                    ['product_id' => $p['limonada']->id, 'quantity' => 1],
                ],
                'price' => 60000,
            ],
        ]);

        $proposals = app(ComboAiSuggestionService::class)->suggest($restaurant);

        $this->assertCount(3, $proposals);

        $allowedIds = collect($p)->map(fn (Product $product): int => (int) $product->id)->all();

        foreach ($proposals as $proposal) {
            $this->assertGreaterThanOrEqual(2, count($proposal['items']));

            foreach ($proposal['items'] as $item) {
                $this->assertContains((int) $item['product_id'], $allowedIds);
                $this->assertGreaterThanOrEqual(1, (int) $item['quantity']);
                $this->assertLessThanOrEqual(20, (int) $item['quantity']);
            }

            $normal = (float) $proposal['normal_total'];
            $price = (float) $proposal['price'];

            $this->assertGreaterThanOrEqual($normal * 0.80 - 1, $price);
            $this->assertLessThanOrEqual($normal * 0.90 + 1, $price);
        }
    }

    public function test_ai_product_from_another_restaurant_is_rejected(): void
    {
        ['restaurant' => $restaurant, 'products' => $p] = $this->pacificoMenu();
        $other = $this->restaurant('Otro Restaurante');
        $foreign = $this->product($other, null, 'Producto ajeno', 15000);

        // Todas las propuestas incluyen un producto de OTRO restaurante.
        $this->fakeGemini([
            [
                'name' => 'Combo inválido 1',
                'items' => [
                    ['product_id' => $foreign->id, 'quantity' => 1],
                    ['product_id' => $p['pargo']->id, 'quantity' => 1],
                ],
                'price' => 30000,
            ],
            [
                'name' => 'Combo inválido 2',
                'items' => [
                    ['product_id' => $foreign->id, 'quantity' => 1],
                    ['product_id' => $p['limonada']->id, 'quantity' => 1],
                ],
                'price' => 20000,
            ],
        ]);

        $proposals = app(ComboAiSuggestionService::class)->suggest($restaurant);

        $this->assertGreaterThanOrEqual(3, count($proposals));

        foreach ($proposals as $proposal) {
            foreach ($proposal['items'] as $item) {
                $this->assertNotSame((int) $foreign->id, (int) $item['product_id']);
                $this->assertSame($restaurant->id, (int) Product::query()->findOrFail($item['product_id'])->restaurant_id);
            }
        }
    }

    public function test_fallback_is_used_when_ai_fails_or_has_no_key(): void
    {
        ['restaurant' => $restaurant] = $this->pacificoMenu();

        // La IA responde con error: debe caer al respaldo determinista.
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'boom'], 500),
        ]);

        $proposals = app(ComboAiSuggestionService::class)->suggest($restaurant);

        $this->assertGreaterThanOrEqual(3, count($proposals));

        foreach ($proposals as $proposal) {
            $this->assertNotEmpty($proposal['name']);
            $this->assertGreaterThanOrEqual(2, count($proposal['items']));
            $this->assertGreaterThan(0, (float) $proposal['price']);
            $this->assertGreaterThanOrEqual(1, (int) $proposal['savings_percent']);
            $this->assertLessThanOrEqual(20, (int) $proposal['savings_percent']);
        }
    }

    public function test_fallback_is_used_when_no_api_key_is_configured(): void
    {
        ['restaurant' => $restaurant] = $this->pacificoMenu();
        config(['services.ai.api_key' => '']);

        Http::fake();

        $proposals = app(ComboAiSuggestionService::class)->suggest($restaurant);

        $this->assertGreaterThanOrEqual(3, count($proposals));
        Http::assertNothingSent();
    }

    public function test_owner_sees_ai_suggestions_and_create_button(): void
    {
        ['restaurant' => $restaurant, 'products' => $p] = $this->pacificoMenu();
        $owner = $this->user($restaurant, User::ROLE_OWNER);

        $this->fakeGemini([
            [
                'name' => 'Combo Pargo + Limonada',
                'description' => 'Pargo frito con limonada natural.',
                'items' => [
                    ['product_id' => $p['pargo']->id, 'quantity' => 1],
                    ['product_id' => $p['limonada']->id, 'quantity' => 1],
                ],
                'price' => 34000,
            ],
            [
                'name' => 'Combo Ceviche + Torta',
                'items' => [
                    ['product_id' => $p['ceviche']->id, 'quantity' => 1],
                    ['product_id' => $p['torta']->id, 'quantity' => 1],
                ],
                'price' => 30000,
            ],
            [
                'name' => 'Combo Arroz + Limonada',
                'items' => [
                    ['product_id' => $p['arroz']->id, 'quantity' => 1],
                    ['product_id' => $p['limonada']->id, 'quantity' => 1],
                ],
                'price' => 32000,
            ],
        ]);

        $this->actingAsUser($owner)
            ->post(route('restaurant.combos.suggest'))
            ->assertRedirect()
            ->assertSessionHas('combo_suggestions', fn ($value): bool => is_array($value) && count($value) >= 3);

        $this->actingAsUser($owner)
            ->get(route('restaurant.combos'))
            ->assertOk()
            ->assertSee('Sugerencias con IA')
            ->assertSee('Guardar como borrador')
            ->assertSee('Combo Pargo + Limonada');
    }

    public function test_cashier_cannot_request_ai_suggestions(): void
    {
        ['restaurant' => $restaurant] = $this->pacificoMenu();
        $cashier = $this->user($restaurant, User::ROLE_CASHIER);

        Http::fake();

        $this->actingAsUser($cashier)
            ->post(route('restaurant.combos.suggest'))
            ->assertForbidden();
    }

    public function test_creating_a_suggested_combo_in_one_click_stores_a_draft(): void
    {
        ['restaurant' => $restaurant, 'products' => $p] = $this->pacificoMenu();
        $owner = $this->user($restaurant, User::ROLE_OWNER);

        $this->actingAsUser($owner)
            ->post(route('restaurant.combos.store'), [
                'name' => 'Combo Pargo + Limonada',
                'description' => 'Pargo frito con limonada natural.',
                'price' => 34000,
                'is_active' => 0,
                'items' => [
                    ['product_id' => $p['pargo']->id, 'quantity' => 1],
                    ['product_id' => $p['limonada']->id, 'quantity' => 1],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $combo = Combo::query()->firstOrFail();

        $this->assertSame($restaurant->id, $combo->restaurant_id);
        $this->assertFalse((bool) $combo->is_active);
        $this->assertSame(34000.0, (float) $combo->price);
        $this->assertSame(2, $combo->items()->count());
        $this->assertFalse($combo->fresh()->load('items.product')->isOrderable());

        // El dueño ve el combo generado en la bandeja de revisión para aceptarlo o ajustarlo.
        $this->actingAsUser($owner)
            ->get(route('restaurant.combos'))
            ->assertOk()
            ->assertSee('Pendientes de revisión')
            ->assertSee('Combo Pargo + Limonada')
            ->assertSee('Ajustar')
            ->assertSee('Aprobar y mostrar en carta');

        // No aparece en la carta/catálogo hasta que el dueño lo apruebe.
        $this->get(route('public.menu.catalog', $restaurant->business->slug))
            ->assertOk()
            ->assertJsonPath('combos', []);

        // El dueño lo aprueba y recién ahí se publica.
        $this->actingAsUser($owner)
            ->patch(route('restaurant.combos.toggle', $combo))
            ->assertRedirect();

        $this->assertTrue((bool) $combo->fresh()->is_active);
        $this->assertTrue($combo->fresh()->load('items.product')->isOrderable());

        $this->get(route('public.menu.catalog', $restaurant->business->slug))
            ->assertOk()
            ->assertJsonPath('combos.0.name', 'Combo Pargo + Limonada');
    }

    public function test_combo_without_state_is_saved_as_draft_by_default(): void
    {
        ['restaurant' => $restaurant, 'products' => $p] = $this->pacificoMenu();
        $owner = $this->user($restaurant, User::ROLE_OWNER);

        // Sin enviar "is_active": el combo debe quedar en borrador.
        $this->actingAsUser($owner)
            ->post(route('restaurant.combos.store'), [
                'name' => 'Combo Ceviche + Torta',
                'price' => 30000,
                'items' => [
                    ['product_id' => $p['ceviche']->id, 'quantity' => 1],
                    ['product_id' => $p['torta']->id, 'quantity' => 1],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $combo = Combo::query()->firstOrFail();

        $this->assertFalse((bool) $combo->is_active);
        $this->assertFalse($combo->fresh()->load('items.product')->isOrderable());
    }

    public function test_command_generates_and_saves_combos_for_a_restaurant(): void
    {
        ['restaurant' => $restaurant, 'products' => $p] = $this->pacificoMenu();
        $restaurant->business->update(['slug' => 'el-pacifico', 'name' => 'El Pacífico']);

        $this->fakeGemini([
            [
                'name' => 'Combo Pargo + Limonada',
                'items' => [
                    ['product_id' => $p['pargo']->id, 'quantity' => 1],
                    ['product_id' => $p['limonada']->id, 'quantity' => 1],
                ],
                'price' => 34000,
            ],
            [
                'name' => 'Combo Ceviche + Torta',
                'items' => [
                    ['product_id' => $p['ceviche']->id, 'quantity' => 1],
                    ['product_id' => $p['torta']->id, 'quantity' => 1],
                ],
                'price' => 30000,
            ],
            [
                'name' => 'Combo Arroz + Limonada',
                'items' => [
                    ['product_id' => $p['arroz']->id, 'quantity' => 1],
                    ['product_id' => $p['limonada']->id, 'quantity' => 1],
                ],
                'price' => 32000,
            ],
        ]);

        $this->artisan('combos:suggest-for', ['name' => 'El Pacífico', '--save' => true])
            ->assertExitCode(0);

        $combos = Combo::query()->where('restaurant_id', $restaurant->id)->with('items.product')->get();

        $this->assertGreaterThanOrEqual(3, $combos->count());

        $allowedIds = collect($p)->map(fn (Product $product): int => (int) $product->id)->all();

        foreach ($combos as $combo) {
            // Los combos generados por IA se guardan como borrador, no se publican solos.
            $this->assertFalse((bool) $combo->is_active);
            $this->assertGreaterThanOrEqual(2, $combo->items->count());

            foreach ($combo->items as $item) {
                $this->assertContains((int) $item->product_id, $allowedIds);
            }
        }

        // Nada de esto aparece todavía en la carta pública ni en el catálogo offline.
        $this->get(route('public.menu.catalog', $restaurant->business->slug))
            ->assertOk()
            ->assertJsonPath('combos', []);
    }
}
