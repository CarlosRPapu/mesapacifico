@extends('layouts.app')
@section('title','Cierre del día')

@push('head')
<style>
.closing-hero{display:grid;gap:6px}
.closing-kpis{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
.closing-kpi{padding:14px;border-radius:17px;background:#0f1c19;border:1px solid var(--line);min-width:0}
.closing-kpi .stat-label{font-size:.76rem;color:var(--muted)}
.closing-kpi .stat-value{font-size:1.25rem;font-weight:900;margin:4px 0 0;color:var(--gold);word-break:break-word}
.closing-row{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.closing-counts{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
.closing-count{padding:12px;border-radius:15px;border:1px solid var(--line);background:#0f1c19;min-width:0}
.closing-count .n{font-size:1.4rem;font-weight:900;line-height:1}
.closing-count.review{border-color:#7c3437;background:#2a1618}
.closing-count.review .n{color:#ffb4b7}
.closing-count.cancelled .n{color:#ffb4b7}
.closing-count.confirmed .n{color:#a5efc7}
.closing-note{font-size:.78rem;color:var(--muted);line-height:1.4}
.closing-actions{display:flex;gap:8px;flex-wrap:wrap}
@media(max-width:480px){.closing-kpis{grid-template-columns:1fr 1fr}.closing-counts{grid-template-columns:1fr}}
</style>
@endpush

@section('content')
@php($money = fn ($value) => number_format((float) $value, 0, ',', '.'))
@php($isToday = $date->isToday())
@php($isOwner = auth()->user()->hasRole('owner'))
@php($canRestock = auth()->user()->hasRole('owner','cashier'))
@php($prevDate = $date->copy()->subDay()->toDateString())
@php($nextDate = $date->copy()->addDay()->toDateString())

<div class="topbar">
    <div>
        <div class="eyebrow">Caja</div>
        <h1 class="page-title">Cierre del día</h1>
        <div class="small muted">{{ $isToday ? 'Hoy' : $date->format('d/m/Y') }} · {{ $restaurant->business?->name ?? 'Tu restaurante' }}</div>
    </div>
    <a class="btn btn-secondary" href="{{ route('restaurant.operations.orders', ['date' => $date->toDateString()]) }}">Ver pedidos</a>
</div>

<div class="card closing-hero">
    @if($isOwner)
    <form method="get" action="{{ route('restaurant.closing') }}" class="closing-row">
        <label style="flex:1 1 190px;min-width:0">
            <span class="label">Fecha del cierre</span>
            <input class="input" type="date" name="date" value="{{ $date->toDateString() }}" max="{{ now()->toDateString() }}">
        </label>
        <div class="closing-actions" style="align-items:flex-end">
            <button class="btn btn-primary" type="submit">Ver cierre</button>
            <a class="btn btn-secondary" href="{{ route('restaurant.closing', ['date' => $prevDate]) }}" aria-label="Día anterior">←</a>
            @unless($isToday)
                <a class="btn btn-secondary" href="{{ route('restaurant.closing', ['date' => $nextDate]) }}" aria-label="Día siguiente">→</a>
                <a class="btn btn-ghost" href="{{ route('restaurant.closing') }}">Hoy</a>
            @endunless
        </div>
    </form>
    @else
    <div class="closing-row">
        <div>
            <div class="small muted">Cierre de caja del día actual</div>
            <strong>{{ $date->format('d/m/Y') }}</strong>
        </div>
        <span class="small muted">Solo se muestra el día en curso.</span>
    </div>
    @endif
</div>

<div class="spacer"></div>

<div class="closing-kpis">
    <div class="closing-kpi">
        <div class="stat-label">Total vendido</div>
        <div class="stat-value">${{ $money($closing['total_sold']) }}</div>
    </div>
    <div class="closing-kpi">
        <div class="stat-label">Efectivo</div>
        <div class="stat-value">${{ $money($closing['cash']) }}</div>
    </div>
    <div class="closing-kpi">
        <div class="stat-label">Transferencia</div>
        <div class="stat-value">${{ $money($closing['transfer']) }}</div>
    </div>
</div>

<div class="spacer"></div>

<div class="card">
    <h2 class="section-title">Recaudación</h2>
    <div class="list">
        <div class="list-item">
            <span>Total general vendido</span>
            <strong class="price">${{ $money($closing['total_sold']) }}</strong>
        </div>
        <div class="list-item">
            <span>Subtotal en efectivo</span>
            <strong class="price">${{ $money($closing['cash']) }}</strong>
        </div>
        <div class="list-item">
            <span>Subtotal en transferencia</span>
            <strong class="price">${{ $money($closing['transfer']) }}</strong>
        </div>
        @if($closing['other'] > 0)
            <div class="list-item">
                <span>Otros / sin método de pago</span>
                <strong class="price">${{ $money($closing['other']) }}</strong>
            </div>
        @endif
        <div class="list-item">
            <span>Recaudado por domicilios / envíos</span>
            <strong class="price">${{ $money($closing['delivery_fees']) }}</strong>
        </div>
    </div>
    <p class="closing-note" style="margin:10px 0 0">Los envíos se cuentan aparte del total de ventas; el total vendido no incluye cancelados ni pedidos en revisión.</p>
</div>

<div class="spacer"></div>

<div class="card">
    <div class="closing-row" style="margin-bottom:10px">
        <h2 class="section-title" style="margin:0">Pedidos del día</h2>
        <span class="small muted">{{ $closing['orders_total'] }} {{ $closing['orders_total'] === 1 ? 'pedido' : 'pedidos' }} en total</span>
    </div>
    <div class="closing-counts">
        <div class="closing-count confirmed">
            <div class="n">{{ $closing['confirmed'] }}</div>
            <div class="small muted">Entregados / confirmados</div>
        </div>
        <div class="closing-count cancelled">
            <div class="n">{{ $closing['cancelled'] }}</div>
            <div class="small muted">Cancelados</div>
        </div>
        <div class="closing-count review">
            <div class="n">{{ $closing['review'] }}</div>
            <div class="small muted">En revisión</div>
        </div>
    </div>
    @if($closing['review'] > 0)
        <p class="closing-note" style="margin:12px 0 0">
            Hay {{ $closing['review'] }} {{ $closing['review'] === 1 ? 'pedido pendiente' : 'pedidos pendientes' }} de validar.
            <a href="{{ route('restaurant.operations.orders', ['status' => 'new', 'date' => $date->toDateString()]) }}">Revisarlos ahora</a>.
        </p>
    @endif
</div>

@if($canRestock)
    <div class="spacer"></div>
    <div class="card">
        <div class="closing-row" style="margin-bottom:10px">
            <h2 class="section-title" style="margin:0">Abrir turno rápido</h2>
            <span class="small muted">Sin editar plato por plato</span>
        </div>
        <p class="closing-note" style="margin:0 0 12px">Reactiva de una vez los platos agotados y reinicia el stock del día (queda sin control de cantidad).</p>
        <div class="closing-actions">
            <form method="post" action="{{ route('restaurant.products.reactivate') }}" onsubmit="return confirm('¿Reactivar todos los platos agotados y limpiar el stock del día?');">
                @csrf @method('PATCH')
                <button class="btn btn-primary" type="submit">Reactivar agotados</button>
            </form>
            <a class="btn btn-secondary" href="{{ route('restaurant.products') }}">Ir al menú</a>
        </div>
    </div>
@endif
@endsection
