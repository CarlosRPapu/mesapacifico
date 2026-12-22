@extends('layouts.app')

@section('title', 'Cuenta de mesa')

@push('head')
<style>
.bill-root{display:grid;gap:14px}
.bill-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:16px 18px;border-radius:22px;background:linear-gradient(180deg,rgba(19,33,30,.96),rgba(12,24,22,.98));border:1px solid var(--line);box-shadow:0 12px 32px rgba(0,0,0,.16)}
.bill-title{margin:0;font-size:1.45rem;line-height:1.05;font-weight:900;letter-spacing:-.03em}
.bill-round{border:1px solid var(--line);border-radius:18px;background:linear-gradient(180deg,rgba(19,33,30,.98),rgba(12,24,22,.98));padding:14px 15px;display:grid;gap:10px}
.bill-round-head{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
.bill-round-head strong{font-size:1.02rem;font-weight:900}
.bill-items{display:grid;gap:7px;padding-top:8px;border-top:1px solid var(--line)}
.bill-item{display:grid;grid-template-columns:auto minmax(0,1fr) auto;gap:9px;font-size:.9rem}
.bill-item .qty{font-weight:900;color:var(--gold);min-width:28px}
.bill-item .name{font-weight:700}
.bill-item .name small{display:block;color:#f0c78d;font-weight:600;margin-top:1px}
.bill-item .price{font-weight:800;white-space:nowrap}
.bill-total{display:flex;justify-content:space-between;gap:12px;padding:16px 18px;border-radius:18px;border:1px solid #2b6b48;background:linear-gradient(180deg,#123d2a,#0d2119);font-weight:900;font-size:1.1rem;color:#e6fff1}
.bill-total span:last-child{color:#a5efc7}
.bill-meta{display:flex;gap:8px;flex-wrap:wrap}
.bill-chip{display:inline-flex;gap:6px;align-items:center;padding:6px 10px;border-radius:999px;background:#0f1c19;border:1px solid var(--line);font-size:.74rem;font-weight:800;color:var(--muted)}
.bill-chip strong{color:var(--text)}
@media(max-width:480px){.bill-head{padding:14px}.bill-head .btn{flex:1 1 auto}}
</style>
@endpush

@section('content')
@php($money = fn ($value) => '$'.number_format((float) $value, 0, ',', '.'))
@php($labels = ['pending' => 'Pendiente', 'printed' => 'Impresa', 'preparing' => 'En preparación', 'ready' => 'Lista', 'served' => 'Servida', 'cancelled' => 'Cancelada'])
<div class="bill-root">
    <header class="bill-head">
        <div>
            <div class="eyebrow">Cierre de mesa</div>
            <h1 class="bill-title">{{ $table->name }}</h1>
            <div class="small muted">{{ $restaurant->business?->name }} · Sesión #{{ $session->id }} · abierta {{ $session->opened_at?->format('d/m/Y H:i') }}</div>
        </div>
        <div class="inline">
            <a class="btn btn-secondary" href="{{ route('restaurant.kds.index') }}">Volver a cocina</a>
            <a class="btn btn-secondary" href="{{ route('restaurant.operations.orders') }}">Ver pedidos</a>
        </div>
    </header>

    <div class="bill-meta">
        <span class="bill-chip">Rondas: <strong>{{ $account['rounds_count'] }}</strong></span>
        <span class="bill-chip">Activas: <strong>{{ $account['active_rounds_count'] }}</strong></span>
        <span class="bill-chip">Estado sesión: <strong>{{ $session->isOpen() ? 'Abierta' : 'Cerrada' }}</strong></span>
    </div>

    @forelse($rounds as $round)
        <section class="bill-round">
            <div class="bill-round-head">
                <strong>{{ $round->fullLabel() }} <span class="small muted">({{ $round->roundLabel() }})</span></strong>
                <div class="inline">
                    <span class="badge {{ $round->status === 'served' ? 'delivered' : ($round->status === 'ready' ? 'ready' : ($round->status === 'cancelled' ? 'pending' : 'preparing')) }}">{{ $labels[$round->status] ?? ucfirst($round->status) }}</span>
                    <span class="small muted">{{ $round->created_at?->format('H:i') }} · {{ $round->originLabel() }}</span>
                </div>
            </div>
            <div class="small muted">
                @if($round->diner_alias) Comensal: {{ $round->diner_alias }} · @endif
                @if($round->order) Pedido {{ $round->order->order_number }} · @endif
                {{ $round->notes ?: 'Sin nota general' }}
            </div>
            <div class="bill-items">
                @foreach($round->items as $item)
                    <div class="bill-item">
                        <span class="qty">{{ $item->quantity }}×</span>
                        <span class="name">
                            {{ $item->product_name }}
                            @php($modifierText = $item->modifierText())
                            @if($modifierText !== '')
                                <small>Modificadores: {{ $modifierText }}</small>
                            @endif
                            @if($item->notes)
                                <small>Nota: {{ $item->notes }}</small>
                            @endif
                        </span>
                        @if($canViewMoney)
                            <span class="price">{{ $money($item->subtotal) }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
            @if($canViewMoney)
                <div class="inline" style="justify-content:space-between">
                    <span class="small muted">Subtotal {{ $money($round->subtotal) }} @if((float) $round->discount_total > 0) · Descuento {{ $money($round->discount_total) }} @endif</span>
                    <strong style="color:var(--gold)">Total ronda {{ $money($round->total) }}</strong>
                </div>
            @endif
        </section>
    @empty
        <div class="empty">Esta mesa aún no tiene rondas activas.</div>
    @endforelse

    @if($canViewMoney)
        <div class="bill-total">
            <span>Total acumulado de la mesa</span>
            <span>{{ $money($account['total']) }}</span>
        </div>
        @if((float) $account['discount_total'] > 0)
            <div class="small muted" style="text-align:right">Subtotal {{ $money($account['subtotal']) }} · Descuentos {{ $money($account['discount_total']) }}</div>
        @endif
    @endif
</div>
@endsection
