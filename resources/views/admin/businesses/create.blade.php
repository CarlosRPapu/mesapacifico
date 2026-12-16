@extends('layouts.admin')
@section('title','Crear negocio')
@section('content')
@php($submittedForm = old('form_id'))
<div class="admin-section-head">
    <div>
        <div class="eyebrow">Negocios</div>
        <h1 class="page-title">Crear negocio</h1>
    </div>
    <a class="btn btn-secondary" href="{{ route('admin.tenants.index') }}">Volver a negocios</a>
</div>

<div class="card">
    <p class="small muted" style="margin:0">
        La URL del sistema se genera automáticamente a partir del nombre del negocio.
        El enlace de reseñas de Google es opcional y puedes configurarlo ahora o después.
    </p>
</div>
<div class="spacer"></div>

<nav class="tabs" aria-label="Tipo de negocio">
    <button class="tab active" type="button" data-biz-tab="restaurant">Restaurante</button>
    <button class="tab" type="button" data-biz-tab="general">Negocio general</button>
</nav>

<form id="bizFormRestaurant" class="card form-grid" method="post" action="{{ route('admin.tenants.store') }}" data-biz-panel="restaurant" novalidate>
    @csrf
    <input type="hidden" name="form_id" value="restaurant">
    <div>
        <span class="label">Datos del restaurante</span>
        <input class="input @error('restaurant_name') is-invalid @enderror" name="restaurant_name" value="{{ old('restaurant_name') }}" placeholder="Nombre del restaurante" required @error('restaurant_name') aria-describedby="restaurant_name-error" @enderror>
        @include('partials.field-error',['field'=>'restaurant_name'])
    </div>
    <div class="grid" style="grid-template-columns:1fr 1fr">
        <div>
            <input class="input @error('owner_name') is-invalid @enderror" name="owner_name" value="{{ old('owner_name') }}" placeholder="Nombre del dueño" required @error('owner_name') aria-describedby="owner_name-error" @enderror>
            @include('partials.field-error',['field'=>'owner_name'])
        </div>
        <div>
            <input class="input @error('owner_email') is-invalid @enderror" type="email" name="owner_email" value="{{ old('owner_email') }}" placeholder="Correo del dueño" required @error('owner_email') aria-describedby="owner_email-error" @enderror>
            @include('partials.field-error',['field'=>'owner_email'])
        </div>
    </div>
    <div class="grid" style="grid-template-columns:1fr 1fr">
        <div>
            <input class="input @error('owner_password') is-invalid @enderror" type="password" name="owner_password" placeholder="Contraseña inicial (mín. 8)" required @error('owner_password') aria-describedby="owner_password-error" @enderror>
            @include('partials.field-error',['field'=>'owner_password'])
        </div>
        <div>
            <input class="input @error('owner_phone') is-invalid @enderror" name="owner_phone" value="{{ old('owner_phone') }}" placeholder="Teléfono / WhatsApp del dueño" @error('owner_phone') aria-describedby="owner_phone-error" @enderror>
            @include('partials.field-error',['field'=>'owner_phone'])
        </div>
    </div>
    <div class="grid" style="grid-template-columns:1fr 1fr 1fr">
        <label>
            <span class="label">Plan</span>
            <select class="select @error('plan_slug') is-invalid @enderror" name="plan_slug" required @error('plan_slug') aria-describedby="plan_slug-error" @enderror>
                @foreach($plans as $plan)
                    <option value="{{ $plan->slug }}" @selected(old('plan_slug')===$plan->slug)>{{ $plan->name }}</option>
                @endforeach
            </select>
            @include('partials.field-error',['field'=>'plan_slug'])
        </label>
        <label>
            <span class="label">Ciclo</span>
            <select class="select @error('cycle') is-invalid @enderror" name="cycle" required @error('cycle') aria-describedby="cycle-error" @enderror>
                <option value="pilot" @selected(old('cycle','pilot')==='pilot')>Piloto (15 días)</option>
                <option value="monthly" @selected(old('cycle')==='monthly')>Mensual</option>
                <option value="quarterly" @selected(old('cycle')==='quarterly')>Trimestral</option>
                <option value="semiannual" @selected(old('cycle')==='semiannual')>Semestral</option>
            </select>
            @include('partials.field-error',['field'=>'cycle'])
        </label>
        <label>
            <span class="label">PIN del dueño</span>
            <input class="input @error('pin') is-invalid @enderror" name="pin" value="{{ old('pin') }}" inputmode="numeric" maxlength="4" placeholder="4 dígitos (opcional)" @error('pin') aria-describedby="pin-error" @enderror>
            @include('partials.field-error',['field'=>'pin','id'=>'pin-error'])
        </label>
    </div>
    <label>
        <span class="label">Enlace de reseñas de Google (opcional)</span>
        <input class="input @error('google_review_url') is-invalid @enderror" type="url" name="google_review_url" value="{{ old('google_review_url') }}" placeholder="https://g.page/r/..." @error('google_review_url') aria-describedby="google_review_url-error" @enderror>
        @include('partials.field-error',['field'=>'google_review_url','id'=>'google_review_url-error'])
    </label>
    <button class="btn btn-primary">Crear restaurante</button>
</form>

<form id="bizFormGeneral" class="card form-grid hidden" method="post" action="{{ route('admin.business.store') }}" data-biz-panel="general" novalidate>
    @csrf
    <input type="hidden" name="form_id" value="general">
    <input type="hidden" name="type" value="general">
    <div>
        <input class="input @error('name') is-invalid @enderror" name="name" value="{{ old('name') }}" placeholder="Nombre del negocio" required @error('name') aria-describedby="name-error" @enderror>
        @include('partials.field-error',['field'=>'name'])
    </div>
    <div>
        <input class="input @error('email') is-invalid @enderror" type="email" name="email" value="{{ old('email') }}" placeholder="Correo del propietario" required @error('email') aria-describedby="email-error" @enderror>
        @include('partials.field-error',['field'=>'email'])
    </div>
    <div class="grid" style="grid-template-columns:1fr 1fr">
        <div>
            <input class="input @error('password') is-invalid @enderror" type="password" name="password" placeholder="Contraseña inicial (mín. 8)" required @error('password') aria-describedby="password-error" @enderror>
            @include('partials.field-error',['field'=>'password'])
        </div>
        <div>
            <input class="input @error('pin') is-invalid @enderror" name="pin" value="{{ old('pin') }}" inputmode="numeric" maxlength="4" placeholder="PIN de 4 dígitos" required @error('pin') aria-describedby="pin-error-general" @enderror>
            @include('partials.field-error',['field'=>'pin','id'=>'pin-error-general'])
        </div>
    </div>
    <label>
        <span class="label">Enlace de reseñas de Google (opcional)</span>
        <input class="input @error('google_review_url') is-invalid @enderror" type="url" name="google_review_url" value="{{ old('google_review_url') }}" placeholder="https://g.page/r/..." @error('google_review_url') aria-describedby="google_review_url-error-general" @enderror>
        @include('partials.field-error',['field'=>'google_review_url','id'=>'google_review_url-error-general'])
    </label>
    <button class="btn btn-primary">Crear negocio general</button>
</form>
@endsection

@push('scripts')
<script>
(() => {
    const tabs = document.querySelectorAll('[data-biz-tab]');
    const panels = document.querySelectorAll('[data-biz-panel]');
    if (!tabs.length || !panels.length) return;

    const activate = (name) => {
        tabs.forEach((tab) => tab.classList.toggle('active', tab.dataset.bizTab === name));
        panels.forEach((panel) => panel.classList.toggle('hidden', panel.dataset.bizPanel !== name));
    };

    tabs.forEach((tab) => tab.addEventListener('click', () => activate(tab.dataset.bizTab)));

    // Tras un error de validación, muestra la pestaña del formulario que se envió
    // para que los mensajes inline del campo queden a la vista.
    const submitted = @json($submittedForm);
    if (submitted === 'restaurant' || submitted === 'general') activate(submitted);
})();
</script>
@endpush
