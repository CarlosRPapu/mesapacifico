<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderRound;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MenuComandaOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
        ]);
    }

    private function restaurant(array $attributes = []): Restaurant
    {
        $business = Business::query()->create([
            'name' => 'Comanda '.uniqid(),
            'slug' => 'comanda-'.uniqid(),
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

    private function user(Restaurant $restaurant, string $role = User::ROLE_WAITER): User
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

    private function category(Restaurant $restaurant, string $name, int $order = 0): Category
    {
        return Category::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => $name,
            'sort_order' => $order,
            'active' => true,
        ]);
    }

    private function product(Restaurant $restaurant, Category $category, string $name, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'category_id' => $category->id,
            'name' => $name,
            'description' => 'Preparación de la casa',
            'price' => 12000.0,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
            'stock' => 10,
            'featured' => false,
            'prep_minutes' => 0,
            'sort_order' => 0,
        ], $attributes));
    }

    private function table(Restaurant $restaurant, array $attributes = []): RestaurantTable
    {
        return RestaurantTable::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'name' => 'Mesa 4',
            'code' => 'M4-'.uniqid(),
            'token' => 'mesa-token-'.uniqid(),
            'active' => true,
        ], $attributes));
    }

    private function actingAsStaff(User $user): static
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
            'source' => 'web',
            'status' => 'pending',
            'payment_status' => 'pending',
            'customer_name' => 'Mesa',
            'subtotal' => 30000,
            'delivery_fee' => 0,
            'total' => 30000,
        ], $attributes));
    }

    public function test_menu_filters_by_category_and_search_without_losing_context(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $fuertes = $this->category($restaurant, 'Fuertes', 1);
        $bebidas = $this->category($restaurant, 'Bebidas', 2);
        $this->product($restaurant, $fuertes, 'Bandeja paisa');
        $this->product($restaurant, $bebidas, 'Jugo natural');
        $this->product($restaurant, $bebidas, 'Limonada');

        $this->actingAsStaff($owner)
            ->get(route('restaurant.products'))
            ->assertOk()
            ->assertSee('Todas')
            ->assertSee('Buscar en la carta')
            ->assertSee('Más acciones')
            ->assertSee('Nueva categoría')
            ->assertSee('+ Nuevo')
            ->assertSee('categoria='.$fuertes->id, false)
            ->assertSee('Bandeja paisa')
            ->assertSee('Jugo natural');

        $this->actingAsStaff($owner)
            ->get(route('restaurant.products', ['q' => 'jugo']))
            ->assertOk()
            ->assertSee('Jugo natural')
            ->assertDontSee('Bandeja paisa')
            ->assertDontSee('Limonada')
            ->assertSee('Limpiar búsqueda')
            ->assertViewHas('visibleCategories', function ($groups): bool {
                return $groups->count() === 1
                    && $groups->first()['category']->name === 'Bebidas'
                    && $groups->first()['products']->pluck('name')->all() === ['Jugo natural'];
            });

        $this->actingAsStaff($owner)
            ->get(route('restaurant.products', ['categoria' => $fuertes->id]))
            ->assertOk()
            ->assertSee('Bandeja paisa')
            ->assertDontSee('Jugo natural')
            ->assertDontSee('Limonada')
            ->assertSee('categoria='.$fuertes->id.'" aria-current="page"', false);

        $this->actingAsStaff($owner)
            ->get(route('restaurant.products', ['categoria' => $bebidas->id, 'q' => 'limonada']))
            ->assertOk()
            ->assertSee('Limonada')
            ->assertDontSee('Jugo natural')
            ->assertDontSee('Bandeja paisa')
            ->assertSee('categoria='.$bebidas->id, false)
            ->assertSee('name="q" value="limonada"', false);

        $this->actingAsStaff($owner)
            ->get(route('restaurant.products', ['q' => 'inexistente']))
            ->assertOk()
            ->assertSee('No encontramos platos con esos filtros.')
            ->assertSee('Ver toda la carta')
            ->assertDontSee('data-comanda-add', false);
    }

    public function test_menu_separates_secondary_actions_and_respects_role_capabilities(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $waiter = $this->user($restaurant, User::ROLE_WAITER);
        $category = $this->category($restaurant, 'Fuertes');
        $available = $this->product($restaurant, $category, 'Pargo frito');
        $this->product($restaurant, $category, 'Sopa agotada', [
            'available' => false,
            'is_available' => false,
            'is_sold_out' => true,
            'stock' => 0,
        ]);
        $this->table($restaurant);

        $this->actingAsStaff($owner)
            ->get(route('restaurant.products'))
            ->assertOk()
            ->assertSee('Más acciones')
            ->assertSee('Importar desde texto')
            ->assertSee('Promociones')
            ->assertSee('Reactivar agotados')
            ->assertSee('+ Nuevo')
            ->assertSee('data-comanda-add', false);

        $waiterHtml = (string) $this->actingAsStaff($waiter)
            ->get(route('restaurant.products'))
            ->assertOk()
            ->assertSee('Pargo frito')
            ->assertSee('Agotado')
            ->assertDontSee('+ Nuevo')
            ->assertDontSee('Más acciones')
            ->assertDontSee('Importar desde texto')
            ->assertDontSee('Reactivar agotados')
            ->assertDontSee('Editar')
            ->getContent();

        $this->assertSame(1, substr_count($waiterHtml, 'data-comanda-add'));
        $this->assertStringContainsString('data-product-id="'.$available->id.'"', $waiterHtml);
    }

    public function test_waiter_comanda_is_auto_confirmed_and_visible_in_kds_without_extra_accept_step(): void
    {
        $restaurant = $this->restaurant(['order_flow_mode' => 'require_confirmation']);
        $waiter = $this->user($restaurant, User::ROLE_WAITER);
        $category = $this->category($restaurant, 'Fuertes');
        $product = $this->product($restaurant, $category, 'Pargo frito', [
            'price' => 15000.0,
            'stock' => 5,
        ]);
        $table = $this->table($restaurant, ['name' => 'Mesa 7']);

        $response = $this->actingAsStaff($waiter)->postJson(route('restaurant.comanda.store'), [
            'restaurant_table_id' => $table->id,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2, 'notes' => 'Sin cebolla'],
            ],
            'notes' => 'Mesa con prisa',
            'diner_alias' => 'Mesa 7',
            'idempotency_key' => 'comanda-waiter-1',
        ]);

        $response->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('created', true)
            ->assertJsonPath('round.status', 'pending')
            ->assertJsonPath('round.requires_confirmation', true)
            ->assertJsonPath('order.status', 'pending')
            ->assertJsonMissingPath('order.total');

        $round = OrderRound::query()->firstOrFail();
        $order = Order::query()->firstOrFail();
        $this->assertSame($waiter->id, $round->confirmed_by);
        $this->assertNotNull($round->confirmed_at);
        $this->assertFalse($round->isAwaitingConfirmation());
        $this->assertSame('direct', $round->origin);
        $this->assertSame($order->id, $round->order_id);
        $this->assertSame($table->id, $order->restaurant_table_id);
        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertSame('Sin cebolla', $round->items()->firstOrFail()->notes);
        $this->assertNotNull($round->confirmed_at);

        $kds = $this->actingAsStaff($waiter)
            ->get(route('restaurant.kds.index'))
            ->assertOk()
            ->assertSee('Mesa 7')
            ->assertSee('Pargo frito')
            ->assertDontSee('Aceptar comanda');

        $this->actingAsStaff($waiter)
            ->post(route('restaurant.kds.preparing', $round))
            ->assertRedirect();

        $this->assertSame('preparing', $round->fresh()->status);
    }

    public function test_staff_comanda_retry_is_idempotent_and_does_not_duplicate_round_or_discount_stock_twice(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $category = $this->category($restaurant, 'Fuertes');
        $product = $this->product($restaurant, $category, 'Pargo frito', ['stock' => 4]);
        $table = $this->table($restaurant);
        $payload = [
            'restaurant_table_id' => $table->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'diner_alias' => 'Mesa 4',
            'idempotency_key' => 'comanda-retry-1',
        ];

        $this->actingAsStaff($owner)
            ->postJson(route('restaurant.comanda.store'), $payload)
            ->assertCreated()
            ->assertJsonPath('created', true);

        $this->actingAsStaff($owner)
            ->postJson(route('restaurant.comanda.store'), $payload)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('created', false);

        $this->assertSame(1, OrderRound::query()->count());
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(3, (int) $product->fresh()->stock);
    }

    public function test_staff_comanda_rejects_invalid_table_sold_out_items_and_unauthorized_roles(): void
    {
        $restaurant = $this->restaurant();
        $otherRestaurant = $this->restaurant();
        $waiter = $this->user($restaurant, User::ROLE_WAITER);
        $cashier = $this->user($restaurant, User::ROLE_CASHIER);
        $kitchen = $this->user($restaurant, User::ROLE_KITCHEN);
        $category = $this->category($restaurant, 'Fuertes');
        $product = $this->product($restaurant, $category, 'Pargo frito', ['stock' => 1]);
        $soldOut = $this->product($restaurant, $category, 'Sopa agotada', [
            'available' => false,
            'is_available' => false,
            'is_sold_out' => true,
            'stock' => 0,
        ]);
        $foreignTable = $this->table($otherRestaurant);
        $ownTable = $this->table($restaurant);

        $this->actingAsStaff($waiter)
            ->postJson(route('restaurant.comanda.store'), [
                'restaurant_table_id' => $foreignTable->id,
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'idempotency_key' => 'foreign-table',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('restaurant_table_id');

        $this->actingAsStaff($cashier)
            ->postJson(route('restaurant.comanda.store'), [
                'restaurant_table_id' => $ownTable->id,
                'items' => [['product_id' => $product->id, 'quantity' => 21]],
                'idempotency_key' => 'too-many',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.quantity');

        $this->actingAsStaff($waiter)
            ->postJson(route('restaurant.comanda.store'), [
                'restaurant_table_id' => $ownTable->id,
                'items' => [['product_id' => $soldOut->id, 'quantity' => 1]],
                'idempotency_key' => 'sold-out',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->actingAsStaff($waiter)
            ->postJson(route('restaurant.comanda.store'), [
                'restaurant_table_id' => $ownTable->id,
                'items' => [],
                'idempotency_key' => 'empty',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->actingAsStaff($kitchen)
            ->postJson(route('restaurant.comanda.store'), [
                'restaurant_table_id' => $ownTable->id,
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'idempotency_key' => 'kitchen-not-allowed',
            ])
            ->assertForbidden();

        $this->assertSame(0, OrderRound::query()->count());
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(1, (int) $product->fresh()->stock);
    }

    public function test_accepted_order_hides_redundant_preparing_action_on_detail_and_board(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $table = $this->table($restaurant);
        $accepted = $this->order($restaurant, [
            'restaurant_table_id' => $table->id,
            'status' => 'accepted',
            'customer_name' => null,
        ]);

        $this->actingAsStaff($owner)
            ->get(route('restaurant.operations.orders.show', $accepted))
            ->assertOk()
            ->assertSee('En preparación')
            ->assertSee('Marcar listo')
            ->assertSee('name="status" value="ready"', false)
            ->assertDontSee('name="status" value="preparing"', false);

        $this->actingAsStaff($owner)
            ->get(route('restaurant.operations.orders'))
            ->assertOk()
            ->assertSee($accepted->order_number)
            ->assertSee('Marcar listo')
            ->assertDontSee('name="status" value="preparing"', false);

        $pending = $this->order($restaurant, [
            'restaurant_table_id' => $table->id,
            'status' => 'pending',
            'customer_name' => null,
        ]);

        $this->actingAsStaff($owner)
            ->get(route('restaurant.operations.orders.show', $pending))
            ->assertOk()
            ->assertSee('Aceptar pedido')
            ->assertSee('name="status" value="preparing"', false);
    }

    public function test_table_account_is_linked_from_kds_and_respects_role_and_restaurant_scope(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $waiter = $this->user($restaurant, User::ROLE_WAITER);
        $kitchen = $this->user($restaurant, User::ROLE_KITCHEN);
        $delivery = $this->user($restaurant, User::ROLE_DELIVERY);
        $category = $this->category($restaurant, 'Fuertes');
        $product = $this->product($restaurant, $category, 'Pargo frito', ['price' => 12000.0, 'stock' => 5]);
        $table = $this->table($restaurant, ['name' => 'Mesa 4']);

        $this->actingAsStaff($waiter)
            ->postJson(route('restaurant.comanda.store'), [
                'restaurant_table_id' => $table->id,
                'items' => [['product_id' => $product->id, 'quantity' => 2]],
                'idempotency_key' => 'table-account-1',
            ])
            ->assertCreated();

        $this->actingAsStaff($owner)
            ->get(route('restaurant.kds.index'))
            ->assertOk()
            ->assertSee(route('restaurant.kds.table', $table), false);

        $this->actingAsStaff($owner)
            ->get(route('restaurant.kds.table', $table))
            ->assertOk()
            ->assertSee('Mesa 4')
            ->assertSee('Pargo frito')
            ->assertSee('Volver a cocina')
            ->assertSee('Ver pedidos')
            ->assertSee('Total acumulado de la mesa')
            ->assertSee('$24.000');

        $this->actingAsStaff($kitchen)
            ->get(route('restaurant.kds.table', $table))
            ->assertOk()
            ->assertSee('Mesa 4')
            ->assertSee('Pargo frito')
            ->assertDontSee('Total acumulado de la mesa')
            ->assertDontSee('$24.000');

        $this->actingAsStaff($delivery)
            ->get(route('restaurant.kds.table', $table))
            ->assertForbidden();

        $otherRestaurant = $this->restaurant();
        $foreignTable = $this->table($otherRestaurant, ['name' => 'Mesa ajena']);

        $this->actingAsStaff($owner)
            ->get(route('restaurant.kds.table', $foreignTable))
            ->assertNotFound();
    }

    public function test_waiter_menu_exposes_inline_comanda_controls_and_bar_without_catalog_editing(): void
    {
        $restaurant = $this->restaurant();
        $waiter = $this->user($restaurant, User::ROLE_WAITER);
        $category = $this->category($restaurant, 'Fuertes');
        $product = $this->product($restaurant, $category, 'Pargo frito');
        $this->table($restaurant);

        $html = (string) $this->actingAsStaff($waiter)
            ->get(route('restaurant.products'))
            ->assertOk()
            ->assertSee('Enviar comanda')
            ->assertSee('data-comanda-bar-table', false)
            ->assertSee('data-comanda-bar-submit', false)
            ->assertSee('data-comanda-stepper="'.$product->id.'"', false)
            ->assertSee('data-comanda-row-inc="'.$product->id.'"', false)
            ->assertSee('data-comanda-row-dec="'.$product->id.'"', false)
            ->assertDontSee('Editar')
            ->assertDontSee('+ Nuevo')
            ->assertDontSee('Crear categoría')
            ->getContent();

        $this->assertSame(1, substr_count($html, 'data-comanda-add'));
    }
}
