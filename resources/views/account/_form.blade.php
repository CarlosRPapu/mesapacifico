@php
    $roleLabels = [
        'superadmin' => 'Superadministrador',
        'owner' => 'Propietario',
        'cashier' => 'Cajero',
        'waiter' => 'Mesero',
        'kitchen' => 'Cocina',
        'delivery' => 'Domiciliario',
    ];
    $backUrl = $user->role === 'superadmin'
        ? route('admin.dashboard')
        : ($user->role === 'owner' ? route('restaurant.more') : route('restaurant.orders'));
@endphp

@if(session('status'))
    <div class="flash" role="status">{{ session('status') }}</div>
@endif

<div class="card">
    <div class="eyebrow">Cuenta</div>
    <h2 class="section-title">{{ $user->name }}</h2>
    <p class="small muted" style="margin:0">Rol: {{ $roleLabels[$user->role] ?? $user->role }} · Correo actual: <strong>{{ $user->email }}</strong></p>
</div>

<div class="spacer"></div>

<div class="card">
    <h2 class="section-title">Cambiar correo</h2>
    <p class="small muted">Usa un correo real: a esa dirección enviaremos los enlaces para recuperar tu contraseña.</p>
    <form class="form-grid" method="post" action="{{ route('account.email.update') }}" novalidate>
        @csrf
        @method('PUT')
        <input type="hidden" name="form_id" value="accountEmail">
        <label>
            <span class="label">Nuevo correo</span>
            <input class="input @error('email') is-invalid @enderror" type="email" name="email" value="{{ old('email', $user->email) }}" autocomplete="email" required maxlength="190">
            @include('partials.field-error', ['field' => 'email'])
        </label>
        <label>
            <span class="label">Contraseña actual para confirmar</span>
            <input class="input @error('current_password') is-invalid @enderror" type="password" name="current_password" autocomplete="current-password" required>
            @include('partials.field-error', ['field' => 'current_password'])
        </label>
        <button class="btn btn-primary">Guardar correo</button>
    </form>
</div>

<div class="spacer"></div>

<div class="card">
    <h2 class="section-title">Cambiar contraseña</h2>
    <p class="small muted">Mínimo 8 caracteres. Después de cambiarla, usa la nueva contraseña para iniciar sesión en tus dispositivos.</p>
    <form class="form-grid" method="post" action="{{ route('account.password.update') }}" novalidate>
        @csrf
        @method('PUT')
        <input type="hidden" name="form_id" value="accountPassword">
        <label>
            <span class="label">Contraseña actual</span>
            <input class="input @error('current_password') is-invalid @enderror" type="password" name="current_password" autocomplete="current-password" required>
            @include('partials.field-error', ['field' => 'current_password'])
        </label>
        <label>
            <span class="label">Nueva contraseña</span>
            <input class="input @error('password') is-invalid @enderror" type="password" name="password" autocomplete="new-password" minlength="8" required>
            @include('partials.field-error', ['field' => 'password'])
        </label>
        <label>
            <span class="label">Confirmar nueva contraseña</span>
            <input class="input" type="password" name="password_confirmation" autocomplete="new-password" minlength="8" required>
        </label>
        <button class="btn btn-primary">Guardar contraseña</button>
    </form>
</div>

<div class="spacer"></div>

<a class="btn btn-secondary" href="{{ $backUrl }}">Volver</a>
