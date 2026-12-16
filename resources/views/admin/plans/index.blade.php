@extends('layouts.admin')
@section('title','Planes')
@section('content')
<div class="admin-section-head">
    <div>
        <div class="eyebrow">Panel root</div>
        <h1 class="page-title">Catálogo de planes</h1>
    </div>
    <a class="btn btn-secondary" href="{{ route('admin.tenants.index') }}">Negocios</a>
</div>

<div class="card">
    <p class="small muted">
        Edita el precio mensual, los descuentos por ciclo, el límite de usuarios y si el plan
        incluye el bot de WhatsApp con IA. Los cambios aplican de inmediato a renovaciones.
    </p>
</div>
<div class="spacer"></div>

@foreach($plans as $plan)
    <div class="card">
        <h2 class="section-title">{{ $plan->name }} <span class="small muted">({{ $plan->slug }})</span></h2>
        @php($planFormId = 'plan-'.$plan->id)
        @php($pe = old('form_id') === $planFormId)
        <form class="form-grid" method="post" action="{{ route('admin.plans.update', $plan) }}" novalidate>
            @csrf
            @method('PUT')
            <input type="hidden" name="form_id" value="{{ $planFormId }}">
            <div class="grid" style="grid-template-columns:repeat(3,1fr)">
                <label>
                    <span class="label">Precio mensual (COP)</span>
                    <input class="input @if($pe && $errors->has('monthly_price')) is-invalid @endif" type="number" step="0.01" min="0" name="monthly_price" value="{{ $pe ? old('monthly_price') : (float) $plan->monthly_price }}" required @if($pe && $errors->has('monthly_price')) aria-describedby="monthly_price-error-{{ $plan->id }}" @endif>
                    @includeWhen($pe, 'partials.field-error', ['field' => 'monthly_price', 'id' => 'monthly_price-error-'.$plan->id])
                </label>
                <label>
                    <span class="label">Descuento trimestral (%)</span>
                    <input class="input @if($pe && $errors->has('quarterly_discount')) is-invalid @endif" type="number" min="0" max="100" name="quarterly_discount" value="{{ $pe ? old('quarterly_discount') : $plan->quarterly_discount }}" required @if($pe && $errors->has('quarterly_discount')) aria-describedby="quarterly_discount-error-{{ $plan->id }}" @endif>
                    @includeWhen($pe, 'partials.field-error', ['field' => 'quarterly_discount', 'id' => 'quarterly_discount-error-'.$plan->id])
                </label>
                <label>
                    <span class="label">Descuento semestral (%)</span>
                    <input class="input @if($pe && $errors->has('semiannual_discount')) is-invalid @endif" type="number" min="0" max="100" name="semiannual_discount" value="{{ $pe ? old('semiannual_discount') : $plan->semiannual_discount }}" required @if($pe && $errors->has('semiannual_discount')) aria-describedby="semiannual_discount-error-{{ $plan->id }}" @endif>
                    @includeWhen($pe, 'partials.field-error', ['field' => 'semiannual_discount', 'id' => 'semiannual_discount-error-'.$plan->id])
                </label>
            </div>
            <div class="grid" style="grid-template-columns:1fr 1fr 1fr">
                <label>
                    <span class="label">Máx. usuarios (vacío = ilimitado)</span>
                    <input class="input @if($pe && $errors->has('max_users')) is-invalid @endif" type="number" min="1" name="max_users" value="{{ $pe ? old('max_users') : $plan->max_users }}" placeholder="Ilimitado" @if($pe && $errors->has('max_users')) aria-describedby="max_users-error-{{ $plan->id }}" @endif>
                    @includeWhen($pe, 'partials.field-error', ['field' => 'max_users', 'id' => 'max_users-error-'.$plan->id])
                </label>
                <label class="inline" style="align-items:center;gap:8px;margin-top:22px">
                    <input type="checkbox" name="whatsapp_bot_enabled" value="1" @checked($plan->whatsapp_bot_enabled)>
                    <span>Incluye bot de WhatsApp con IA</span>
                </label>
                <label class="inline" style="align-items:center;gap:8px;margin-top:22px">
                    <input type="checkbox" name="active" value="1" @checked($plan->active)>
                    <span>Plan activo</span>
                </label>
            </div>
            <div class="small muted">
                Trimestral: {{ number_format($plan->priceFor('quarterly'), 0, ',', '.') }} COP ·
                Semestral: {{ number_format($plan->priceFor('semiannual'), 0, ',', '.') }} COP
            </div>
            <button class="btn btn-primary">Guardar {{ $plan->name }}</button>
        </form>
    </div>
    <div class="spacer"></div>
@endforeach
@endsection
