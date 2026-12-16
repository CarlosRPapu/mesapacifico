<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_menu_can_be_opened(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->get('/menu/el-pacifico')->assertOk()->assertSee('El Pacífico');
    }

    public function test_table_smart_link_sets_context_and_opens_menu(): void
    {
        $this->seed(DatabaseSeeder::class);
        $business = Business::where('slug', 'el-pacifico')->firstOrFail();
        $link = $business->smartLinks()->where('type', 'menu')->firstOrFail();

        $this->get('/l/'.$link->code.'?via=nfc')
            ->assertRedirect('/menu/el-pacifico');

        $this->assertDatabaseHas('visits', ['smart_link_id' => $link->id, 'source' => 'nfc']);
    }

    public function test_restaurant_owner_can_login(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'restaurante@demo.test')->firstOrFail();
        $this->assertNotNull($user->pin_hash);

        $this->post('/login', ['email' => 'restaurante@demo.test', 'password' => 'Demo12345!'])
            ->assertRedirect('/pin');
    }
}
