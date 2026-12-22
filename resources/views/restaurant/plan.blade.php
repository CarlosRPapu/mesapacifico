@extends('layouts.app')
@section('title','Mi plan')
@section('content')
@php
    $limitLabel = function ($value, string $unlimited = 'Ilimitado', string $none = 'No incluido'): string {
        if ($value === null) {
            return $unlimited;
        }
        return (int) $value <= 0 ? $none : (string) (int) $value;
    };
    $selectedSlug = $selectedPlan['slug'] ?? 'normal';
    $businessName = old('restaurant_name', $business?->name ?? '');
    $ownerName = old('owner_name', auth()->user()->name ?? '');
    $contactPhone = old('phone', $restaurant->whatsapp ?: ($restaurant->phone ?? ''));
@endphp

<div class="topbar">
    <div class="brand">
        <div class="brand-mark">P</div>
        <div>
            <div class="eyebrow">Plan y facturación</div>
            <div class="brand-title">Mi plan</div>
        </div>
    </div>
    <a class="btn btn-secondary" href="{{ route('restaurant.more') }}">Volver</a>
</div>

@if($submitted)
    <div class="card">
        <div class="eyebrow">Solicitud registrada</div>
        <h2 class="section-title">Folio {{ $submitted->folio() }}</h2>
        <p class="muted small">Plan solicitado: <strong>{{ $submitted->planName() }}</strong>. Te contactaremos por WhatsApp para activar el cambio.</p>
        @if($submitted->trial_ends_at)
            <p class="muted small">Prueba reservada hasta {{ $submitted->trial_ends_at->format('d/m/Y') }}.</p>
        @endif
        <div class="spacer"></div>
        <a class="btn btn-primary btn-block" href="{{ $submitted->whatsappUrl() }}" target="_blank" rel="noopener">Continuar por WhatsApp</a>
    </div>
    <div class="spacer"></div>
@endif

<div class="card">
    <div class="eyebrow">Plan actual</div>
    @if($currentPlan)
        <h2 class="section-title">{{ $currentPlan['name'] }}</h2>
        <p class="muted small">
            @if($restaurant->service_status === 'pilot')
                Prueba Piloto
            @else
                {{ ucfirst($restaurant->billing_cycle ?? 'mensual') }}
            @endif
            @if($restaurant->expires_at)
                · vence {{ $restaurant->expires_at->format('d/m/Y') }}
            @endif
        </p>
        @if($trialEndsAt)
            <p class="small {{ $restaurant->trialExpired() ? 'trend down' : 'muted' }}">
                {{ $restaurant->trialExpired() ? 'La prueba gratuita ya venció.' : 'Prueba vigente hasta '.$trialEndsAt->format('d/m/Y').'.' }}
            </p>
        @endif
        <div class="list" style="margin-top:12px">
            <div class="list-item"><span>Usuarios</span><strong>{{ $limitLabel($currentPlan['limits']['max_users']) }}</strong></div>
            <div class="list-item"><span>Sedes</span><strong>{{ $limitLabel($currentPlan['limits']['max_branches']) }}</strong></div>
            <div class="list-item"><span>Instancias de WhatsApp</span><strong>{{ $limitLabel($currentPlan['limits']['max_whatsapp_instances']) }}</strong></div>
            <div class="list-item"><span>Bot de WhatsApp con IA</span><strong>{{ $currentPlan['limits']['whatsapp_ai_bot'] ? 'Incluido' : 'No incluido' }}</strong></div>
            <div class="list-item"><span>Alertas de comprobantes</span><strong>{{ $currentPlan['limits']['payment_proof_alerts'] ? 'Incluidas' : 'No incluidas' }}</strong></div>
        </div>
    @else
        <h2 class="section-title">Sin plan configurado</h2>
        <p class="muted small">Elige un plan para solicitar tu cambio.</p>
    @endif
</div>

<div class="spacer"></div>

<h2 class="section-title">Planes disponibles</h2>
<div class="plan-choice-grid">
    @foreach($plans as $planItem)
        <div class="card plan-choice-card {{ $planItem['is_selected'] ? 'is-selected' : '' }}">
            <div class="eyebrow">{{ $planItem['is_current'] ? 'Tu plan actual' : ($planItem['is_trial'] ? 'Prueba gratis' : 'Plan mensual') }}</div>
            <h3 style="margin:4px 0 6px">{{ $planItem['name'] }}</h3>
            <div class="price" style="margin-bottom:8px">
                @if($planItem['price'] > 0)
                    $ {{ $planItem['price_formatted'] }}
                @else
                    Gratis
                @endif
            </div>
            <p class="small muted">{{ $planItem['tagline'] }}</p>
            <ul class="plan-choice-list">
                @foreach($planItem['features'] as $feature)
                    <li>✓ {{ $feature }}</li>
                @endforeach
            </ul>
            <div class="small muted" style="margin:10px 0">
                Usuarios: {{ $limitLabel($planItem['limits']['max_users']) }} · Sedes: {{ $limitLabel($planItem['limits']['max_branches']) }} · WhatsApp: {{ $limitLabel($planItem['limits']['max_whatsapp_instances']) }}
            </div>
            <a class="btn {{ $planItem['is_selected'] ? 'btn-primary' : 'btn-secondary' }} btn-block" href="{{ route('restaurant.plan', ['plan' => $planItem['slug']]) }}#solicitar">
                {{ $planItem['is_selected'] ? 'Plan seleccionado' : 'Seleccionar '.$planItem['name'] }}
            </a>
        </div>
    @endforeach
</div>

<div class="spacer"></div>

<div class="card" id="solicitar">
    <div class="eyebrow">Solicitud de cambio</div>
    <h2 class="section-title">Solicitar {{ $selectedPlan['name'] ?? 'un plan' }}</h2>
    <p class="small muted">Completa tus datos y te contactamos por WhatsApp con el folio para activar el cambio.</p>

    @if($selectedPlan && $selectedPlan['is_trial'])
        <p class="small muted">Incluye {{ $selectedPlan['trial_days'] }} días de prueba gratis.</p>
    @elseif($selectedPlan)
        <p class="small muted">$ {{ $selectedPlan['price_formatted'] }} COP / {{ $selectedPlan['period'] }} · {{ $selectedPlan['cycle_note'] }}</p>
    @endif

    <form class="form-grid" method="post" action="{{ route('planes.solicitar.store') }}" novalidate>
        @csrf
        <input type="hidden" name="plan_slug" value="{{ $selectedSlug }}">
        <input type="hidden" name="plan" value="{{ $selectedSlug }}">
        @if($selectedPlan && $selectedPlan['is_trial'])
            <input type="hidden" name="trial" value="1">
        @endif

        @if($selectedPlan && count($selectedPlan['cycles']) > 0)
            <label>
                <span class="label">Ciclo de facturación *</span>
                <select class="select" name="billing_cycle" required>
                    @foreach($selectedPlan['cycles'] as $cycle)
                        <option value="{{ $cycle['key'] }}" @selected(old('billing_cycle', $selectedPlan['billing_cycle']) === $cycle['key'])>
                            {{ $cycle['label'] }} · $ {{ $cycle['price_formatted'] }} COP / {{ $cycle['period'] }}@if($cycle['discount'] > 0) (ahorras {{ $cycle['discount'] }}%)@endif
                        </option>
                    @endforeach
                </select>
            </label>
        @endif

        <label>
            <span class="label">Nombre del restaurante *</span>
            <input class="input @error('restaurant_name') is-invalid @enderror" name="restaurant_name" value="{{ $businessName }}" required maxlength="150">
            @include('partials.field-error', ['field' => 'restaurant_name'])
        </label>
        <label>
            <span class="label">Tu nombre *</span>
            <input class="input @error('owner_name') is-invalid @enderror" name="owner_name" value="{{ $ownerName }}" required maxlength="120">
            @include('partials.field-error', ['field' => 'owner_name'])
        </label>
        <label>
            <span class="label">WhatsApp de contacto *</span>
            <input class="input @error('phone') is-invalid @enderror" name="phone" value="{{ $contactPhone }}" required maxlength="40">
            @include('partials.field-error', ['field' => 'phone'])
        </label>
        <label>
            <span class="label">Ciudad</span>
            <input class="input @error('city') is-invalid @enderror" name="city" value="{{ old('city') }}" maxlength="120">
            @include('partials.field-error', ['field' => 'city'])
        </label>
        <label>
            <span class="label">Notas (opcional)</span>
            <textarea class="textarea @error('notes') is-invalid @enderror" name="notes" maxlength="2000" placeholder="Cuéntanos qué necesitas para el cambio de plan.">{{ old('notes') }}</textarea>
            @include('partials.field-error', ['field' => 'notes'])
        </label>

        <button class="btn btn-primary">Solicitar cambio</button>
    </form>
</div>
@endsection

@push('head')
<style>
.plan-choice-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.plan-choice-card{display:flex;flex-direction:column}
.plan-choice-card.is-selected{border-color:#19998c;box-shadow:0 0 0 1px rgba(25,201,176,.25),0 18px 44px rgba(0,0,0,.28)}
.plan-choice-list{list-style:none;margin:8px 0 0;padding:0;display:grid;gap:6px;font-size:.84rem;color:#d7e4e0;flex:1}
.plan-choice-card .btn{margin-top:12px}
@media (max-width:760px){.plan-choice-grid{grid-template-columns:minmax(0,1fr)}}
</style>
@endpush
