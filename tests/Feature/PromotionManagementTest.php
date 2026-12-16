<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PromotionManagementTest extends TestCase
{
    use RefreshDatabase;

    private function restaurant(): Restaurant
    {
        $business = Business::query()->create([
            'name' => 'Negocio Promo',
            'slug' => 'negocio-promo-'.uniqid(),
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
            'whatsapp' => '+5491111111111',
            'phone' => '+5491199999999',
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

    private function category(Restaurant $restaurant): Category
    {
        return Category::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Platos fuertes',
            'sort_order' => 0,
            'active' => true,
        ]);
    }

    private function product(Restaurant $restaurant, ?Category $category = null): Product
    {
        return Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => $category?->id,
            'name' => 'Pargo frito',
            'description' => '',
            'price' => 100000,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 15,
            'sort_order' => 0,
        ]);
    }

    private function payload(int $productId, array $overrides = []): array
    {
        return array_merge([
            'name' => '2x1 Pargo',
            'discount_type' => 'percentage',
            'discount_value' => 20,
            'scope' => 'product',
            'product_id' => $productId,
            'min_quantity' => 2,
            'days_of_week' => [1, 2, 3, 4, 5, 6, 7],
            'active' => 1,
        ], $overrides);
    }

    public function test_owner_can_create_edit_toggle_and_delete_a_promotion(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $category = $this->category($restaurant);
        $product = $this->product($restaurant, $category);

        $this->actingAsUser($owner)
            ->post(route('restaurant.promotions.store'), $this->payload($product->id))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $promotion = Promotion::query()->firstOrFail();

        $this->actingAsUser($owner)
            ->get(route('restaurant.promotions'))
            ->assertOk()
            ->assertSee('2x1 Pargo')
            ->assertSee('Nueva promoción');

        $this->assertSame($restaurant->id, $promotion->restaurant_id);
        $this->assertSame('2x1 Pargo', $promotion->name);
        $this->assertSame('percentage', $promotion->discount_type);
        $this->assertSame('product', $promotion->scope);
        $this->assertSame($product->id, $promotion->product_id);
        $this->assertTrue((bool) $promotion->active);

        $this->actingAsUser($owner)
            ->put(route('restaurant.promotions.update', $promotion), $this->payload($product->id, [
                'name' => 'Pargo al 25%',
                'discount_value' => 25,
                'scope' => 'category',
                'product_id' => null,
                'category_id' => $category->id,
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $promotion->refresh();

        $this->assertSame('Pargo al 25%', $promotion->name);
        $this->assertSame('category', $promotion->scope);
        $this->assertSame($category->id, $promotion->category_id);
        $this->assertNull($promotion->product_id);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.promotions.toggle', $promotion))
            ->assertRedirect();

        $this->assertFalse((bool) $promotion->fresh()->active);

        $this->actingAsUser($owner)
            ->delete(route('restaurant.promotions.destroy', $promotion))
            ->assertRedirect();

        $this->assertDatabaseMissing('promotions', ['id' => $promotion->id]);
        $this->assertDatabaseCount('promotions', 0);
    }

    public function test_cashier_cannot_manage_promotions(): void
    {
        $restaurant = $this->restaurant();
        $cashier = $this->user($restaurant, User::ROLE_CASHIER);
        $product = $this->product($restaurant);
        $promotion = Promotion::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Promo existente',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'scope' => 'all',
            'min_quantity' => 1,
            'active' => true,
        ]);

        $this->actingAsUser($cashier)
            ->post(route('restaurant.promotions.store'), $this->payload($product->id))
            ->assertForbidden();

        $this->actingAsUser($cashier)
            ->put(route('restaurant.promotions.update', $promotion), $this->payload($product->id))
            ->assertForbidden();

        $this->actingAsUser($cashier)
            ->patch(route('restaurant.promotions.toggle', $promotion))
            ->assertForbidden();

        $this->actingAsUser($cashier)
            ->delete(route('restaurant.promotions.destroy', $promotion))
            ->assertForbidden();

        $this->assertDatabaseCount('promotions', 1);
    }

    public function test_promotion_scope_rejects_products_and_categories_from_another_restaurant(): void
    {
        $restaurant = $this->restaurant();
        $other = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $otherProduct = $this->product($other);
        $otherCategory = $this->category($other);

        $this->actingAsUser($owner)
            ->post(route('restaurant.promotions.store'), $this->payload($otherProduct->id))
            ->assertSessionHasErrors('product_id');

        $this->actingAsUser($owner)
            ->post(route('restaurant.promotions.store'), $this->payload(0, [
                'scope' => 'category',
                'product_id' => null,
                'category_id' => $otherCategory->id,
            ]))
            ->assertSessionHasErrors('category_id');

        $this->assertDatabaseCount('promotions', 0);
    }

    public function test_promotion_validation_messages_are_in_spanish(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $product = $this->product($restaurant);

        $this->actingAsUser($owner)
            ->from(route('restaurant.promotions'))
            ->post(route('restaurant.promotions.store'), $this->payload($product->id, [
                'name' => '',
                'discount_value' => 150,
            ]))
            ->assertRedirect(route('restaurant.promotions'))
            ->assertSessionHasErrors([
                'name' => 'El nombre de la promoción es obligatorio.',
                'discount_value' => 'El porcentaje de descuento no puede ser mayor a 100.',
            ]);
    }
}
