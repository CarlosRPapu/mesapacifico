<?php

namespace Tests\Feature;

use App\Models\RestaurantTable;
use App\Models\User;
use App\Services\WhatsAppNotificationService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Mockery;
use Tests\TestCase;

class MoreTablesRenderTest extends TestCase
{
    use RefreshDatabase;

    public function test_more_tables_shows_public_links_and_delivery_scoped_per_restaurant(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'restaurante@demo.test')->firstOrFail();
        $restaurant = $user->business->restaurant;
        $table = $restaurant->tables()->where('active', true)->firstOrFail();
        $smartLink = $table->smartLink()->firstOrFail();

        $this->actingAs($user)->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->get(route('restaurant.more'))
            ->assertOk()
            ->assertDontSee(route('order.flow.dine_in.show', $table->token), false)
            ->assertSee(route('smart.open', $smartLink->code), false)
            ->assertSee(route('smart.qr', $smartLink->code), false)
            ->assertSee(route('order.flow.delivery.show', $restaurant->id))
            ->assertSee('Copiar link')
            ->assertSee('Domicilio')
            ->assertSee($table->name);

        $this->assertSame($restaurant->id, $table->restaurant_id);
    }

    public function test_more_page_renders_push_controls_and_functional_support_panel(): void
    {
        config([
            'services.whatsapp.sales_whatsapp' => '573001234567',
            'webpush.vapid.public_key' => 'test-public-key',
            'webpush.vapid.private_key' => 'test-private-key',
        ]);

        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'restaurante@demo.test')->firstOrFail();

        $this->actingAs($user)->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->get(route('restaurant.more'))
            ->assertOk()
            ->assertSee('Notificaciones push')
            ->assertSee('<details class="card push-card"', false)
            ->assertSee('id="pushCardTitle"', false)
            ->assertSee('Activar notificaciones')
            ->assertSee('data-push-enable', false)
            ->assertSee('Enviar prueba')
            ->assertSee('data-support-open', false)
            ->assertSee('id="supportDialog"', false)
            ->assertSee('Guía rápida')
            ->assertSee('https://wa.me/573001234567?text=', false);
    }

    public function test_owner_can_save_evolution_configuration_and_api_key_is_encrypted(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'restaurante@demo.test')->firstOrFail();
        $restaurant = $user->business->restaurant;

        $this->actingAs($user)->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->put(route('restaurant.whatsapp.update'), [
                'whatsapp_provider' => 'evolution',
                'base_url' => 'https://evolution.example',
                'instance' => 'resto-1',
                'api_key' => 'super-secret',
                'payment_alias' => 'resto.alias',
                'payment_cbu' => '0000003100012345678901',
                'account_holder' => 'Resto',
                'bank_name' => 'Banco',
            ])
            ->assertRedirect();

        $restaurant->refresh();

        $this->assertSame('evolution', $restaurant->whatsapp_provider);
        $this->assertSame('https://evolution.example', $restaurant->whatsapp_config['base_url']);
        $this->assertSame('resto-1', $restaurant->whatsapp_config['instance']);
        $this->assertNotSame('super-secret', $restaurant->whatsapp_config['api_key']);
        $this->assertSame('super-secret', Crypt::decryptString($restaurant->whatsapp_config['api_key']));
        $this->assertSame('resto.alias', $restaurant->whatsapp_config['payment_alias']);
    }

    public function test_owner_can_send_a_whatsapp_test_message(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'restaurante@demo.test')->firstOrFail();
        $restaurant = $user->business->restaurant;
        $restaurant->update(['whatsapp' => '+5491100000000']);

        $wa = Mockery::mock(WhatsAppNotificationService::class);
        $wa->shouldReceive('send')->once()->withArgs(function ($sentRestaurant, $to, $message) use ($restaurant) {
            return $sentRestaurant->id === $restaurant->id
                && $to === '+5491100000000'
                && str_contains($message, 'conexión');
        })->andReturn(['success' => true, 'driver' => 'evolution']);
        $this->app->instance(WhatsAppNotificationService::class, $wa);

        $this->actingAs($user)->withSession(['pin_verified' => true, 'pin_verified_at' => now()->timestamp])
            ->post(route('restaurant.whatsapp.test'), ['to' => '+5491100000000'])
            ->assertRedirect()
            ->assertSessionHas('ok');
    }
}
