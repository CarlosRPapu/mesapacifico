<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="theme-color" content="#07100f">
<link rel="manifest" href="/manifest.webmanifest">
<link rel="stylesheet" href="@assetv('css/app.css')">
<title>@yield('title','Restaurante') · {{ config('app.name') }}</title>
@stack('head')
</head>
<body>
<div class="shell">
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
@if(auth()->check() && auth()->user()->role !== 'superadmin' && session('pin_verified'))
@php($navRole = auth()->user()->role)
<nav class="bottom-nav" aria-label="Navegación principal">
 @if($navRole === 'owner')
  <a class="nav-item {{ request()->routeIs('restaurant.dashboard')?'active':'' }}" {{ request()->routeIs('restaurant.dashboard')?'aria-current=page':'' }} href="{{ route('restaurant.dashboard') }}"><span class="nav-icon">⌂</span><span>Inicio</span></a>
  <a class="nav-item {{ request()->routeIs('restaurant.operations.orders*')?'active':'' }}" {{ request()->routeIs('restaurant.operations.orders*')?'aria-current=page':'' }} href="{{ route('restaurant.operations.orders') }}"><span class="nav-icon">▣</span><span>Pedidos</span></a>
  <a class="nav-item {{ request()->routeIs('restaurant.products*')?'active':'' }}" {{ request()->routeIs('restaurant.products*')?'aria-current=page':'' }} href="{{ route('restaurant.products') }}"><span class="nav-icon">♨</span><span>Menú</span></a>
  <a class="nav-item {{ request()->routeIs('restaurant.sales*')?'active':'' }}" {{ request()->routeIs('restaurant.sales*')?'aria-current=page':'' }} href="{{ route('restaurant.sales') }}"><span class="nav-icon">▥</span><span>Ventas</span></a>
  <a class="nav-item {{ request()->routeIs('restaurant.more')?'active':'' }}" {{ request()->routeIs('restaurant.more')?'aria-current=page':'' }} href="{{ route('restaurant.more') }}"><span class="nav-icon">☰</span><span>Más</span></a>
 @else
  <a class="nav-item {{ request()->routeIs('restaurant.operations.orders*')?'active':'' }}" {{ request()->routeIs('restaurant.operations.orders*')?'aria-current=page':'' }} href="{{ route('restaurant.operations.orders') }}"><span class="nav-icon">▣</span><span>Pedidos</span></a>
  @if(auth()->user()->hasRole('cashier','waiter'))
   <a class="nav-item {{ request()->routeIs('restaurant.products*')?'active':'' }}" {{ request()->routeIs('restaurant.products*')?'aria-current=page':'' }} href="{{ route('restaurant.products') }}"><span class="nav-icon">♨</span><span>{{ $navRole === 'waiter' ? 'Carta' : 'Menú' }}</span></a>
  @endif
  @if($navRole === 'cashier')
   <a class="nav-item {{ request()->routeIs('restaurant.closing*')?'active':'' }}" {{ request()->routeIs('restaurant.closing*')?'aria-current=page':'' }} href="{{ route('restaurant.closing') }}"><span class="nav-icon">▤</span><span>Cierre</span></a>
  @endif
  <a class="nav-item {{ request()->routeIs('account.*')?'active':'' }}" {{ request()->routeIs('account.*')?'aria-current=page':'' }} href="{{ route('account.edit') }}"><span class="nav-icon">&#9679;</span><span>Cuenta</span></a>
  <form method="post" action="{{ route('lock') }}" class="nav-item">@csrf<button class="btn-ghost nav-lock" type="submit"><span class="nav-icon">⌁</span><span>Bloquear</span></button></form>
 @endif
</nav>
@endif
<script src="@assetv('js/pwa.js')" defer></script>
@include('partials.error-focus')
@stack('scripts')
</body>
</html>
