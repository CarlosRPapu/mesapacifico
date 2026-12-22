<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Public\PlanOnboardingController;
use App\Models\PlanRequest;
use App\Support\PlanCatalog;
use Illuminate\Http\Request;

class PlanController extends Controller
{
    public function index(Request $request, PlanOnboardingController $onboarding)
    {
        $business = $request->user()?->business;
        $restaurant = $business?->restaurant;
        abort_unless($restaurant, 404);

        $currentSlug = PlanCatalog::normalizeSlug($restaurant->plan?->slug) ?? $restaurant->plan?->slug;
        $selectedSlug = PlanCatalog::normalizeSlug($request->query('plan')) ?? $currentSlug ?? 'normal';
        $selectedSlug = PlanCatalog::normalizeSlug($selectedSlug) ?? 'normal';
        $selectedCycle = $request->query('ciclo') ?? $request->query('cycle') ?? $request->query('periodo');

        $plans = [];
        foreach (PlanCatalog::all() as $slug => $config) {
            if (! is_array($config)) {
                continue;
            }

            $payload = $onboarding->planPayload($slug, $config, false, $slug === $selectedSlug && is_string($selectedCycle) ? $selectedCycle : null);
            $payload['is_current'] = $slug === $currentSlug;
            $payload['is_selected'] = $slug === $selectedSlug;
            $plans[] = $payload;
        }

        $currentPlan = null;
        if ($currentSlug !== null) {
            $currentConfig = PlanCatalog::get($currentSlug);
            if ($currentConfig !== null) {
                $currentPlan = $onboarding->planPayload($currentSlug, $currentConfig, false, 'monthly');
            }
        }

        $submitted = null;
        $submittedId = (int) $request->query('solicitud', 0);
        $sessionId = (int) $request->session()->get('plan_request_id', 0);

        if ($submittedId > 0 && $submittedId === $sessionId) {
            $submitted = PlanRequest::query()->find($submittedId);
        }

        $selectedPlan = collect($plans)->firstWhere('slug', $selectedSlug) ?? ($plans[0] ?? null);

        return view('restaurant.plan', [
            'business' => $business,
            'restaurant' => $restaurant,
            'currentPlan' => $currentPlan,
            'selectedPlan' => $selectedPlan,
            'plans' => $plans,
            'submitted' => $submitted,
            'trialEndsAt' => $restaurant->trialEndsAt(),
        ]);
    }
}
