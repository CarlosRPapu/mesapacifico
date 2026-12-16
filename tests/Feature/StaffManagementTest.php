<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StaffManagementTest extends TestCase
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

    private function staff(Business $business, array $overrides = []): User
    {
        return User::query()->create(array_merge([
            'business_id' => $business->id,
            'name' => 'Cajero',
            'email' => 'staff-'.uniqid().'@example.com',
            'password' => 'OldPass123!',
            'pin_hash' => Hash::make('1111'),
            'role' => User::ROLE_CASHIER,
            'active' => true,
        ], $overrides));
    }

    private function actingAsOwner(User $owner): static
    {
        return $this->actingAs($owner)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    public function test_staff_list_shows_additional_users_with_actions(): void
    {
        [$business, , $owner] = $this->tenant();
        $this->staff($business, ['name' => 'María Caja', 'email' => 'maria@example.com']);

        $this->actingAsOwner($owner)
            ->get(route('restaurant.more'))
            ->assertOk()
            ->assertSee('María Caja')
            ->assertSee('maria@example.com')
            ->assertSee('Cajero (caja / pagos)')
            ->assertSee('PIN configurado')
            ->assertSee('Activo')
            ->assertSee('Acciones')
            ->assertSee('Editar usuario')
            ->assertSee('Eliminar usuario');
    }

    public function test_owner_can_edit_staff_member(): void
    {
        [$business, , $owner] = $this->tenant();
        $staff = $this->staff($business);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.staff.update', $staff), [
                'name' => 'María Actualizada',
                'email' => 'maria.actualizada@example.com',
                'role' => 'waiter',
                'pin' => '9876',
                'password' => 'NuevaPass123!',
            ])
            ->assertRedirect(route('restaurant.more'));

        $staff->refresh();

        $this->assertSame('María Actualizada', $staff->name);
        $this->assertSame('maria.actualizada@example.com', $staff->email);
        $this->assertSame('waiter', $staff->role);
        $this->assertTrue(Hash::check('9876', $staff->pin_hash));
        $this->assertTrue(Hash::check('NuevaPass123!', $staff->password));
    }

    public function test_edit_keeps_credentials_when_optional_fields_are_empty(): void
    {
        [$business, , $owner] = $this->tenant();
        $staff = $this->staff($business);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.staff.update', $staff), [
                'name' => 'Solo Nombre',
                'email' => $staff->email,
                'role' => 'kitchen',
            ])
            ->assertRedirect(route('restaurant.more'));

        $staff->refresh();

        $this->assertSame('Solo Nombre', $staff->name);
        $this->assertSame('kitchen', $staff->role);
        $this->assertTrue(Hash::check('1111', $staff->pin_hash));
        $this->assertTrue(Hash::check('OldPass123!', $staff->password));
    }

    public function test_edit_validates_email_uniqueness(): void
    {
        [$business, , $owner] = $this->tenant();
        $first = $this->staff($business, ['email' => 'first@example.com']);
        $second = $this->staff($business, ['email' => 'second@example.com']);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.staff.update', $first), [
                'name' => 'Primero',
                'email' => 'second@example.com',
                'role' => 'cashier',
            ])
            ->assertSessionHasErrors('email');

        $this->assertSame('first@example.com', $first->refresh()->email);
    }

    public function test_delete_requires_explicit_confirmation(): void
    {
        [$business, , $owner] = $this->tenant();
        $staff = $this->staff($business);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->delete(route('restaurant.staff.destroy', $staff))
            ->assertRedirect(route('restaurant.more'))
            ->assertSessionHasErrors('confirm');

        $this->assertDatabaseHas('users', ['id' => $staff->id]);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->delete(route('restaurant.staff.destroy', $staff), ['confirm' => 'BORRAR'])
            ->assertSessionHasErrors('confirm');

        $this->assertDatabaseHas('users', ['id' => $staff->id]);
    }

    public function test_owner_can_delete_staff_member_with_confirmation(): void
    {
        [$business, , $owner] = $this->tenant();
        $staff = $this->staff($business);

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->delete(route('restaurant.staff.destroy', $staff), ['confirm' => 'ELIMINAR'])
            ->assertRedirect(route('restaurant.more'));

        $this->assertDatabaseMissing('users', ['id' => $staff->id]);
    }

    public function test_owner_account_cannot_be_deleted_or_edited(): void
    {
        [, , $owner] = $this->tenant();

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->delete(route('restaurant.staff.destroy', $owner), ['confirm' => 'ELIMINAR'])
            ->assertForbidden();

        $this->actingAsOwner($owner)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.staff.update', $owner), [
                'name' => 'Intento',
                'email' => $owner->email,
                'role' => 'cashier',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $owner->id, 'role' => User::ROLE_OWNER]);
    }

    public function test_cannot_manage_users_from_another_business(): void
    {
        [, , $ownerA] = $this->tenant();
        [$businessB] = $this->tenant();
        $foreignStaff = $this->staff($businessB, ['name' => 'Ajeno']);

        $this->actingAsOwner($ownerA)
            ->from(route('restaurant.more'))
            ->put(route('restaurant.staff.update', $foreignStaff), [
                'name' => 'Hackeado',
                'email' => 'hack@example.com',
                'role' => 'cashier',
            ])
            ->assertNotFound();

        $this->actingAsOwner($ownerA)
            ->from(route('restaurant.more'))
            ->delete(route('restaurant.staff.destroy', $foreignStaff), ['confirm' => 'ELIMINAR'])
            ->assertNotFound();

        $foreignStaff->refresh();

        $this->assertSame('Ajeno', $foreignStaff->name);
        $this->assertDatabaseHas('users', ['id' => $foreignStaff->id]);
    }

    public function test_non_owner_cannot_manage_staff(): void
    {
        [$business, , $owner] = $this->tenant();
        $cashier = $this->staff($business, ['role' => User::ROLE_CASHIER]);
        $target = $this->staff($business, ['email' => 'target@example.com']);

        $this->actingAs($cashier)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ])->put(route('restaurant.staff.update', $target), [
            'name' => 'No permitido',
            'email' => $target->email,
            'role' => 'cashier',
        ])->assertForbidden();

        $this->actingAs($cashier)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ])->delete(route('restaurant.staff.destroy', $target), ['confirm' => 'ELIMINAR'])
            ->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $target->id]);
        $this->assertDatabaseHas('users', ['id' => $owner->id]);
    }
}
