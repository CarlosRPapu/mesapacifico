<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SpanishValidationMessagesTest extends TestCase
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

    /**
     * @return array{0: Business, 1: Restaurant, 2: User}
     */
    private function tenant(): array
    {
        $business = Business::query()->create([
            'name' => 'Negocio '.uniqid(),
            'slug' => 'negocio-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ]);

        $restaurant = Restaurant::query()->create([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
        ]);

        $owner = User::query()->create([
            'business_id' => $business->id,
            'name' => 'Dueño',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('1234'),
            'role' => User::ROLE_OWNER,
            'active' => true,
        ]);

        return [$business, $restaurant, $owner];
    }

    private function actingAsOwner(User $owner): static
    {
        return $this->actingAs($owner)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    private function assertSpanishAndActionable(): void
    {
        $errors = session('errors');

        $this->assertNotNull($errors, 'Se esperaban errores de validación en la sesión.');

        $messages = collect($errors->all())->flatten();

        $this->assertNotEmpty($messages, 'Se esperaba al menos un mensaje de validación.');

        foreach ($messages as $message) {
            $this->assertStringNotContainsString('validation.', $message, 'El mensaje no debe mostrar la clave cruda de validación.');
            $this->assertStringNotContainsString('The ', $message);
            $this->assertStringNotContainsString('must be', $message);
            $this->assertStringNotContainsString('is required', $message);
        }
    }

    private function firstMessage(string $field): string
    {
        $messages = session('errors')->get($field);

        return (string) (collect($messages)->first() ?? '');
    }

    public function test_root_business_validation_messages_are_in_spanish(): void
    {
        $response = $this->actingAs($this->root())
            ->from(route('admin.businesses.create'))
            ->post(route('admin.business.store'), []);

        $response->assertSessionHasErrors(['name', 'email', 'password', 'pin']);

        $this->assertSpanishAndActionable();
        $this->assertStringContainsString('obligatorio', $this->firstMessage('name'));
    }

    public function test_staff_validation_messages_are_in_spanish_and_precise(): void
    {
        [, , $owner] = $this->tenant();

        $response = $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->post(route('restaurant.staff.store'), [
                'name' => '',
                'email' => 'esto-no-es-un-correo',
                'role' => 'cashier',
                'password' => '123',
                'pin' => '12',
            ]);

        $response->assertSessionHasErrors(['name', 'email', 'password', 'pin']);

        $this->assertSpanishAndActionable();
        $this->assertStringContainsString('formato válido', $this->firstMessage('email'));
        $this->assertStringContainsString('al menos 8', $this->firstMessage('password'));
        $this->assertStringContainsString('4 dígitos', $this->firstMessage('pin'));
    }

    public function test_profile_validation_messages_are_in_spanish_and_point_to_the_field(): void
    {
        [, , $owner] = $this->tenant();

        $response = $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.profile.update'), [
                'name' => '',
                'status' => 'open',
                'maps_url' => 'no-es-una-url',
            ]);

        $response->assertSessionHasErrors(['name', 'maps_url']);

        $this->assertSpanishAndActionable();
        $this->assertStringContainsString('obligatorio', $this->firstMessage('name'));
        $this->assertStringContainsString('URL válida', $this->firstMessage('maps_url'));
    }

    public function test_configuration_validation_messages_are_in_spanish(): void
    {
        [, , $owner] = $this->tenant();

        $response = $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.whatsapp.update'), [
                'whatsapp_provider' => 'invalido',
                'base_url' => 'no-es-url',
                'cash_start_time' => '25:99',
                'timezone' => 'No/Existe',
            ]);

        $response->assertSessionHasErrors(['whatsapp_provider', 'base_url', 'cash_start_time', 'timezone']);

        $this->assertSpanishAndActionable();
        $this->assertStringContainsString('URL', $this->firstMessage('base_url'));
        $this->assertStringContainsString('zona horaria', $this->firstMessage('timezone'));
    }

    public function test_plan_validation_messages_are_in_spanish(): void
    {
        $this->seed(\Database\Seeders\PlanSeeder::class);
        $plan = \App\Models\Plan::query()->firstOrFail();

        $response = $this->actingAs($this->root())
            ->from(route('admin.plans.index'))
            ->put(route('admin.plans.update', $plan), [
                'form_id' => 'plan-'.$plan->id,
                'monthly_price' => 'no-es-numero',
                'quarterly_discount' => 150,
                'semiannual_discount' => -1,
            ]);

        $response->assertSessionHasErrors(['monthly_price', 'quarterly_discount', 'semiannual_discount']);

        $this->assertSpanishAndActionable();
        $this->assertStringContainsString('número', $this->firstMessage('monthly_price'));
        $this->assertStringContainsString('entre 0 y 100', $this->firstMessage('quarterly_discount'));

        $this->get(route('admin.plans.index'))
            ->assertOk()
            ->assertSee('debe ser un número')
            ->assertSee('entre 0 y 100');
    }

    public function test_login_validation_messages_are_in_spanish(): void
    {
        $response = $this->from(route('login'))->post(route('login.store'), [
            'email' => 'sin-arroba',
            'password' => '',
        ]);

        $response->assertSessionHasErrors(['email', 'password']);

        $this->assertSpanishAndActionable();
        $this->assertStringContainsString('formato válido', $this->firstMessage('email'));
        $this->assertStringContainsString('obligatoria', $this->firstMessage('password'));
    }
}
