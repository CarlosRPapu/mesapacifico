<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="theme-color" content="#07100f">
<link rel="manifest" href="/manifest.webmanifest">
<link rel="stylesheet" href="@assetv('css/app.css')">
<link rel="stylesheet" href="@assetv('css/admin.css')">
<title>@yield('title','Root') · {{ config('app.name') }}</title>
@stack('head')
</head>
<body>
<header class="admin-header" id="adminHeader">
    <a class="admin-brand" href="{{ route('admin.dashboard') }}" aria-label="Panel root">
        <span class="brand-mark">R</span>
        <span>Root</span>
    </a>
    <button class="admin-burger" id="adminBurger" type="button" aria-label="Abrir menú" aria-expanded="false" aria-controls="adminNav">☰</button>
    <nav class="admin-nav" id="adminNav" aria-label="Administración">
        <a class="admin-link {{ request()->routeIs('admin.dashboard') ? 'active' : '' }}" @if(request()->routeIs('admin.dashboard')) aria-current="page" @endif href="{{ route('admin.dashboard') }}">Resumen</a>
        <a class="admin-link {{ request()->routeIs('admin.tenants.*', 'admin.businesses.*') ? 'active' : '' }}" @if(request()->routeIs('admin.tenants.*', 'admin.businesses.*')) aria-current="page" @endif href="{{ route('admin.tenants.index') }}">Negocios</a>
        <a class="admin-link {{ request()->routeIs('admin.plans.*') ? 'active' : '' }}" @if(request()->routeIs('admin.plans.*')) aria-current="page" @endif href="{{ route('admin.plans.index') }}">Planes</a>
        @php
            $adminPendingRequests = 0;
            try {
                $adminPendingRequests = \Illuminate\Support\Facades\Schema::hasTable('plan_requests')
                    ? \App\Models\PlanRequest::query()->where('status', \App\Models\PlanRequest::STATUS_PENDING)->count()
                    : 0;
            } catch (\Throwable $e) {
                $adminPendingRequests = 0;
            }
        @endphp
        <a class="admin-link {{ request()->routeIs('admin.plan_requests.*') ? 'active' : '' }}" @if(request()->routeIs('admin.plan_requests.*')) aria-current="page" @endif href="{{ route('admin.plan_requests.index') }}">
            Solicitudes
            @if($adminPendingRequests > 0)
                <span style="display:inline-grid;place-items:center;min-width:20px;height:20px;padding:0 6px;margin-left:4px;border-radius:999px;background:#dfc07a;color:#07100f;font-size:.68rem;font-weight:900">{{ $adminPendingRequests }}</span>
            @endif
        </a>
        <a class="admin-link {{ request()->routeIs('account.*') ? 'active' : '' }}" @if(request()->routeIs('account.*')) aria-current="page" @endif href="{{ route('account.edit') }}">Mi cuenta</a>
        <form method="post" action="{{ route('logout') }}">@csrf<button class="admin-link admin-logout" type="submit">Salir</button></form>
    </nav>
</header>

<div class="shell admin-shell">
    @if(session('impersonator_id'))
    <div class="flash" style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between">
        <span>Estás en modo root como <strong>{{ auth()->user()->name }}</strong>.</span>
        <form method="post" action="{{ route('admin.impersonate.leave') }}">@csrf<button class="btn btn-secondary" type="submit">Volver a root</button></form>
    </div>
    @endif
    @if(session('ok'))<div class="flash">{{ session('ok') }}</div>@endif
    @if(isset($errors) && $errors->any())<div class="errors">{{ $errors->first() }}</div>@endif
    @yield('content')
</div>

<script>
(() => {
    const header = document.getElementById('adminHeader');
    const burger = document.getElementById('adminBurger');
    const nav = document.getElementById('adminNav');

    if (burger && header && nav) {
        burger.addEventListener('click', () => {
            const open = header.classList.toggle('nav-open');
            burger.setAttribute('aria-expanded', open ? 'true' : 'false');
            burger.setAttribute('aria-label', open ? 'Cerrar menú' : 'Abrir menú');
        });

        nav.addEventListener('click', (event) => {
            if (event.target.closest('a')) {
                header.classList.remove('nav-open');
                burger.setAttribute('aria-expanded', 'false');
            }
        });
    }

    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-copy]');
        if (!button) return;

        const value = button.getAttribute('data-copy');
        if (!value) return;

        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(value);
            } else {
                const input = document.createElement('textarea');
                input.value = value;
                input.style.position = 'fixed';
                input.style.opacity = '0';
                document.body.appendChild(input);
                input.select();
                document.execCommand('copy');
                document.body.removeChild(input);
            }
            const original = button.textContent;
            button.textContent = '¡Copiado!';
            setTimeout(() => { button.textContent = original; }, 1600);
        } catch (_) {
            window.prompt('Copia la URL', value);
        }
    });
})();
</script>
<script src="@assetv('js/pwa.js')" defer></script>
@include('partials.error-focus')
@stack('scripts')
</body>
</html>
