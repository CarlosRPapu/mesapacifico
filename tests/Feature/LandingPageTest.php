<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LandingPageTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, array $attributes = []): User
    {
        return User::query()->create(array_merge([
            'name' => 'Usuario '.$role,
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'role' => $role,
            'active' => true,
        ], $attributes));
    }

    public function test_root_renders_public_landing_for_guests(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('Mesa Pacífico');
        $response->assertSee('Funciones');
        $response->assertSee('Planes');
        $response->assertSee('Cómo funciona');
        $response->assertSee('Preguntas frecuentes');
        $response->assertSee('Iniciar sesión');
        $response->assertSee(route('login'), false);
        $response->assertDontSee('Ir a mi panel');
    }

    public function test_landing_shows_featured_plans_from_database_with_popular_highlight(): void
    {
        $this->seed(PlanSeeder::class);

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('Plan Normal');
        $response->assertSee('Plan IA');
        $response->assertSee('Plan Full');
        $response->assertSee('Más popular');
        $response->assertSee('25.000');
        $response->assertSee('45.000');
        $response->assertSee('75.000');

        Plan::where('slug', 'ia')->update(['monthly_price' => 52000]);

        $this->get('/')->assertOk()->assertSee('52.000');
    }

    public function test_landing_uses_fallback_plans_when_catalog_is_empty(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('Plan IA');
        $response->assertSee('Más popular');
    }

    public function test_inactive_database_plan_is_not_offered(): void
    {
        $this->seed(PlanSeeder::class);
        Plan::where('slug', 'full')->update(['active' => false]);

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('Plan IA');
        $response->assertDontSee('Plan Full');
    }

    public function test_authenticated_owner_sees_panel_link_and_keeps_landing(): void
    {
        $owner = $this->user(User::ROLE_OWNER);

        $response = $this->actingAs($owner)->get('/');

        $response->assertOk();
        $response->assertSee('Ir a mi panel');
        $response->assertSee(route('pin.show'), false);
        $response->assertDontSee('Iniciar sesión');
    }

    public function test_authenticated_owner_with_verified_pin_goes_to_dashboard(): void
    {
        $owner = $this->user(User::ROLE_OWNER);

        $response = $this->actingAs($owner)
            ->withSession(['pin_verified' => true])
            ->get('/');

        $response->assertOk();
        $response->assertSee('Ir a mi panel');
        $response->assertSee(route('restaurant.dashboard'), false);
    }

    public function test_superadmin_sees_admin_panel_link(): void
    {
        $root = $this->user(User::ROLE_SUPERADMIN);

        $response = $this->actingAs($root)->get('/');

        $response->assertOk();
        $response->assertSee('Ir a mi panel');
        $response->assertSee(route('admin.dashboard'), false);
    }
}
