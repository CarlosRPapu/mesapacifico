<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Combo;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use App\Services\AI\RestaurantAiContextBuilder;
use App\Services\AI\WhatsAppAiResponder;
use App\Services\AI\WhatsAppConversationManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ComboManagementAndInventoryTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '573153403148';

    private function restaurant(array $attributes = []): Restaurant
    {
        $business = Business::query()->create([
            'name' => 'Negocio Combo',
            'slug' => 'negocio-combo-'.uniqid(),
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

        return Restaurant::query()->create(array_merge([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
            'whatsapp' => '+5491111111111',
            'phone' => '+5491199999999',
            'whatsapp_config' => [
                'accepts_transfer' => true,
                'accepts_cash' => true,
            ],
        ], $attributes));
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

    private function product(Restaurant $restaurant, array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => 'Producto',
            'description' => '',
            'price' => 10000,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 10,
            'sort_order' => 0,
        ], $attributes));
    }

    private function combo(Restaurant $restaurant, array $components, array $attributes = []): Combo
    {
        $combo = Combo::query()->create(array_merge([
            'restaurant_id' => $restaurant->id,
            'name' => 'Combo Familiar',
            'description' => 'Paquete para compartir',
            'price' => 45000,
            'is_active' => true,
        ], $attributes));

        foreach ($components as $productId => $quantity) {
            $combo->items()->create([
                'product_id' => (int) $productId,
                'quantity' => (int) $quantity,
            ]);
        }

        return $combo;
    }

    private function table(Restaurant $restaurant): RestaurantTable
    {
        return RestaurantTable::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Mesa 1',
            'code' => 'M1-'.uniqid(),
            'token' => 'table-combo-'.uniqid(),
            'active' => true,
        ]);
    }

    private function comboPayload(array $productQuantities, array $overrides = []): array
    {
        $items = [];

        foreach ($productQuantities as $productId => $quantity) {
            $items[] = ['product_id' => (int) $productId, 'quantity' => (int) $quantity];
        }

        return array_merge([
            'name' => 'Combo Familiar',
            'description' => 'Paquete para compartir',
            'price' => 45000,
            'is_active' => 1,
            'items' => $items,
        ], $overrides);
    }

    public function test_owner_can_create_edit_toggle_and_delete_a_combo(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $meal = $this->product($restaurant, ['name' => 'Pargo frito', 'price' => 30000]);
        $drink = $this->product($restaurant, ['name' => 'Limonada', 'price' => 8000]);

        $this->actingAsUser($owner)
            ->post(route('restaurant.combos.store'), $this->comboPayload([
                $meal->id => 2,
                $drink->id => 1,
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $combo = Combo::query()->firstOrFail();

        $this->assertSame($restaurant->id, $combo->restaurant_id);
        $this->assertSame('Combo Familiar', $combo->name);
        $this->assertSame(45000.0, (float) $combo->price);
        $this->assertTrue((bool) $combo->is_active);
        $this->assertSame(2, $combo->items()->count());

        $this->actingAsUser($owner)
            ->get(route('restaurant.combos'))
            ->assertOk()
            ->assertSee('Combo Familiar')
            ->assertSee('Nuevo combo');

        $this->actingAsUser($owner)
            ->put(route('restaurant.combos.update', $combo), $this->comboPayload([
                $meal->id => 3,
            ], [
                'name' => 'Combo Familiar Plus',
                'price' => 52000,
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $combo->refresh();

        $this->assertSame('Combo Familiar Plus', $combo->name);
        $this->assertSame(52000.0, (float) $combo->price);
        $this->assertSame(1, $combo->items()->count());
        $this->assertSame(3, (int) $combo->items()->firstOrFail()->quantity);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.combos.toggle', $combo))
            ->assertRedirect();

        $this->assertFalse((bool) $combo->fresh()->is_active);

        $this->actingAsUser($owner)
            ->delete(route('restaurant.combos.destroy', $combo))
            ->assertRedirect();

        $this->assertDatabaseMissing('combos', ['id' => $combo->id]);
        $this->assertDatabaseCount('combos', 0);
    }

    public function test_cashier_and_waiter_cannot_manage_combos(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);
        $combo = $this->combo($restaurant, [$product->id => 1]);
        $payload = $this->comboPayload([$product->id => 1]);

        foreach ([User::ROLE_CASHIER, User::ROLE_WAITER] as $role) {
            $user = $this->user($restaurant, $role);

            $this->actingAsUser($user)->get(route('restaurant.combos'))->assertForbidden();
            $this->actingAsUser($user)->post(route('restaurant.combos.store'), $payload)->assertForbidden();
            $this->actingAsUser($user)->put(route('restaurant.combos.update', $combo), $payload)->assertForbidden();
            $this->actingAsUser($user)->patch(route('restaurant.combos.toggle', $combo))->assertForbidden();
            $this->actingAsUser($user)->delete(route('restaurant.combos.destroy', $combo))->assertForbidden();
        }

        $this->assertDatabaseCount('combos', 1);
    }

    public function test_combo_rejects_products_from_another_restaurant_and_unavailable_products(): void
    {
        $restaurant = $this->restaurant();
        $other = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $otherProduct = $this->product($other);
        $soldOut = $this->product($restaurant, ['name' => 'Agotado', 'stock' => 0]);

        $this->actingAsUser($owner)
            ->post(route('restaurant.combos.store'), $this->comboPayload([$otherProduct->id => 1]))
            ->assertSessionHasErrors('items');

        $this->actingAsUser($owner)
            ->post(route('restaurant.combos.store'), $this->comboPayload([$soldOut->id => 1]))
            ->assertSessionHasErrors('items');

        $this->assertDatabaseCount('combos', 0);
    }

    public function test_catalog_exposes_available_combos_with_etag(): void
    {
        $restaurant = $this->restaurant();
        $meal = $this->product($restaurant, ['name' => 'Pargo frito', 'stock' => 10]);
        $drink = $this->product($restaurant, ['name' => 'Limonada', 'stock' => 10]);
        $this->combo($restaurant, [$meal->id => 1, $drink->id => 1]);

        $catalog = $this->get(route('public.menu.catalog', $restaurant->business->slug));

        $catalog->assertOk()
            ->assertJsonPath('combos.0.name', 'Combo Familiar')
            ->assertJsonPath('combos.0.price', 45000)
            ->assertJsonCount(2, 'combos.0.components');

        $etag = (string) $catalog->headers->get('ETag');
        $this->assertNotSame('', $etag);

        $this->withHeader('If-None-Match', $etag)
            ->get(route('public.menu.catalog', $restaurant->business->slug))
            ->assertStatus(304);

        $this->get(route('public.menu', $restaurant->business->slug))
            ->assertOk()
            ->assertSee('Combo Familiar');
    }

    public function test_combo_is_blocked_when_a_component_is_sold_out_or_without_stock(): void
    {
        $restaurant = $this->restaurant();
        $meal = $this->product($restaurant, ['name' => 'Pargo frito', 'stock' => 10]);
        $drink = $this->product($restaurant, ['name' => 'Limonada', 'stock' => 10]);
        $combo = $this->combo($restaurant, [$meal->id => 2, $drink->id => 1]);
        $table = $this->table($restaurant);

        $this->assertTrue($combo->fresh()->load('items.product')->isOrderable());

        $drink->update(['stock' => 0]);

        $this->assertFalse($combo->fresh()->load('items.product')->isOrderable());

        $this->get(route('public.menu.catalog', $restaurant->business->slug))
            ->assertOk()
            ->assertJsonPath('combos', []);

        $this->get(route('public.menu', $restaurant->business->slug))
            ->assertOk()
            ->assertDontSee('Combo Familiar');

        $this->postJson(route('order.flow.dine_in', $table->token), [
            'items' => [['combo_id' => $combo->id, 'quantity' => 1]],
            'idempotency_key' => 'combo-sold-out',
        ])->assertStatus(422);

        $this->assertSame(10, (int) $meal->fresh()->stock);
        $this->assertSame(0, Order::query()->count());

        $drink->update(['stock' => 10, 'is_sold_out' => false, 'is_available' => true, 'available' => true]);

        $this->assertTrue($combo->fresh()->load('items.product')->isOrderable());
    }

    public function test_order_deducts_component_stock_and_cancellation_restores_it(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $meal = $this->product($restaurant, ['name' => 'Pargo frito', 'stock' => 10]);
        $drink = $this->product($restaurant, ['name' => 'Limonada', 'stock' => 10]);
        $combo = $this->combo($restaurant, [$meal->id => 2, $drink->id => 1]);
        $table = $this->table($restaurant);

        $payload = [
            'items' => [['combo_id' => $combo->id, 'quantity' => 2]],
            'idempotency_key' => 'combo-stock-1',
        ];

        $this->postJson(route('order.flow.dine_in', $table->token), $payload)
            ->assertCreated()
            ->assertJsonPath('total', 90000);

        $this->assertSame(6, (int) $meal->fresh()->stock);
        $this->assertSame(8, (int) $drink->fresh()->stock);

        $order = Order::query()->firstOrFail();
        $item = $order->items()->firstOrFail();

        $this->assertSame('combo', $item->item_type);
        $this->assertSame($combo->id, $item->combo_id);
        $this->assertCount(2, $item->metadata['components']);

        $this->postJson(route('order.flow.dine_in', $table->token), $payload)->assertOk();

        $this->assertSame(6, (int) $meal->fresh()->stock);
        $this->assertSame(8, (int) $drink->fresh()->stock);
        $this->assertSame(1, Order::query()->count());

        $this->actingAsUser($owner)
            ->patch(route('restaurant.operations.orders.status', $order->id), [
                'status' => 'cancelled',
                'cancellation_reason' => 'Cliente canceló',
            ])
            ->assertRedirect();

        $this->assertSame(10, (int) $meal->fresh()->stock);
        $this->assertSame(10, (int) $drink->fresh()->stock);
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_web_and_whatsapp_charge_the_same_combo_price(): void
    {
        $restaurant = $this->restaurant();
        $meal = $this->product($restaurant, ['name' => 'Pargo frito', 'stock' => 100]);
        $drink = $this->product($restaurant, ['name' => 'Limonada', 'stock' => 100]);
        $combo = $this->combo($restaurant, [$meal->id => 1, $drink->id => 1]);
        $table = $this->table($restaurant);

        Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 0,
            'estimated_minutes' => 20,
            'active' => true,
        ]);

        $this->postJson(route('order.flow.dine_in', $table->token), [
            'items' => [['combo_id' => $combo->id, 'quantity' => 1]],
            'idempotency_key' => 'combo-parity-web',
        ])->assertCreated();

        $webOrder = Order::query()->latest('id')->firstOrFail();

        $context = app(RestaurantAiContextBuilder::class)->build($restaurant);
        $conversation = app(WhatsAppConversationManager::class);

        $recipient = self::PHONE.'@s.whatsapp.net';

        $conversation->handle(
            $restaurant,
            $recipient,
            'Quiero 1 combo familiar para domicilio en Centro, me llamo Juan, mi dirección es Calle 123, pago efectivo',
            $context,
        );

        $second = $conversation->handle($restaurant, $recipient, 'Sí', $context);

        $waOrder = $second['order'] ?? null;

        $this->assertInstanceOf(Order::class, $waOrder);
        $this->assertSame('delivery', $waOrder->order_type);
        $this->assertSame((float) $webOrder->subtotal, (float) $waOrder->subtotal);
        $this->assertSame((float) $webOrder->total, (float) $waOrder->total);
        $this->assertSame(45000.0, (float) $waOrder->total);
        $this->assertSame('combo', $waOrder->items()->firstOrFail()->item_type);
    }

    public function test_combo_question_is_answered_without_calling_the_ai(): void
    {
        $restaurant = $this->restaurant();
        $meal = $this->product($restaurant, ['name' => 'Pargo frito']);
        $this->combo($restaurant, [$meal->id => 1]);

        config([
            'services.ai.provider' => 'gemini',
            'services.ai.api_key' => 'test-ai-key',
            'services.ai.model' => 'gemini-test',
            'services.ai.base_url' => 'https://generativelanguage.googleapis.com',
            'services.ai.first_contact_greeting' => false,
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Respuesta de IA que no debe usarse']]]]],
            ], 200),
        ]);

        $response = app(WhatsAppAiResponder::class)->respond(
            $restaurant,
            '¿Qué combos tienen?',
            self::PHONE.'@s.whatsapp.net',
        );

        $this->assertFalse($response['used_ai']);
        $this->assertStringContainsString('Combo Familiar', $response['text']);
        $this->assertStringContainsString('$45.000', $response['text']);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_draft_combo_is_hidden_and_not_orderable_until_approved(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $meal = $this->product($restaurant, ['name' => 'Pargo frito', 'stock' => 10]);
        $drink = $this->product($restaurant, ['name' => 'Limonada', 'stock' => 10]);
        $combo = $this->combo($restaurant, [$meal->id => 1, $drink->id => 1], ['is_active' => false]);
        $table = $this->table($restaurant);

        // El combo en borrador no se puede pedir ni es orderable.
        $this->assertFalse($combo->fresh()->load('items.product')->isOrderable());

        $this->get(route('public.menu.catalog', $restaurant->business->slug))
            ->assertOk()
            ->assertJsonPath('combos', []);

        $this->get(route('public.menu', $restaurant->business->slug))
            ->assertOk()
            ->assertDontSee('Combo Familiar');

        $this->postJson(route('order.flow.dine_in', $table->token), [
            'items' => [['combo_id' => $combo->id, 'quantity' => 1]],
            'idempotency_key' => 'combo-draft-hidden',
        ])->assertStatus(422);

        $this->assertSame(0, Order::query()->count());

        // Tampoco aparece en el contexto del bot de WhatsApp / IA.
        $this->assertSame([], app(RestaurantAiContextBuilder::class)->build($restaurant)['combos']);

        // El dueño lo aprueba y recién ahí se publica.
        $this->actingAsUser($owner)
            ->patch(route('restaurant.combos.toggle', $combo))
            ->assertRedirect();

        $this->assertTrue((bool) $combo->fresh()->is_active);
        $this->assertTrue($combo->fresh()->load('items.product')->isOrderable());

        $this->get(route('public.menu.catalog', $restaurant->business->slug))
            ->assertOk()
            ->assertJsonPath('combos.0.name', 'Combo Familiar');
    }
}
