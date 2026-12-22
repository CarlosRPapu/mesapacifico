@extends('layouts.admin')
@section('title','Resumen')
@section('content')
<div class="admin-section-head">
    <div>
        <div class="eyebrow">Panel root</div>
        <h1 class="page-title">Resumen</h1>
    </div>
    <a class="btn btn-primary" href="{{ route('admin.businesses.create') }}">Crear negocio</a>
</div>

<div class="kpi-row" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr))">
    <div class="kpi"><div class="stat-label">Negocios</div><div class="stat-value">{{ $stats['businesses'] }}</div></div>
    <div class="kpi"><div class="stat-label">Restaurantes</div><div class="stat-value">{{ $stats['restaurants'] }}</div></div>
    <div class="kpi"><div class="stat-label">Suscripciones activas</div><div class="stat-value">{{ $stats['active_subscriptions'] }}</div></div>
    <div class="kpi"><div class="stat-label">Ingresos del mes</div><div class="stat-value">${{ number_format((float) $stats['revenue'], 0, ',', '.') }}</div></div>
    <div class="kpi"><div class="stat-label">Pedidos hoy</div><div class="stat-value">{{ $stats['orders'] }}</div></div>
    <div class="kpi"><div class="stat-label">Solicitudes pendientes</div><div class="stat-value">{{ $stats['plan_requests_pending'] ?? 0 }}</div></div>
</div>

<div class="spacer"></div>

<div class="quick-grid">
    <a class="quick-card" href="{{ route('admin.businesses.create') }}">
        <strong>Crear negocio</strong>
        <span>Alta guiada con URL automática, plan y dueño.</span>
    </a>
    <a class="quick-card" href="{{ route('admin.tenants.index') }}">
        <strong>Negocios</strong>
        <span>Renovar, conectar WhatsApp, impersonar o suspender.</span>
    </a>
    <a class="quick-card" href="{{ route('admin.plans.index') }}">
        <strong>Planes</strong>
        <span>Precios, descuentos, l��mites y bot de IA.</span>
    </a>
    <a class="quick-card" href="{{ route('admin.plan_requests.index') }}">
        <strong>Solicitudes de planes</strong>
        <span>Revisa solicitudes, cuentas piloto y contacta por WhatsApp.</span>
    </a>
</div>

@if($recent->isNotEmpty())
    <div class="spacer"></div>
    <div class="card">
        <h2 class="section-title">Últimos negocios</h2>
        <div class="list">
            @foreach($recent as $business)
                <div class="list-item">
                    <div style="min-width:0">
                        <strong>{{ $business->name }}</strong>
                        <div class="small muted">{{ $business->slug }}</div>
                    </div>
                    <a class="btn btn-secondary" href="{{ route('admin.tenants.index') }}">Ver</a>
                </div>
            @endforeach
        </div>
    </div>
@endif
@endsection
