@extends('layouts.app')
@section('title','Pedidos')
@section('content')
<div data-orders-root data-pending="{{ $orders->where('status','pending')->count() }}">
    <div class="topbar">
        <div>
            <div class="eyebrow">Operación</div>
            <h1 class="page-title">Pedidos</h1>
        </div>
        <div class="badge pending"><span data-pending-count>{{ $orders->where('status','pending')->count() }}</span> nuevos</div>
    </div>
    <div class="tabs" role="tablist" aria-label="Filtrar pedidos"><button class="tab active" type="button" data-order-filter="active" aria-pressed="true">Activos</button><button class="tab" type="button" data-order-filter="pending" aria-pressed="false">Nuevos {{ $orders->where('status','pending')->count() }}</button><button class="tab" type="button" data-order-filter="preparing" aria-pressed="false">Preparando {{ $orders->whereIn('status',['accepted','preparing'])->count() }}</button><button class="tab" type="button" data-order-filter="ready" aria-pressed="false">Listos {{ $orders->where('status','ready')->count() }}</button></div>
    <div class="list" data-order-list>
        <div class="card empty hide" data-filter-empty>No hay pedidos en este estado.</div>
        @forelse($orders as $order)
        @php($displayStatus = $order->status === 'accepted' ? 'preparing' : $order->status)
        <div class="card order-card" data-order-card data-status="{{ $displayStatus }}">
            <div class="order-head">
                <div>
                    <div class="order-title">{{ $order->table?->name ?? 'Pedido directo' }}</div>
                    <div class="small muted">{{ $order->order_number }} · {{ $order->created_at->format('g:i a') }}</div>
                </div><span class="badge {{ $displayStatus }}">{{ $displayStatus === 'pending' ? 'Nuevo' : ($displayStatus === 'preparing' ? 'En preparación' : ($displayStatus === 'ready' ? 'Listo' : ($displayStatus === 'delivered' ? 'Entregado' : ucfirst($displayStatus)))) }}</span>
            </div>
            <div class="order-lines">@foreach($order->items as $item)<div class="order-line"><span>{{ $item->quantity }} × {{ $item->product_name }}</span><strong>${{ number_format($item->line_total,0,',','.') }}</strong></div>@endforeach</div>
            @if($order->notes)<div class="order-note"><span>Nota general</span><strong>{{ $order->notes }}</strong></div>@endif
            <div class="inline" style="justify-content:space-between"><strong>Total: ${{ number_format($order->total,0,',','.') }}</strong><span class="small muted">Estimado {{ $order->eta_min }}–{{ $order->eta_max }} min</span></div>
            <form data-eta-form method="post" action="{{ route('restaurant.orders.update',$order) }}">@csrf @method('PATCH')
                <input type="hidden" name="eta_min" value="{{ $order->eta_min }}"><input type="hidden" name="eta_max" value="{{ $order->eta_max }}">
                @if($order->status==='pending')<div class="eta-row"><span class="small muted" style="align-self:center">Ajustar tiempo:</span>@foreach([15,20,30,40] as $m)<button class="eta-btn" type="button" data-eta="{{ $m }}">{{ $m }} min</button>@endforeach</div>
                <div class="spacer"></div>
                <div class="order-actions"><button class="btn btn-primary" name="status" value="preparing">Aceptar pedido</button>@if(auth()->user()->hasRole('owner','cashier','kitchen'))<button class="btn btn-danger" name="status" value="cancelled">Cancelar</button>@endif</div>
                @elseif(in_array($order->status,['accepted','preparing'],true))<div class="order-actions"><button class="btn btn-primary" name="status" value="ready">Marcar listo</button></div>
                @elseif($order->status==='ready')<div class="order-actions">@if(auth()->user()->hasRole('owner','cashier','waiter'))<button class="btn btn-primary" name="status" value="delivered">Entregado</button>@endif @if(auth()->user()->hasRole('owner','cashier'))<button class="btn btn-secondary" name="status" value="paid">Entregado y pagado</button>@endif @if(auth()->user()->hasRole('kitchen'))<span class="small muted">Listo para entregar.</span>@endif</div>@elseif($order->status==='delivered')<div class="order-actions">@if(auth()->user()->hasRole('owner','cashier'))<button class="btn btn-primary" name="status" value="paid">Marcar pagado</button>@else<span class="small muted">Esperando confirmación de pago.</span>@endif</div>@endif
            </form>
        </div>
        @empty <div class="card empty">No hay pedidos activos.</div>@endforelse
    </div>
</div>
@endsection
@push('scripts')
@php($ordersJsV = @filemtime(public_path('js/orders.js')) ?: '1')
<script src="{{ asset('js/orders.js') }}?v={{ $ordersJsV }}" defer></script>
@endpush