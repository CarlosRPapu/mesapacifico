<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Plan;
use App\Models\PlanRequest;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PlanSelectionOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private function seedPlans(): void
    {
        $this->seed(PlanSeeder::class);
    }

    private function ownerWithRestaurant(string $planSlug = 'normal', bool $pinVerified = true): User
    {
        $this->seedPlans();

        $business = Business::query()->create([
            'name' => 'Costa Rica Resto',
            'slug' => 'costa-rica-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ]);

        $plan = Plan::where('slug', $planSlug)->firstOrFail();

        Restaurant::query()->create([
            'business_id' => $business->id,
            'status' => 'open',
            'plan_id' => $plan->id,
            'billing_cycle' => $planSlug === 'pilot' ? 'pilot' : 'monthly',
            'expires_at' => today()->addDays(30),
            'service_status' => $planSlug === 'pilot' ? 'pilot' : 'active',
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'grace_days' => 0,
        ]);

        $owner = User::query()->create([
            'business_id' => $business->id,
            'name' => 'Dueño Costa',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => Hash::make('Secreta123!'),
            'pin_hash' => Hash::make('1234'),
            'role' => User::ROLE_OWNER,
            'active' => true,
        ]);

        return $pinVerified
            ? tap($owner, fn (User $user) => $this->actingAs($user)->withSession([
                'pin_verified' => true,
                'pin_verified_at' => now()->timestamp,
            ]))
            : $owner;
    }

    public function test_plan_config_is_the_exact_single_source_of_truth(): void
    {
        $expected = [
            'piloto' => ['price_cop' => 0, 'trial_days' => 15, 'max_users' => 3, 'max_branches' => 1, 'max_whatsapp_instances' => 1, 'whatsapp_ai_bot' => true, 'payment_proof_alerts' => true],
            'normal' => ['price_cop' => 25000, 'trial_days' => 0, 'max_users' => 2, 'max_branches' => 1, 'max_whatsapp_instances' => 0, 'whatsapp_ai_bot' => false, 'payment_proof_alerts' => false],
            'ia' => ['price_cop' => 45000, 'trial_days' => 0, 'max_users' => 5, 'max_branches' => 1, 'max_whatsapp_instances' => 1, 'whatsapp_ai_bot' => true, 'payment_proof_alerts' => true],
            'full' => ['price_cop' => 75000, 'trial_days' => 0, 'max_users' => null, 'max_branches' => null, 'max_whatsapp_instances' => null, 'whatsapp_ai_bot' => true, 'payment_proof_alerts' => true],
        ];

        foreach ($expected as $slug => $values) {
            $plan = config('mesa_pacifico_plans.plans.'.$slug);

            $this->assertIsArray($plan);

            foreach ($values as $key => $value) {
                $this->assertSame($value, $plan[$key], $slug.'.'.$key);
                $this->assertSame($value, config('mesa_pacifico_plans.'.$slug.'.'.$key), 'top-level '.$slug.'.'.$key);
            }
        }
    }

    public function test_guest_plan_buttons_go_to_request_flow_and_trial_banner_has_its_route(): void
    {
        $this->seedPlans();

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee(route('planes.solicitar', ['plan' => 'normal']), false);
        $response->assertSee(route('planes.solicitar', ['plan' => 'ia']), false);
        $response->assertSee(route('planes.solicitar', ['plan' => 'full']), false);
        $response->assertSee(route('planes.prueba'), false);
        $response->assertSee('/prueba-gratis', false);
    }

    public function test_free_trial_route_redirects_to_pilot_request(): void
    {
        $this->get('/prueba-gratis')
            ->assertRedirect(route('planes.solicitar', ['plan' => 'piloto', 'trial' => 1]));
    }

    public function test_request_page_shows_plan_summary_for_guests(): void
    {
        $this->seedPlans();

        $response = $this->get('/solicitar?plan=ia');

        $response->assertOk();
        $response->assertSee('Plan IA');
        $response->assertSee('45.000');
        $response->assertSee('Asistente de WhatsApp con IA');
        $response->assertSee('Hasta 5 usuarios');
        $response->assertSee('Mensual');
        $response->assertSee('Trimestral');
        $response->assertSee('Semestral');
        $response->assertSee('121.500');
        $response->assertSee('216.000');
    }

    public function test_request_page_accepts_billing_cycle_query(): void
    {
        $this->seedPlans();

        $response = $this->get('/solicitar?plan=ia&ciclo=quarterly');

        $response->assertOk();
        $response->assertSee('121.500');
        $response->assertSee('COP / trimestre');
    }

    public function test_request_page_does_not_offer_cycles_for_free_trial(): void
    {
        $this->seedPlans();

        $response = $this->get('/solicitar?plan=piloto&trial=1');

        $response->assertOk();
        $response->assertSee('Gratis');
        $response->assertDontSee('name="billing_cycle"', false);
    }

    public function test_guest_can_request_quarterly_billing_cycle(): void
    {
        $this->seedPlans();

        $response = $this->post('/solicitar', [
            'plan_slug' => 'ia',
            'billing_cycle' => 'quarterly',
            'restaurant_name' => 'Sabor Trimestral',
            'owner_name' => 'Ana Dueña',
            'phone' => '3001234567',
            'city' => 'Tumaco',
        ]);

        $planRequest = PlanRequest::query()->firstOrFail();

        $this->assertSame('ia', $planRequest->plan_slug);
        $this->assertSame('quarterly', $planRequest->billing_cycle);

        $response->assertRedirect();
        $follow = $this->get($response->headers->get('Location'));
        $follow->assertOk();
        $follow->assertSee('Trimestral');
        $follow->assertSee('121.500');
        $follow->assertSee('https://wa.me/', false);
    }

    public function test_store_defaults_to_monthly_when_cycle_is_missing(): void
    {
        $this->seedPlans();

        $this->post('/solicitar', [
            'plan_slug' => 'normal',
            'restaurant_name' => 'Casa Mensual',
            'owner_name' => 'Luis',
            'phone' => '3009998877',
        ])->assertRedirect();

        $planRequest = PlanRequest::query()->firstOrFail();
        $this->assertSame('monthly', $planRequest->billing_cycle);
    }

    public function test_guest_can_submit_plan_request_and_gets_whatsapp_link(): void
    {
        $this->seedPlans();

        $response = $this->post('/solicitar', [
            'plan_slug' => 'ia',
            'restaurant_name' => 'Sabor Pacífico',
            'owner_name' => 'Ana Dueña',
            'phone' => '3001234567',
            'city' => 'Tumaco',
            'notes' => 'Quiero migrar mi carta',
        ]);

        $planRequest = PlanRequest::query()->firstOrFail();

        $this->assertSame('ia', $planRequest->plan_slug);
        $this->assertSame('pending', $planRequest->status);
        $this->assertNull($planRequest->trial_ends_at);
        $this->assertSame('Sabor Pacífico', $planRequest->restaurant_name);
        $this->assertSame('Ana Dueña', $planRequest->owner_name);
        $this->assertSame('3001234567', $planRequest->phone);
        $this->assertSame('Tumaco', $planRequest->city);
        $this->assertSame('Quiero migrar mi carta', $planRequest->notes);

        $response->assertRedirect();
        $follow = $this->get($response->headers->get('Location'));
        $follow->assertOk();
        $follow->assertSee('https://wa.me/', false);
        $follow->assertSee($planRequest->folio());
        $follow->assertSee('Plan IA');
        $follow->assertSee('45.000');
    }

    public function test_trial_request_sets_trial_end_date(): void
    {
        $this->seedPlans();

        $this->post('/solicitar', [
            'plan_slug' => 'piloto',
            'trial' => 1,
            'restaurant_name' => 'Casa Piloto',
            'owner_name' => 'Luis',
            'phone' => '3009998877',
            'city' => 'Cali',
        ])->assertRedirect();

        $planRequest = PlanRequest::query()->firstOrFail();

        $this->assertSame('piloto', $planRequest->plan_slug);
        $this->assertNotNull($planRequest->trial_ends_at);
        $this->assertSame(now()->addDays(15)->toDateString(), $planRequest->trial_ends_at->toDateString());
    }

    public function test_authenticated_owner_is_redirected_to_panel_plan_view(): void
    {
        $owner = $this->ownerWithRestaurant('normal');

        $this->actingAs($owner)
            ->get('/solicitar?plan=ia')
            ->assertRedirect(route('restaurant.plan', ['plan' => 'ia']));

        $this->get(route('restaurant.plan'))
            ->assertOk()
            ->assertSee('Mi plan')
            ->assertSee('Plan Normal');
    }

    public function test_panel_plan_view_allows_choosing_billing_cycle(): void
    {
        $owner = $this->ownerWithRestaurant('normal');

        $this->actingAs($owner)
            ->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->get(route('restaurant.plan', ['plan' => 'ia', 'ciclo' => 'quarterly']))
            ->assertOk()
            ->assertSee('Ciclo de facturación')
            ->assertSee('Trimestral')
            ->assertSee('121.500')
            ->assertSee('Semestral')
            ->assertSee('216.000');
    }

    public function test_request_page_rejects_unknown_plan(): void
    {
        $this->get('/solicitar?plan=inventado')->assertNotFound();
    }

    private function root(): User
    {
        return User::query()->create([
            'name' => 'Root',
            'email' => 'root-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'role' => User::ROLE_SUPERADMIN,
            'active' => true,
        ]);
    }

    public function test_pilot_page_offers_both_request_and_self_service_account(): void
    {
        $this->seedPlans();

        $this->get('/solicitar?plan=piloto&trial=1')
            ->assertOk()
            ->assertSee('Crear mi cuenta piloto ahora')
            ->assertSee('name="create_account"', false)
            ->assertSee('name="email"', false)
            ->assertSee('name="password"', false)
            ->assertSee('name="pin"', false);
    }

    public function test_pilot_can_create_own_account_and_request_reaches_root_panel(): void
    {
        $this->seedPlans();

        $response = $this->post('/solicitar', [
            'plan_slug' => 'piloto',
            'trial' => 1,
            'create_account' => 1,
            'restaurant_name' => 'Burger Pacífico',
            'owner_name' => 'José Pérez',
            'phone' => '+573153403148',
            'city' => 'Tumaco',
            'email' => 'jose@example.com',
            'password' => 'Secreta123!',
            'pin' => '2468',
        ]);

        $planRequest = PlanRequest::query()->firstOrFail();
        $owner = User::query()->where('email', 'jose@example.com')->firstOrFail();
        $restaurant = $owner->business->restaurant;

        $this->assertSame(User::ROLE_OWNER, $owner->role);
        $this->assertSame('Burger Pacífico', $owner->business->name);
        $this->assertSame('pilot', $restaurant->plan->slug);
        $this->assertSame('pilot', $restaurant->service_status);
        $this->assertSame(today()->addDays(15)->toDateString(), $restaurant->expires_at->toDateString());
        $this->assertNotNull($restaurant->trial_ends_at);
        $this->assertTrue(Hash::check('Secreta123!', $owner->password));
        $this->assertTrue($owner->verifyPin('2468'));

        $this->assertSame('piloto', $planRequest->plan_slug);
        $this->assertSame('jose@example.com', $planRequest->email);
        $this->assertTrue($planRequest->accountCreated());
        $this->assertSame($owner->business_id, $planRequest->business_id);
        $this->assertSame($restaurant->id, $planRequest->restaurant_id);
        $this->assertNotNull($planRequest->provisioned_at);

        $response->assertRedirect();
        $follow = $this->get($response->headers->get('Location'));
        $follow->assertOk();
        $follow->assertSee('Cuenta piloto creada');
        $follow->assertSee($planRequest->folio());
        $follow->assertSee(route('login'), false);
        $follow->assertSee('https://wa.me/', false);

        $root = $this->root();

        $this->actingAs($root)
            ->get(route('admin.plan_requests.index'))
            ->assertOk()
            ->assertSee('Solicitudes de planes')
            ->assertSee($planRequest->folio())
            ->assertSee('Burger Pacífico')
            ->assertSee('Cuenta piloto creada')
            ->assertSee('Contactar por WhatsApp')
            ->assertSee('https://wa.me/573153403148', false);
    }

    public function test_root_panel_lists_requests_and_contacts_business_by_whatsapp(): void
    {
        $this->seedPlans();

        $this->post('/solicitar', [
            'plan_slug' => 'ia',
            'restaurant_name' => 'Sabor Pacífico',
            'owner_name' => 'Ana Dueña',
            'phone' => '3001234567',
            'city' => 'Tumaco',
            'notes' => 'Quiero migrar mi carta',
        ])->assertRedirect();

        $planRequest = PlanRequest::query()->firstOrFail();
        $root = $this->root();

        $response = $this->actingAs($root)->get(route('admin.plan_requests.index'));

        $response->assertOk();
        $response->assertSee($planRequest->folio());
        $response->assertSee('Sabor Pacífico');
        $response->assertSee('Ana Dueña');
        $response->assertSee('3001234567');
        $response->assertSee('Contactar por WhatsApp');
        $response->assertSee('https://wa.me/573001234567', false);

        $this->actingAs($root)
            ->patch(route('admin.plan_requests.update', $planRequest), ['status' => 'contacted'])
            ->assertRedirect();

        $this->assertSame('contacted', $planRequest->refresh()->status);

        $owner = $this->ownerWithRestaurant('normal');

        $this->actingAs($owner)
            ->get(route('admin.plan_requests.index'))
            ->assertForbidden();
    }
}
