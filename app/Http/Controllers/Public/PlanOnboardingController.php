<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\PlanRequest;
use App\Services\TenantProvisioningService;
use App\Support\PlanCatalog;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlanOnboardingController extends Controller
{
    public function show(Request $request)
    {
        $requestedSlug = $request->query('plan');
        $trial = $request->boolean('trial');

        if (auth()->check()) {
            if (auth()->user()->role === 'superadmin') {
                return redirect()->route('admin.plans.index');
            }

            $slug = PlanCatalog::normalizeSlug($requestedSlug) ?? PlanCatalog::normalizeSlug((string) auth()->user()->business?->restaurant?->plan?->slug) ?? 'normal';

            return redirect()->route('restaurant.plan', array_filter([
                'plan' => $slug,
                'trial' => $trial ? 1 : null,
            ]));
        }

        $slug = $this->resolveSlug($requestedSlug, $trial);
        $config = PlanCatalog::get($slug);
        abort_if($config === null, 404);

        $cycle = $request->query('ciclo') ?? $request->query('cycle') ?? $request->query('periodo');
        $plan = $this->planPayload($slug, $config, $trial, is_string($cycle) ? $cycle : null);
        $submitted = $this->submittedRequest($request);

        return view('planes.solicitar', [
            'plan' => $plan,
            'submitted' => $submitted,
        ]);
    }

    public function store(Request $request)
    {
        $user = auth()->user();

        // Compatibilidad con nombres de campo alternativos del formulario piloto.
        foreach ([
            'email' => 'owner_email',
            'password' => 'owner_password',
            'pin' => 'owner_pin',
            'phone' => 'owner_phone',
        ] as $canonical => $alias) {
            if (trim((string) $request->input($canonical)) === '' && trim((string) $request->input($alias)) !== '') {
                $request->merge([$canonical => $request->input($alias)]);
            }
        }

        if ($user) {
            $business = $user->business;
            $restaurant = $business?->restaurant;

            $request->merge([
                'restaurant_name' => $request->input('restaurant_name') ?: ($business?->name ?? ''),
                'owner_name' => $request->input('owner_name') ?: ($user->name ?? ''),
                'phone' => $request->input('phone') ?: ($restaurant?->whatsapp ?: $restaurant?->phone) ?: '',
                'email' => $request->input('email') ?: ($user->email ?? null),
            ]);
        }

        $rawSlug = $request->input('plan_slug', $request->input('plan', $request->query('plan')));
        $slug = PlanCatalog::normalizeSlug(is_string($rawSlug) ? $rawSlug : null);

        if ($slug === null) {
            throw ValidationException::withMessages([
                'plan_slug' => 'El plan seleccionado no es válido. Elige uno de los planes disponibles.',
            ]);
        }

        $config = PlanCatalog::get($slug) ?? [];
        $trialDays = (int) ($config['trial_days'] ?? 0);
        $isTrial = $slug === 'piloto' || ($request->boolean('trial') && $trialDays > 0);

        // Solo el Plan Piloto permite crear la cuenta de inmediato y sin sesión.
        $createAccount = ! $user && $slug === 'piloto' && $request->boolean('create_account');

        $rules = [
            'plan_slug' => ['nullable', 'string', 'max:40'],
            'plan' => ['nullable', 'string', 'max:40'],
            'restaurant_name' => ['required', 'string', 'max:150'],
            'owner_name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'trial' => ['nullable', 'boolean'],
            'create_account' => ['nullable', 'boolean'],
            'billing_cycle' => ['nullable', 'string', 'max:20'],
            'email' => $createAccount
                ? ['required', 'email', 'max:190', Rule::unique('users', 'email')]
                : ['nullable', 'email', 'max:190'],
            'password' => $createAccount ? ['required', 'string', 'min:8'] : ['nullable', 'string'],
            'pin' => $createAccount ? ['required', 'digits:4'] : ['nullable', 'digits:4'],
        ];

        $data = $request->validate($rules, [
            'restaurant_name.required' => 'El nombre del restaurante es obligatorio.',
            'restaurant_name.max' => 'El nombre del restaurante es demasiado largo. Máximo 150 caracteres.',
            'owner_name.required' => 'El nombre del responsable es obligatorio.',
            'owner_name.max' => 'El nombre del responsable es demasiado largo. Máximo 120 caracteres.',
            'phone.required' => 'El número de WhatsApp es obligatorio.',
            'phone.max' => 'El número de WhatsApp es demasiado largo. Máximo 40 caracteres.',
            'city.max' => 'La ciudad es demasiado larga. Máximo 120 caracteres.',
            'notes.max' => 'Las notas son demasiado largas. Máximo 2000 caracteres.',
            'email.required' => 'El correo es obligatorio para crear la cuenta piloto.',
            'email.email' => 'El correo no tiene un formato válido. Escribe algo como nombre@dominio.com.',
            'email.unique' => 'Ese correo ya está registrado. Usa uno distinto o inicia sesión.',
            'email.max' => 'El correo es demasiado largo. Máximo 190 caracteres.',
            'password.required' => 'La contraseña es obligatoria para crear la cuenta piloto.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'pin.required' => 'El PIN es obligatorio para crear la cuenta piloto.',
            'pin.digits' => 'El PIN debe ser exactamente 4 dígitos numéricos.',
        ], [
            'restaurant_name' => 'nombre del restaurante',
            'owner_name' => 'nombre del responsable',
            'phone' => 'número de WhatsApp',
            'city' => 'ciudad',
            'notes' => 'notas',
            'email' => 'correo',
            'password' => 'contraseña',
            'pin' => 'PIN',
        ]);

        $rawCycle = $data['billing_cycle']
            ?? $request->query('ciclo')
            ?? $request->query('cycle')
            ?? $request->query('periodo')
            ?? null;

        $billingCycle = PlanCatalog::normalizeCycle(is_string($rawCycle) ? $rawCycle : null, $isTrial);

        $provisioned = null;

        if ($createAccount) {
            try {
                $provisioned = app(TenantProvisioningService::class)->provision([
                    'restaurant_name' => trim((string) $data['restaurant_name']),
                    'owner_name' => trim((string) $data['owner_name']),
                    'owner_email' => trim((string) $data['email']),
                    'owner_password' => (string) $data['password'],
                    'owner_phone' => trim((string) $data['phone']),
                    'plan_slug' => PlanCatalog::toDbSlug('piloto'),
                    'cycle' => 'pilot',
                    'pin' => (string) $data['pin'],
                ]);
            } catch (ValidationException $exception) {
                throw $exception;
            } catch (\Throwable $exception) {
                report($exception);

                throw ValidationException::withMessages([
                    'create_account' => 'No se pudo crear la cuenta piloto en este momento. Intenta de nuevo o desmarca la casilla para enviar la solicitud por WhatsApp.',
                ]);
            }
        }

        $restaurant = $provisioned['restaurant'] ?? null;
        $owner = $provisioned['owner'] ?? null;

        $planRequest = PlanRequest::query()->create([
            'plan_slug' => $slug,
            'billing_cycle' => $billingCycle,
            'status' => PlanRequest::STATUS_PENDING,
            'trial_ends_at' => $isTrial && $trialDays > 0 ? now()->addDays($trialDays) : null,
            'restaurant_name' => trim((string) $data['restaurant_name']),
            'owner_name' => trim((string) $data['owner_name']),
            'email' => isset($data['email']) && trim((string) $data['email']) !== '' ? trim((string) $data['email']) : null,
            'phone' => trim((string) $data['phone']),
            'city' => isset($data['city']) && trim((string) $data['city']) !== '' ? trim((string) $data['city']) : null,
            'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
            'business_id' => $restaurant?->business_id ?? $owner?->business_id ?? null,
            'restaurant_id' => $restaurant?->id ?? null,
            'provisioned_at' => $provisioned !== null ? now() : null,
        ]);

        $request->session()->put('plan_request_id', $planRequest->id);

        $redirect = auth()->check()
            ? route('restaurant.plan', ['solicitud' => $planRequest->id])
            : route('planes.solicitar', ['plan' => $slug, 'solicitud' => $planRequest->id]);

        $message = $provisioned !== null
            ? 'Cuenta piloto creada. Folio '.$planRequest->folio().'.'
            : 'Solicitud registrada. Folio '.$planRequest->folio().'.';

        return redirect($redirect)->with('ok', $message);
    }

    public function planPayload(string $slug, array $config, bool $trial = false, ?string $cycle = null): array
    {
        $copy = config('landing.plans.'.$slug, []);
        $trialDays = (int) ($config['trial_days'] ?? 0);
        $isTrial = $slug === 'piloto' || ($trial && $trialDays > 0);

        $selectedCycle = $isTrial ? 'pilot' : PlanCatalog::normalizeCycle($cycle);
        $cycles = $isTrial ? [] : $this->cycleOptions($slug, $selectedCycle);

        $selected = null;
        foreach ($cycles as $item) {
            if ($item['is_default']) {
                $selected = $item;
                break;
            }
        }
        $selected ??= $cycles[0] ?? null;

        $price = $isTrial ? 0.0 : (float) ($selected['price'] ?? $config['price_cop'] ?? 0);
        $period = $isTrial ? 'prueba' : (string) ($selected['period'] ?? 'mes');
        $cycleLabel = $isTrial ? 'Prueba gratis' : (string) ($selected['label'] ?? 'Mensual');
        $discount = (int) ($selected['discount'] ?? 0);
        $perMonth = (float) ($selected['per_month'] ?? $price);

        $cycleNote = $isTrial
            ? 'Prueba gratis por '.$trialDays.' días'
            : ($discount > 0
                ? 'Ahorras '.$discount.'% · equivale a $ '.number_format($perMonth, 0, ',', '.').' / mes'
                : 'Facturación mensual · sin permanencia');

        return [
            'slug' => $slug,
            'name' => (string) ($config['name'] ?? ucfirst($slug)),
            'price' => $price,
            'price_formatted' => number_format($price, 0, ',', '.'),
            'period' => $period,
            'billing_cycle' => $selectedCycle,
            'cycle_label' => $cycleLabel,
            'cycle_note' => $cycleNote,
            'cycles' => $cycles,
            'tagline' => $copy['tagline'] ?? '',
            'features' => array_values($copy['features'] ?? []),
            'trial_days' => $trialDays,
            'is_trial' => $isTrial,
            'limits' => [
                'max_users' => $config['max_users'] ?? null,
                'max_branches' => $config['max_branches'] ?? null,
                'max_whatsapp_instances' => $config['max_whatsapp_instances'] ?? null,
                'whatsapp_ai_bot' => (bool) ($config['whatsapp_ai_bot'] ?? false),
                'payment_proof_alerts' => (bool) ($config['payment_proof_alerts'] ?? false),
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function cycleOptions(string $slug, string $selectedCycle): array
    {
        $dbPlan = null;

        try {
            $dbPlan = Plan::query()
                ->where('slug', PlanCatalog::toDbSlug($slug))
                ->where('active', true)
                ->first();
        } catch (\Throwable $e) {
            $dbPlan = null;
        }

        $configDiscounts = PlanCatalog::cycleDiscounts($slug);
        $cycles = [];

        foreach (PlanCatalog::CYCLES as $key) {
            $meta = PlanCatalog::cycleMeta($key);
            $price = $dbPlan ? (float) $dbPlan->priceFor($key) : PlanCatalog::priceForCycle($slug, $key);

            $discount = $dbPlan
                ? (int) ($key === 'quarterly' ? $dbPlan->quarterly_discount : ($key === 'semiannual' ? $dbPlan->semiannual_discount : 0))
                : (int) ($configDiscounts[$key] ?? 0);

            $cycles[] = [
                'key' => $key,
                'label' => $meta['label'],
                'period' => $meta['period'],
                'months' => $meta['months'],
                'discount' => $discount,
                'price' => $price,
                'price_formatted' => number_format($price, 0, ',', '.'),
                'per_month' => $price / $meta['months'],
                'per_month_formatted' => number_format($price / $meta['months'], 0, ',', '.'),
                'is_default' => $key === $selectedCycle,
            ];
        }

        return $cycles;
    }

    private function resolveSlug(?string $requested, bool $trial): string
    {
        $raw = is_string($requested) && trim($requested) !== '' ? $requested : ($trial ? 'piloto' : 'normal');
        $slug = PlanCatalog::normalizeSlug($raw);

        abort_if($slug === null, 404);

        return $slug;
    }

    private function submittedRequest(Request $request): ?PlanRequest
    {
        $id = (int) $request->query('solicitud', 0);
        $sessionId = (int) $request->session()->get('plan_request_id', 0);

        if ($id <= 0 || $sessionId !== $id) {
            return null;
        }

        return PlanRequest::query()->find($id);
    }
}
