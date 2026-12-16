<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="theme-color" content="#07100f">
@php($appCssV = @filemtime(public_path('css/app.css')) ?: '1')
@php($adminCssV = @filemtime(public_path('css/admin.css')) ?: '1')
<link rel="manifest" href="/manifest.webmanifest">
<link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ $appCssV }}">
<link rel="stylesheet" href="{{ asset('css/admin.css') }}?v={{ $adminCssV }}">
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
@include('partials.error-focus')
@stack('scripts')
</body>
</html>
