<?php

namespace Database\Seeders;

use App\Models\Plan;
use App\Support\PlanCatalog;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $catalog = PlanCatalog::all();
        $copy = config('landing.plans', []);
        $order = 1;

        foreach ($catalog as $slug => $definition) {
            if (! is_array($definition)) {
                continue;
            }

            $dbSlug = PlanCatalog::toDbSlug($slug);
            $isPilot = $slug === 'piloto';
            $planCopy = $copy[$slug] ?? [];

            $discounts = $planCopy['discounts'] ?? [];
            $quarterly = $isPilot ? 0 : (int) ($discounts['quarterly'] ?? 10);
            $semiannual = $isPilot ? 0 : (int) ($discounts['semiannual'] ?? 20);

            Plan::updateOrCreate(
                ['slug' => $dbSlug],
                [
                    'name' => (string) ($definition['name'] ?? ucfirst($slug)),
                    'monthly_price' => (float) ($definition['price_cop'] ?? 0),
                    'quarterly_discount' => $quarterly,
                    'semiannual_discount' => $semiannual,
                    'max_users' => array_key_exists('max_users', $definition) && $definition['max_users'] !== null
                        ? (int) $definition['max_users']
                        : null,
                    'whatsapp_bot_enabled' => (bool) ($definition['whatsapp_ai_bot'] ?? false),
                    'trial_days' => (int) ($definition['trial_days'] ?? 0),
                    'features' => json_encode(array_values($planCopy['features'] ?? [])),
                    'sort_order' => $order++,
                ]
            );
        }
    }
}
