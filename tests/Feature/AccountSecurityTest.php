<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Plan;
use App\Models\Restaurant;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = User::ROLE_OWNER, array $attributes = []): User
    {
        return User::query()->create(array_merge([
            'name' => 'Usuario '.$role,
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'ClaveActual123!',
            'pin_hash' => Hash::make('1234'),
            'role' => $role,
            'active' => true,
        ], $attributes));
    }

    private function tenantWithOwner(): array
    {
        $this->seed(PlanSeeder::class);

        $business = Business::query()->create([
            'name' => 'Negocio Cuenta',
            'slug' => 'negocio-cuenta-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ]);

        Restaurant::query()->create([
            'business_id' => $business->id,
            'status' => 'open',
            'plan_id' => Plan::where('slug', 'normal')->firstOrFail()->id,
            'billing_cycle' => 'monthly',
            'expires_at' => today()->addDays(30),
            'service_status' => 'active',
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'grace_days' => 0,
        ]);

        $owner = $this->user(User::ROLE_OWNER, [
            'business_id' => $business->id,
            'email' => 'owner-'.uniqid().'@example.com',
        ]);

        return [$business, $owner];
    }

    public function test_superadmin_can_change_email_and_password_and_login_again(): void
    {
        $root = $this->user(User::ROLE_SUPERADMIN, ['email' => 'root-'.uniqid().'@example.com']);

        $this->actingAs($root)
            ->get(route('account.edit'))
            ->assertOk()
            ->assertSee('Mi cuenta')
            ->assertSee('Cambiar correo')
            ->assertSee('Cambiar contraseña');

        $this->actingAs($root)
            ->put(route('account.email.update'), [
                'email' => 'admin.real@example.com',
                'current_password' => 'ClaveActual123!',
            ])
            ->assertRedirect();

        $root->refresh();
        $this->assertSame('admin.real@example.com', $root->email);

        $this->actingAs($root)
            ->put(route('account.password.update'), [
                'current_password' => 'ClaveActual123!',
                'password' => 'NuevaClave456!',
                'password_confirmation' => 'NuevaClave456!',
            ])
            ->assertRedirect();

        $root->refresh();
        $this->assertTrue(Hash::check('NuevaClave456!', $root->password));

        Auth::logout();

        $this->post(route('login.store'), [
            'email' => 'admin.real@example.com',
            'password' => 'NuevaClave456!',
        ])->assertRedirect(route('admin.dashboard'));
    }

    public function test_owner_and_staff_can_change_their_own_email_and_password(): void
    {
        [$business, $owner] = $this->tenantWithOwner();

        $this->actingAs($owner)
            ->get(route('account.edit'))
            ->assertOk()
            ->assertSee('Cambiar correo')
            ->assertSee('Cambiar contraseña');

        $this->actingAs($owner)
            ->put(route('account.email.update'), [
                'email' => 'dueno.real@example.com',
                'current_password' => 'ClaveActual123!',
            ])
            ->assertRedirect();
        $this->assertSame('dueno.real@example.com', $owner->refresh()->email);

        $cashier = $this->user(User::ROLE_CASHIER, ['business_id' => $business->id]);

        $this->actingAs($cashier)
            ->get(route('account.edit'))
            ->assertOk()
            ->assertSee('Cambiar correo')
            ->assertSee('Cambiar contraseña');

        $this->actingAs($cashier)
            ->put(route('account.email.update'), [
                'email' => 'caja.real@example.com',
                'current_password' => 'ClaveActual123!',
            ])
            ->assertRedirect();
        $this->assertSame('caja.real@example.com', $cashier->refresh()->email);

        $this->actingAs($cashier)
            ->put(route('account.password.update'), [
                'current_password' => 'ClaveActual123!',
                'password' => 'CajaNueva456!',
                'password_confirmation' => 'CajaNueva456!',
            ])
            ->assertRedirect();
        $this->assertTrue(Hash::check('CajaNueva456!', $cashier->refresh()->password));
    }

    public function test_current_password_and_unique_email_are_validated(): void
    {
        $owner = $this->user(User::ROLE_OWNER);
        $other = $this->user(User::ROLE_OWNER);

        $this->actingAs($owner)
            ->from(route('account.edit'))
            ->put(route('account.email.update'), [
                'email' => $other->email,
                'current_password' => 'ClaveActual123!',
            ])
            ->assertSessionHasErrors('email');

        $this->actingAs($owner)
            ->from(route('account.edit'))
            ->put(route('account.email.update'), [
                'email' => 'nuevo@example.com',
                'current_password' => 'incorrecta',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertNotSame('nuevo@example.com', $owner->refresh()->email);

        $this->actingAs($owner)
            ->from(route('account.edit'))
            ->put(route('account.password.update'), [
                'current_password' => 'incorrecta',
                'password' => 'OtraClave123!',
                'password_confirmation' => 'OtraClave123!',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('ClaveActual123!', $owner->refresh()->password));
    }

    public function test_forgot_password_sends_reset_link_to_account_email(): void
    {
        Notification::fake();

        $user = $this->user(User::ROLE_OWNER, ['email' => 'recupera@example.com']);

        $this->get(route('login'))
            ->assertOk()
            ->assertSee(route('password.request'), false);

        $this->get(route('password.request'))
            ->assertOk()
            ->assertSee('Recuperar contraseña');

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertRedirect()
            ->assertSessionHas('status');

        Notification::assertSentTo($user, ResetPasswordNotification::class, function (ResetPasswordNotification $notification) use ($user) {
            $mail = $notification->toMail($user);

            return str_contains((string) $mail->actionUrl, '/reset-password/'.$notification->token)
                && str_contains((string) $mail->actionUrl, urlencode($user->email));
        });

        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        $user = $this->user(User::ROLE_OWNER, ['email' => 'reset@example.com']);
        $token = Password::broker()->createToken($user);

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertOk()
            ->assertSee('Restablece tu contraseña')
            ->assertSee($user->email);

        $this->post(route('password.store'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'Reseteada123!',
            'password_confirmation' => 'Reseteada123!',
        ])->assertRedirect(route('login'));

        $user->refresh();

        $this->assertTrue(Hash::check('Reseteada123!', $user->password));
        $this->assertFalse(Hash::check('ClaveActual123!', $user->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_reset_rejects_invalid_token_and_keeps_password(): void
    {
        $user = $this->user(User::ROLE_OWNER, ['email' => 'invalido@example.com']);

        $this->from(route('password.reset', ['token' => 'invalido', 'email' => $user->email]))
            ->post(route('password.store'), [
                'token' => 'invalido',
                'email' => $user->email,
                'password' => 'NoAplica123!',
                'password_confirmation' => 'NoAplica123!',
            ])
            ->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('ClaveActual123!', $user->refresh()->password));
    }
}
