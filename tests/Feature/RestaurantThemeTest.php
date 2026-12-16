<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RestaurantThemeTest extends TestCase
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

    private function product(Restaurant $restaurant): Product
    {
        return Product::query()->create([
            'restaurant_id' => $restaurant->id,
            'category_id' => null,
            'name' => 'Pargo frito',
            'description' => 'Pescado fresco',
            'price' => 35000.0,
            'available' => true,
            'is_sold_out' => false,
            'stock' => null,
            'featured' => false,
            'prep_minutes' => 0,
            'sort_order' => 0,
        ]);
    }

    private function zone(Restaurant $restaurant): Zone
    {
        return Zone::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Centro',
            'delivery_fee' => 3000,
            'estimated_minutes' => 20,
            'active' => true,
        ]);
    }

    private function user(Restaurant $restaurant, string $role): User
    {
        return User::query()->create([
            'business_id' => $restaurant->business_id,
            'name' => ucfirst($role),
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('1234'),
            'role' => $role,
            'active' => true,
        ]);
    }

    private function actingAsWithPin(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    public function test_default_palette_is_injected_in_menu_and_delivery(): void
    {
        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);

        $this->get(route('public.menu', $restaurant->business->slug))
            ->assertOk()
            ->assertSee('data-theme="fuego_dorado"', false)
            ->assertSee('--bg-main:#0e0b09', false)
            ->assertSee('--bg-card:#1a1411', false)
            ->assertSee('--accent:#f6b73c', false);

        $this->get(route('order.flow.delivery.show', $restaurant->id))
            ->assertOk()
            ->assertSee('data-theme="fuego_dorado"', false)
            ->assertSee('--bg-main:#0e0b09', false)
            ->assertSee('--accent:#f6b73c', false);
    }

    public function test_owner_can_change_palette_and_public_views_reflect_it(): void
    {
        $restaurant = $this->restaurant();
        $this->product($restaurant);
        $this->zone($restaurant);
        $owner = $this->user($restaurant, User::ROLE_OWNER);

        $this->actingAsWithPin($owner)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.appearance.update'), ['theme_palette' => 'costa_selva'])
            ->assertRedirect(route('restaurant.more'))
            ->assertSessionHasNoErrors();

        $this->assertSame('costa_selva', $restaurant->fresh()->theme_palette);

        $this->get(route('public.menu', $restaurant->business->slug))
            ->assertOk()
            ->assertSee('data-theme="costa_selva"', false)
            ->assertSee('data-theme-mode="light"', false)
            ->assertSee('--bg-main:#f6efe2', false)
            ->assertSee('--accent:#1f6f55', false);

        $this->get(route('order.flow.delivery.show', $restaurant->id))
            ->assertOk()
            ->assertSee('data-theme="costa_selva"', false)
            ->assertSee('--bg-main:#f6efe2', false)
            ->assertSee('--accent:#1f6f55', false);

        $this->actingAsWithPin($owner)
            ->get(route('restaurant.more'))
            ->assertOk()
            ->assertSee('Apariencia del menú')
            ->assertSee('Fuego Dorado')
            ->assertSee('Costa &amp; Selva', false);
    }

    public function test_non_owner_cannot_change_palette(): void
    {
        $restaurant = $this->restaurant();
        $cashier = $this->user($restaurant, User::ROLE_CASHIER);

        $this->actingAsWithPin($cashier)
            ->put(route('restaurant.appearance.update'), ['theme_palette' => 'nocturno_esmeralda'])
            ->assertForbidden();

        $this->assertSame('fuego_dorado', $restaurant->fresh()->theme_palette);
    }

    public function test_invalid_palette_is_rejected_with_spanish_message(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);

        $this->actingAsWithPin($owner)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.appearance.update'), ['theme_palette' => 'color_roto'])
            ->assertSessionHasErrors('theme_palette');

        $this->assertSame('fuego_dorado', $restaurant->fresh()->theme_palette);
    }
}
