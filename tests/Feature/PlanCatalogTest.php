<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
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

    public function test_catalog_is_seeded_with_four_base_plans_in_cop(): void
    {
        $this->assertSame(4, Plan::count());

        $pilot = Plan::where('slug', 'pilot')->firstOrFail();
        $this->assertSame(0.0, (float) $pilot->monthly_price);
        $this->assertSame(15, $pilot->trial_days);
        $this->assertTrue($pilot->whatsapp_bot_enabled);
        $this->assertSame(3, $pilot->max_users);

        $normal = Plan::where('slug', 'normal')->firstOrFail();
        $this->assertSame(25000.0, (float) $normal->monthly_price);
        $this->assertFalse($normal->whatsapp_bot_enabled);
        $this->assertSame(2, $normal->max_users);
        $this->assertSame(10, $normal->quarterly_discount);
        $this->assertSame(20, $normal->semiannual_discount);

        $ia = Plan::where('slug', 'ia')->firstOrFail();
        $this->assertSame(45000.0, (float) $ia->monthly_price);
        $this->assertTrue($ia->whatsapp_bot_enabled);
        $this->assertSame(5, $ia->max_users);

        $full = Plan::where('slug', 'full')->firstOrFail();
        $this->assertSame(75000.0, (float) $full->monthly_price);
        $this->assertTrue($full->whatsapp_bot_enabled);
        $this->assertNull($full->max_users);
    }

    public function test_root_can_view_and_edit_plan_pricing_limits_and_bot_flag(): void
    {
        $root = $this->root();
        $plan = Plan::where('slug', 'normal')->firstOrFail();

        $this->actingAs($root)
            ->get(route('admin.plans.index'))
            ->assertOk()
            ->assertSee('Catálogo de planes')
            ->assertSee('Plan Normal');

        $response = $this->actingAs($root)
            ->from(route('admin.plans.index'))
            ->put(route('admin.plans.update', $plan), [
                'monthly_price' => 30000,
                'quarterly_discount' => 15,
                'semiannual_discount' => 25,
                'max_users' => 4,
                'whatsapp_bot_enabled' => 1,
                'active' => 1,
            ]);

        $response->assertRedirect(route('admin.plans.index'));

        $plan->refresh();

        $this->assertSame(30000.0, (float) $plan->monthly_price);
        $this->assertSame(15, $plan->quarterly_discount);
        $this->assertSame(25, $plan->semiannual_discount);
        $this->assertSame(4, $plan->max_users);
        $this->assertTrue($plan->whatsapp_bot_enabled);
        $this->assertTrue($plan->active);

        // 30.000 * 3 * (1 - 0.15) = 76.500
        $this->assertSame(76500.0, $plan->priceFor('quarterly'));
        // 30.000 * 6 * (1 - 0.25) = 135.000
        $this->assertSame(135000.0, $plan->priceFor('semiannual'));
        $this->assertSame(30000.0, $plan->priceFor('monthly'));
    }

    public function test_non_root_cannot_manage_plans(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner',
            'email' => 'owner-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'role' => User::ROLE_OWNER,
            'active' => true,
        ]);

        $this->actingAs($owner)->get(route('admin.plans.index'))->assertForbidden();
    }
}
