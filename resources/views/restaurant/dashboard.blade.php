@extends('layouts.app')
@section('title','Inicio')
@section('content')
<div class="topbar"><div class="brand"><div class="brand-mark">{{ strtoupper(substr($restaurant->business->name,0,1)) }}</div><div><div class="small muted">Buenos días,</div><div class="brand-title">{{ $restaurant->business->name }}</div></div></div><span class="status-pill open"><span class="dot"></span>{{ $restaurant->status==='open'?'Abierto':'Cerrado' }}</span></div>
<div class="hero">
 @if($restaurant->cover_path)<img src="{{ asset('storage/'.$restaurant->cover_path) }}" alt="Portada">@endif
 <div class="hero-content"><span class="eyebrow">Tu negocio, de un vistazo</span><h1>{{ $restaurant->business->name }}</h1><p>Pedidos, ventas y operación en un solo lugar.</p></div>
</div>
<div class="grid stats-grid">
 <div class="card stat"><div class="stat-label">Pedidos nuevos</div><div class="stat-value">{{ $stats['new_orders'] }}</div><div class="trend {{ $stats['new_orders']?'down':'up' }}">{{ $stats['new_orders']?'Requieren atención':'Todo al día' }}</div></div>
 <div class="card stat"><div class="stat-label">Ventas de hoy</div><div class="stat-value">${{ number_format($stats['sales'],0,',','.') }}</div><div class="trend {{ $stats['sales_pct']>=0?'up':'down' }}">{{ $stats['sales_pct']>=0?'↑':'↓' }} {{ abs($stats['sales_pct']) }}% vs. ayer</div></div>
 <div class="card stat"><div class="stat-label">Pedidos de hoy</div><div class="stat-value">{{ $stats['orders'] }}</div><div class="trend {{ $stats['orders_pct']>=0?'up':'down' }}">{{ $stats['orders_pct']>=0?'↑':'↓' }} {{ abs($stats['orders_pct']) }}%</div></div>
 <div class="card stat"><div class="stat-label">Promedio por pedido</div><div class="stat-value">${{ number_format($stats['avg'],0,',','.') }}</div><div class="trend {{ $stats['avg_pct']>=0?'up':'down' }}">{{ $stats['avg_pct']>=0?'↑':'↓' }} {{ abs($stats['avg_pct']) }}%</div></div>
</div>
@if(($pendingCombos ?? 0) > 0)
<div class="spacer"></div>
<div class="card" style="border-left:4px solid #f0ad4e">
 <div class="inline" style="justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
  <div>
   <strong>{{ $pendingCombos }} {{ $pendingCombos === 1 ? 'combo pendiente' : 'combos pendientes' }} de revisión</strong>
   <div class="small muted">Revisa el precio y el descuento, y apruébalos antes de mostrarlos al cliente.</div>
  </div>
  <a class="btn btn-primary" href="{{ route('restaurant.combos') }}">Revisar combos</a>
 </div>
</div>
@endif
<div class="spacer"></div>
<div class="quick">
    <a class="btn btn-primary" href="{{ route('restaurant.operations.orders') }}">Ver pedidos</a>
    @if(auth()->user()->hasRole('owner'))
        <a class="btn btn-secondary" href="{{ route('restaurant.combos') }}">Combos</a>
        <a class="btn btn-secondary" href="{{ route('restaurant.promotions') }}">Promociones</a>
    @endif
    @if(auth()->user()->hasRole('owner','cashier'))
        <a class="btn btn-secondary" href="{{ route('restaurant.products') }}">Editar menú</a>
    @endif
    @if(auth()->user()->hasRole('owner'))
        <a class="btn btn-secondary" href="{{ route('restaurant.sales') }}">Ver ventas</a>
    @endif
</div>
<div class="spacer"></div>
<div class="card"><div class="inline" style="justify-content:space-between"><h2 class="section-title">Resumen de hoy</h2><span class="small muted">Actualizado ahora</span></div>
 <div class="list">
  <div class="list-item"><div><div class="small muted">Producto más vendido</div><strong>{{ $stats['top_product']?->name ?? 'Aún sin ventas' }}</strong></div><div class="price">{{ $stats['top_product']?->qty ?? 0 }} pedidos</div></div>
  <div class="list-item"><div><div class="small muted">Hora más activa</div><strong>@if($stats['top_hour']){{ str_pad($stats['top_hour']['hour'],2,'0',STR_PAD_LEFT) }}:00 – {{ str_pad(($stats['top_hour']['hour']+1)%24,2,'0',STR_PAD_LEFT) }}:00 @else Sin datos @endif</strong></div><div class="small muted">{{ $stats['top_hour']['count'] ?? 0 }} pedidos</div></div>
  <div class="list-item"><div><div class="small muted">Accesos al menú</div><strong>NFC {{ $stats['channels']['nfc'] }}%</strong></div><div><strong>QR {{ $stats['channels']['qr'] }}%</strong></div></div>
 </div>
</div>
@endsection