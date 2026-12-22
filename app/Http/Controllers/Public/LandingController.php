<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Support\PlanCatalog;
use Throwable;

class LandingController extends Controller
{
    public function __invoke()
    {
        $user = auth()->user();

        $panelUrl = null;
        if ($user) {
            if ($user->role === 'superadmin') {
                $panelUrl = route('admin.dashboard');
            } else {
                $panelUrl = session('pin_verified')
                    ? route('restaurant.dashboard')
                    : route('pin.show');
            }
        }

        [$plans, $trialDays] = $this->plans();

        return view('public.landing', [
            'plans' => $plans,
            'billingOptions' => $this->billingOptions($plans),
            'trialDays' => $trialDays,
            'panelUrl' => $panelUrl,
        ]);
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    private function plans(): array
    {
        $featured = config('landing.featured_plans', ['normal', 'ia', 'full']);
        $popular = config('landing.popular_plan', 'ia');
        $copy = config('landing.plans', []);
        $pilotCatalog = PlanCatalog::get('piloto');
        $configTrialDays = (int) ($pilotCatalog['trial_days'] ?? config('landing.trial_days', 15));

        $dbPlans = collect();
        try {
            $dbPlans = Plan::query()
                ->where('active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->keyBy('slug');
        } catch (Throwable $exception) {
            // La landing sigue funcionando aunque la base de datos aún no esté migrada.
            $dbPlans = collect();
        }

        $hasCatalog = $dbPlans->isNotEmpty();
        $plans = [];
        foreach ($featured as $slug) {
            $plan = $dbPlans->get($slug);
            $planCopy = $copy[$slug] ?? [];

            // Con catálogo en BD solo se muestran planes activos; si un plan
            // fue desactivado desde administración no se vuelve a ofrecer.
            if ($hasCatalog && ! $plan) {
                continue;
            }
            if (! $plan && $planCopy === []) {
                continue;
            }

            $plans[] = $this->formatPlan($slug, $plan, $planCopy, $popular);
        }

        // Si el catálogo no tiene ninguno de los planes destacados, usamos
        // la copia centralizada de config/landing.php como respaldo.
        if ($plans === []) {
            foreach ($featured as $slug) {
                $planCopy = $copy[$slug] ?? [];
                if ($planCopy === []) {
                    continue;
                }
                $plans[] = $this->formatPlan($slug, null, $planCopy, $popular);
            }
        }

        return [$plans, $configTrialDays];
    }

    /**
     * @param  array<string, mixed>  $copy
     * @return array<string, mixed>
     */
    private function formatPlan(string $slug, ?Plan $plan, array $copy, string $popular): array
    {
        $catalog = PlanCatalog::get($slug);
        $discounts = $plan ? [
            'monthly' => 0,
            'quarterly' => (int) $plan->quarterly_discount,
            'semiannual' => (int) $plan->semiannual_discount,
        ] : [
            'monthly' => (int) ($copy['discounts']['monthly'] ?? 0),
            'quarterly' => (int) ($copy['discounts']['quarterly'] ?? 10),
            'semiannual' => (int) ($copy['discounts']['semiannual'] ?? 20),
        ];

        if ($plan) {
            $rawPrices = [
                'monthly' => (float) $plan->priceFor('monthly'),
                'quarterly' => (float) $plan->priceFor('quarterly'),
                'semiannual' => (float) $plan->priceFor('semiannual'),
            ];
        } else {
            $monthly = (float) ($catalog['price_cop'] ?? $copy['prices']['monthly'] ?? 0);
            $rawPrices = [
                'monthly' => $monthly,
                'quarterly' => round($monthly * 3 * (1 - ($discounts['quarterly'] / 100)), 2),
                'semiannual' => round($monthly * 6 * (1 - ($discounts['semiannual'] / 100)), 2),
            ];
        }

        $months = ['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6];

        $prices = [];
        $perMonth = [];
        foreach ($months as $cycle => $divisor) {
            $prices[$cycle] = $this->money($rawPrices[$cycle]);
            $perMonth[$cycle] = $this->money($rawPrices[$cycle] / $divisor);
        }

        $features = [];
        if ($plan) {
            $decoded = json_decode((string) $plan->features, true);
            if (is_array($decoded)) {
                $features = array_values(array_filter(
                    $decoded,
                    fn ($feature) => is_string($feature) && trim($feature) !== ''
                ));
            }
        }
        if ($features === []) {
            $features = array_values($copy['features'] ?? []);
        }

        return [
            'slug' => $slug,
            'name' => $plan?->name ?? ($catalog['name'] ?? $copy['name'] ?? ucfirst($slug)),
            'tagline' => $copy['tagline'] ?? '',
            'badge' => $copy['badge'] ?? null,
            'cta' => $copy['cta'] ?? 'Comenzar',
            'popular' => $slug === $popular,
            'features' => $features,
            'trial_days' => (int) ($catalog['trial_days'] ?? $plan?->trial_days ?? $copy['trial_days'] ?? 0),
            'prices' => $prices,
            'per_month' => $perMonth,
            'discounts' => $discounts,
            'periods' => [
                'monthly' => 'mes',
                'quarterly' => 'trimestre',
                'semiannual' => 'semestre',
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $plans
     * @return array<int, array<string, string|null>>
     */
    private function billingOptions(array $plans): array
    {
        $quarterly = 0;
        $semiannual = 0;

        foreach ($plans as $plan) {
            $quarterly = max($quarterly, (int) ($plan['discounts']['quarterly'] ?? 0));
            $semiannual = max($semiannual, (int) ($plan['discounts']['semiannual'] ?? 0));
        }

        return [
            ['key' => 'monthly', 'label' => 'Mensual', 'hint' => null],
            ['key' => 'quarterly', 'label' => 'Trimestral', 'hint' => $quarterly > 0 ? '-'.$quarterly.'%' : null],
            ['key' => 'semiannual', 'label' => 'Semestral', 'hint' => $semiannual > 0 ? '-'.$semiannual.'%' : null],
        ];
    }

    private function money(float $value): string
    {
        return number_format($value, 0, ',', '.');
    }
}
