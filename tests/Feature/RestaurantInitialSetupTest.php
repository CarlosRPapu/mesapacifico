<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Plan;
use App\Models\Restaurant;
use App\Models\SmartLink;
use App\Models\User;
use App\Models\Zone;
use App\Services\PaymentMethodsService;
use App\Services\RestaurantSetupService;
use App\Services\TenantProvisioningService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class RestaurantInitialSetupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PlanSeeder::class);

        config([
            'services.whatsapp.auto_notify' => false,
            'services.whatsapp.payment_alerts' => false,
            'services.whatsapp.evolution.base_url' => 'https://evo.test',
            'services.whatsapp.evolution.api_key' => 'secret-evolution',
        ]);

        Http::fake([
            'https://evo.test/*' => Http::response(['ok' => true], 200),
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

    public function test_admin_creation_seeds_tables_schedule_zone_and_payment_methods(): void
    {
        $root = $this->root();

        $this->actingAs($root)
            ->from(route('admin.tenants.index'))
            ->post(route('admin.tenants.store'), [
                'restaurant_name' => 'Sabor Demo',
                'owner_name' => 'Ana Dueña',
                'owner_email' => 'ana-demo@example.com',
                'owner_password' => 'Secreta123!',
                'owner_phone' => '3001234567',
                'plan_slug' => 'normal',
                'cycle' => 'monthly',
                'pin' => '1357',
            ])
            ->assertRedirect(route('admin.tenants.index'));

        $business = Business::where('name', 'Sabor Demo')->firstOrFail();
        $restaurant = Restaurant::where('business_id', $business->id)->firstOrFail();

        $this->assertSame(6, $restaurant->tables()->count());
        $this->assertSame(6, SmartLink::where('restaurant_id', $restaurant->id)->where('type', 'menu')->count());

        foreach (range(1, 6) as $i) {
            $table = $restaurant->tables()->where('name', 'Mesa '.$i)->first();

            $this->assertNotNull($table, 'Falta la Mesa '.$i);
            $this->assertTrue($table->active);
            $this->assertNotEmpty($table->code);
            $this->assertTrue(Str::isUuid($table->token), 'El token NFC de la Mesa '.$i.' no es un UUID válido.');

            $link = $table->smartLink;
            $this->assertNotNull($link, 'La Mesa '.$i.' no tiene enlace NFC/QR.');
            $this->assertSame('menu', $link->type);
            $this->assertSame($restaurant->id, $link->restaurant_id);
        }

        $this->assertSame(1, $restaurant->zones()->count());
        $zone = $restaurant->zones()->first();
        $this->assertInstanceOf(Zone::class, $zone);
        $this->assertSame(RestaurantSetupService::DEFAULT_ZONE_NAME, $zone->name);
        $this->assertTrue($zone->active);

        $hours = $restaurant->openingHours();
        $this->assertCount(7, $hours);

        foreach (range(1, 7) as $iso) {
            $this->assertTrue($hours[$iso]['enabled'], 'El día '.$iso.' debería estar habilitado.');
            $this->assertSame(RestaurantSetupService::DEFAULT_OPEN_HOUR, $hours[$iso]['open']);
            $this->assertSame(RestaurantSetupService::DEFAULT_CLOSE_HOUR, $hours[$iso]['close']);
        }

        $config = $restaurant->fresh()->whatsapp_config;
        $this->assertTrue($config['payment_methods_config']['efectivo']['enabled']);
        $this->assertTrue($config['payment_methods_config']['transferencia']['enabled']);

        $enabledKeys = app(PaymentMethodsService::class)->enabledKeys($restaurant->fresh());
        $this->assertContains(PaymentMethodsService::EFECTIVO, $enabledKeys);
        $this->assertContains(PaymentMethodsService::TRANSFERENCIA, $enabledKeys);
    }

    public function test_setup_is_idempotent_and_does_not_duplicate_data(): void
    {
        $plan = Plan::where('slug', 'normal')->firstOrFail();

        $result = app(TenantProvisioningService::class)->provision([
            'restaurant_name' => 'Idempotente',
            'owner_name' => 'Dueño',
            'owner_email' => 'idem@example.com',
            'owner_password' => 'Secreta123!',
            'plan_slug' => $plan->slug,
            'cycle' => 'monthly',
            'pin' => '4321',
        ]);

        /** @var Restaurant $restaurant */
        $restaurant = $result['restaurant'];

        $this->assertSame(6, $restaurant->tables()->count());
        $this->assertSame(6, SmartLink::where('restaurant_id', $restaurant->id)->count());
        $this->assertSame(1, $restaurant->zones()->count());

        $hoursBefore = $restaurant->fresh()->openingHours();
        $configBefore = $restaurant->fresh()->whatsapp_config;

        $setup = app(RestaurantSetupService::class);
        $setup->initialize($restaurant->fresh());
        $setup->initialize($restaurant->fresh());

        $restaurant = $restaurant->fresh();

        $this->assertSame(6, $restaurant->tables()->count());
        $this->assertSame(6, SmartLink::where('restaurant_id', $restaurant->id)->count());
        $this->assertSame(1, $restaurant->zones()->count());
        $this->assertSame($hoursBefore, $restaurant->openingHours());
        $this->assertSame(
            $configBefore['payment_methods_config'],
            $restaurant->whatsapp_config['payment_methods_config']
        );
    }
}
