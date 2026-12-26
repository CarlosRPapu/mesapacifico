@extends('layouts.app')
@section('title','Operación · Pedidos')

@push('head')
<style>
/* ===================== Pedidos · tablero limpio ===================== */
.orders-root{--edge:var(--line);display:grid;gap:14px}

/* --- Encabezado: título/contador a la izquierda, controles a la derecha --- */
.orders-header{display:grid;gap:10px;padding:15px 18px;background:linear-gradient(180deg,rgba(19,33,30,.92),rgba(12,24,22,.97));border:1px solid var(--edge);border-radius:22px;box-shadow:0 12px 32px rgba(0,0,0,.16)}
.orders-headline{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap}
.orders-heading{display:flex;flex-direction:column;gap:5px;min-width:0}
.orders-heading .eyebrow{line-height:1}
.orders-title-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.orders-title{font-size:1.45rem;line-height:1;margin:0;letter-spacing:-.03em;font-weight:900}
.orders-head-actions{display:flex;align-items:center;gap:9px;flex-wrap:wrap;justify-content:flex-end}
.live-status{display:inline-flex;align-items:center;gap:7px;font-size:.74rem;font-weight:700;color:var(--muted);padding:6px 10px;border-radius:999px;background:#0e1b18;border:1px solid var(--edge);white-space:nowrap}
.live-dot{width:7px;height:7px;border-radius:50%;background:var(--ok);box-shadow:0 0 0 4px rgba(53,199,125,.12);flex:0 0 auto}
.orders-root.is-offline .live-status{color:#f0b26b;border-color:rgba(240,178,107,.45);background:#241a10}
.orders-root.is-offline .live-dot{background:#f0b26b;box-shadow:0 0 0 4px rgba(240,178,107,.16)}

/* Interruptor de aviso sonoro (compacto, estado en localStorage) */
.sound-toggle{display:inline-flex;align-items:center;gap:7px;min-height:40px;padding:6px 12px;border-radius:999px;border:1px solid var(--edge);background:#0f1c19;color:var(--text);font-weight:800;font-size:.78rem;cursor:pointer;transition:border-color .18s ease,background-color .18s ease,color .18s ease}
.sound-toggle:hover{border-color:#2a5a4f}
.sound-toggle:focus-visible{outline:3px solid rgba(223,192,122,.28);outline-offset:2px}
.sound-toggle .sound-icon{display:inline-flex;color:var(--gold)}
.sound-toggle .icon-bell-off{display:none}
.sound-toggle.is-muted{color:var(--muted);background:#101a18}
.sound-toggle.is-muted .sound-icon{color:#ffb4b7}
.sound-toggle.is-muted .icon-bell{display:none}
.sound-toggle.is-muted .icon-bell-off{display:inline}
.sound-label{white-space:nowrap}

/* Interruptor de servicio (se conserva la clase para compatibilidad) */
.service-toggle-form{display:inline-flex;margin:0}
.service-toggle{display:inline-flex;align-items:center;gap:9px;border:1px solid var(--edge);background:#0f1c19;border-radius:999px;padding:5px 13px 5px 6px;min-height:40px;cursor:pointer;color:var(--text);font-weight:800;font-size:.8rem;transition:border-color .18s ease,background-color .18s ease}
.service-toggle:hover{border-color:#2a5a4f}
.service-toggle:focus-visible{outline:3px solid rgba(223,192,122,.28);outline-offset:2px}
.toggle-track{position:relative;width:38px;height:22px;border-radius:999px;background:#123d2a;transition:background-color .18s ease;flex:0 0 auto}
.toggle-knob{position:absolute;top:3px;left:3px;width:16px;height:16px;border-radius:50%;background:#a5efc7;box-shadow:0 1px 3px rgba(0,0,0,.35);transition:transform .18s ease,background-color .18s ease}
.service-toggle.is-off .toggle-track{background:#4a2021}
.service-toggle.is-off .toggle-knob{transform:translateX(16px);background:#ffb4b7}
.toggle-text{white-space:nowrap}
.toggle-source{font-size:.6rem;font-weight:800;text-transform:uppercase;letter-spacing:.05em;color:var(--muted);background:#13231f;border:1px solid var(--edge);border-radius:999px;padding:2px 6px}
.service-toggle.is-off .toggle-source{color:#ffb4b7;border-color:#5a2a2d;background:#2a1618}
.service-pause-note{display:flex;align-items:center;gap:8px;font-size:.78rem;font-weight:700;color:#ffd0d2;background:#3a1b1d;border:1px solid #632e31;border-radius:12px;padding:8px 11px}
.service-pause-dot{width:8px;height:8px;border-radius:50%;background:#ef5d62;box-shadow:0 0 0 4px rgba(239,93,98,.14);flex:0 0 auto}

/* --- Barra de herramientas: pestañas a la izquierda, controles a la derecha --- */
.orders-toolbar{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
.orders-toolbar .tabs{margin:0;flex:1 1 auto}
.orders-toolbar-tools{display:flex;align-items:center;gap:8px;flex-wrap:wrap;justify-content:flex-end}
.tool-pop{position:relative}
.tool-pop>summary{list-style:none;cursor:pointer;display:inline-flex;align-items:center;gap:8px;padding:9px 13px;border-radius:999px;border:1px solid var(--edge);background:#0f1c19;color:var(--text);font-weight:800;font-size:.8rem;min-height:40px;transition:border-color .18s ease,background-color .18s ease}
.tool-pop>summary::-webkit-details-marker{display:none}
.tool-pop>summary:hover{border-color:#2a5a4f}
.tool-pop>summary:focus-visible{outline:3px solid rgba(223,192,122,.28);outline-offset:2px}
.tool-pop[open]>summary{border-color:#2a5a4f;background:#142824}
.pop-caret{font-size:.62rem;color:var(--muted);transition:transform .18s ease}
.tool-pop[open] .pop-caret{transform:rotate(180deg)}
.pop-panel{position:absolute;right:0;top:calc(100% + 8px);z-index:25;width:min(360px,86vw);padding:14px;background:#0d1816;border:1px solid var(--edge);border-radius:18px;box-shadow:0 24px 60px rgba(0,0,0,.5);display:grid;gap:12px}
.pop-panel h3{margin:0;font-size:.82rem;font-weight:800;color:var(--gold)}
.pop-panel .form-grid{gap:10px}
.pop-panel .quick{margin-top:2px}

/* --- Aviso compacto de revisión --- */
.orders-alert{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:11px 14px;border-radius:16px;border:1px solid #632e31;border-left:4px solid #ef5d62;background:linear-gradient(180deg,rgba(74,32,33,.5),rgba(12,24,22,.97))}
.orders-alert .alert-copy{display:grid;gap:2px;min-width:0}
.orders-alert strong{font-size:.96rem}

/* --- Lista de pedidos --- */
.orders-list{display:grid;gap:12px}
.orders-day{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin:10px 2px 0}
.orders-day:first-child{margin-top:0}
.orders-day-label{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.orders-day-total{font-weight:800;color:var(--gold);font-size:.86rem}
.status-group{display:grid;gap:10px;margin-top:4px}
.status-group-head{display:flex;align-items:center;gap:8px;margin:6px 2px 0}
.status-group-head .bar{width:4px;height:16px;border-radius:999px;background:var(--edge)}
.status-group.review .bar{background:#ef5d62}
.status-group.preparing .bar{background:#e6b552}
.status-group.on_the_way .bar{background:#3bbf83}
.status-group.delivered .bar{background:#7c8d87}
.status-group.other .bar{background:#5f6c68}

/* --- Tarjeta de pedido --- */
.order-card{display:grid;gap:12px;padding:15px 16px;border-radius:18px;background:linear-gradient(180deg,rgba(19,33,30,.98),rgba(12,24,22,.98));border:1px solid var(--edge);box-shadow:0 8px 22px rgba(0,0,0,.14);transition:border-color .18s ease,transform .18s ease}
.order-card:hover{border-color:#2c4a43}
.order-card.needs-review{border-color:#7c3437;box-shadow:0 0 0 1px rgba(239,93,98,.22),0 12px 30px rgba(0,0,0,.22)}
.order-head{display:flex;justify-content:space-between;gap:14px;align-items:flex-start}
.order-identity{min-width:0;display:grid;gap:4px}
.order-title{font-size:1.12rem;font-weight:900;letter-spacing:-.01em;width:fit-content}
.order-meta{display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:.8rem;color:var(--muted)}
.order-meta .sep{opacity:.5}
.order-summary{display:flex;flex-direction:column;align-items:flex-end;gap:6px;flex:0 0 auto;text-align:right}
.order-badges{display:flex;align-items:center;gap:6px;flex-wrap:wrap;justify-content:flex-end}
.order-summary .price{font-size:1.18rem;line-height:1}
.order-card .review-pill{display:inline-flex;align-items:center;gap:6px;margin-top:2px;font-size:.7rem;font-weight:800;color:#ffd0d2}
.order-card .review-pill::before{content:"";width:7px;height:7px;border-radius:50%;background:#ef5d62;animation:new-order-pulse 1.6s ease infinite}
.order-actions{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;border-top:1px solid var(--edge);padding-top:12px}
.order-actions-form{display:flex;gap:8px;flex-wrap:wrap;align-items:center;min-width:0}
.order-actions .btn{min-height:40px;padding:9px 14px}
.order-detail{margin-left:auto}
.order-proof-feedback{font-size:.78rem;font-weight:800;color:var(--ok)}

/* --- Modal rápido de comprobante: validar sin salir de la lista --- */
.proof-modal{width:min(640px,calc(100% - 24px))}
.proof-modal-head{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:12px}
.proof-modal-head h3{margin:0;font-size:1.02rem}
.proof-preview{display:grid;place-items:center;background:#081210;border:1px solid var(--edge);border-radius:16px;overflow:hidden;min-height:160px;max-height:60vh}
.proof-preview img{display:block;max-width:100%;max-height:60vh;object-fit:contain}
.proof-modal .form-grid{margin-top:12px}

/* --- Paginación --- */
.orders-pager{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}

/* --- Toast de nuevos pedidos --- */
.orders-root.has-new-order .js-pending-badge{animation:new-order-pulse .9s ease}
.new-orders-toast{position:fixed;left:50%;transform:translateX(-50%);bottom:84px;z-index:40;display:flex;align-items:center;gap:12px;padding:12px 14px;border-radius:16px;background:#123d2a;border:1px solid #245b41;color:#d6ffe6;box-shadow:0 14px 40px rgba(0,0,0,.4)}
.new-orders-toast[hidden]{display:none}

@media(min-width:980px){.new-orders-toast{bottom:20px}}
@media(max-width:640px){
    .orders-toolbar{align-items:stretch}
    .orders-toolbar .tabs{order:1;width:100%}
    .orders-toolbar-tools{order:2;width:100%;justify-content:flex-start}
    .tool-pop{flex:1 1 auto}
    .tool-pop>summary{width:100%;justify-content:space-between}
    .pop-panel{position:static;width:100%;margin-top:8px;box-shadow:none}
    .orders-head-actions{width:100%;justify-content:flex-start}
    .live-status{order:-1}
    .sound-toggle{flex:1 1 auto;justify-content:center}
    .order-actions .btn{flex:1 1 auto}
    .order-detail{flex:1 1 auto;margin-left:0}
}
@media(prefers-reduced-motion:reduce){
    .order-card .review-pill::before,.orders-root.has-new-order .js-pending-badge{animation:none}
    .order-card,.tool-pop>summary,.pop-caret,.service-toggle{transition:none}
}
</style>
@endpush

@section('content')
@php($canViewMoney = $canViewMoney ?? auth()->user()->canViewFinance())
@php($isWaiter = $isWaiter ?? auth()->user()->isWaiter())
@php($canBrowseHistory = $canBrowseHistory ?? auth()->user()->isOwner())
@php($reception=$restaurant->orderReceptionState())
@php($sourceLabel=match($reception['source']){'manual'=>'Manual','schedule'=>'Horario','service'=>'Servicio','status'=>'Cerrado',default=>'Horario'})
@php($labels=['pending'=>'Nuevo','accepted'=>'Aceptado','preparing'=>'En preparación','ready'=>'Listo','delivered'=>'Entregado','paid'=>'Pagado','cancelled'=>'Cancelado'])
@php($bucketMeta=[
    'review'=>['label'=>'En revisión / Pendiente','badge'=>'pending','hint'=>'Requiere validación'],
    'preparing'=>['label'=>'En preparación','badge'=>'preparing','hint'=>'En cocina'],
    'on_the_way'=>['label'=>'En camino','badge'=>'ready','hint'=>'Listos / en reparto'],
    'delivered'=>['label'=>'Entregado','badge'=>'delivered','hint'=>'Cerrados'],
    'other'=>['label'=>'Cancelados','badge'=>'delivered','hint'=>'Sin acción'],
])
@php($bucketOf=fn($status)=>match($status){
    'pending'=>'review',
    'accepted','preparing'=>'preparing',
    'ready'=>'on_the_way',
    'delivered','paid'=>'delivered',
    default=>'other',
})
@php($grouped=$orders->getCollection()->groupBy(fn($order)=>$order->created_at->toDateString()))
@php($tabLinks=['all'=>'Todos','new'=>'Nuevos','preparing'=>'En preparación','ready'=>'En camino / Listos'])
@php($tabCounts=['all'=>array_sum($bucketCounts),'new'=>$bucketCounts['review'],'preparing'=>$bucketCounts['preparing'],'ready'=>$bucketCounts['on_the_way']+$bucketCounts['delivered']])
@php($dateForLinks=$allDates ? 'all' : $selectedDate?->toDateString())
@php($quickQuery=array_filter(['search'=>$search,'status'=>$statusFilter!=='all'?$statusFilter:null]))

<div class="orders-root" data-orders-root data-pending="{{ $pending }}" data-latest-order-id="{{ $latestOrderId }}" data-latest-update="{{ $latestOrderUpdate }}" data-reception-state="{{ $reception['state'] }}" data-reception-source="{{ $reception['source'] }}" data-poll-url="{{ route('restaurant.orders.poll', array_filter(['date' => $dateForLinks])) }}">

    {{-- Fila 1: título + contador a la izquierda, controles operativos a la derecha --}}
    <header class="orders-header">
        <div class="orders-headline">
            <div class="orders-heading">
                <div class="eyebrow">Operación</div>
                <div class="orders-title-row">
                    <h1 class="orders-title">Pedidos</h1>
                    <span class="badge pending js-pending-badge"><span data-pending-count>{{ $pending }}</span> nuevos</span>
                </div>
            </div>
            <div class="orders-head-actions">
                <span class="live-status" aria-live="polite"><span class="live-dot" aria-hidden="true"></span><span id="live-status">Actualización automática activa</span></span>

                <button class="sound-toggle is-on" type="button" id="sound-toggle" aria-pressed="true" title="Silenciar aviso sonoro de pedidos nuevos">
                    <span class="sound-icon" aria-hidden="true">
                        <svg class="icon-bell" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                        <svg class="icon-bell-off" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/><line x1="2" y1="2" x2="22" y2="22"/></svg>
                    </span>
                    <span class="sound-label" data-sound-label>Sonido</span>
                </button>

                @if(in_array(auth()->user()->role, ['owner', 'cashier'], true))
                    <form method="post" action="{{ route('restaurant.orders_pause') }}" class="service-toggle-form">
                        @csrf @method('PATCH')
                        <input type="hidden" name="paused" value="{{ $reception['paused'] ? 0 : 1 }}">
                        <button type="submit"
                            class="service-toggle {{ $reception['paused'] ? 'is-off' : 'is-on' }}"
                            aria-pressed="{{ $reception['paused'] ? 'false' : 'true' }}"
                            aria-label="{{ $reception['paused'] ? 'Reanudar pedidos (incluye domicilio)' : 'Pausar pedidos (incluye domicilio)' }}"
                            title="{{ $reception['paused'] ? 'Reanudar pedidos (incluye domicilio)' : 'Pausar pedidos (incluye domicilio)' }}">
                            <span class="toggle-track" aria-hidden="true"><span class="toggle-knob"></span></span>
                            <span class="toggle-text">Pedidos {{ $reception['paused'] ? 'pausados' : 'activos' }}</span>
                            <span class="toggle-source">{{ $sourceLabel }}</span>
                        </button>
                    </form>

                    <a class="btn btn-secondary" href="{{ route('restaurant.closing') }}" title="Cierre de caja y apertura rápida de turno">Cierre del día</a>
                @else
                    <span class="badge {{ $reception['paused'] ? 'pending' : 'paid' }}">Pedidos {{ $reception['paused'] ? 'pausados' : 'activos' }}</span>
                @endif
                <a class="btn btn-secondary" href="{{ route('restaurant.kds.index') }}">Pantalla cocina</a>
            </div>
        </div>

        @if($reception['paused'])
            <div class="service-pause-note" role="status">
                <span class="service-pause-dot" aria-hidden="true"></span>
                <span>
                    @if($reception['source'] === 'manual')
                        Pausa manual: no se reciben pedidos nuevos ni domicilios @if($restaurant->ordersPauseReason())· Motivo: {{ $restaurant->ordersPauseReason() }} @endif
                    @elseif($reception['state'] === 'closed')
                        Fuera de horario: no se reciben pedidos @if($reception['next_open'])· Abre {{ $reception['next_open'] }} @endif
                    @else
                        {{ $reception['label'] }}
                    @endif
                </span>
            </div>
        @endif
    </header>

    {{-- Fila 2: pestañas de estado a la izquierda, Filtros y Total del día plegables a la derecha --}}
    <div class="orders-toolbar">
        <nav class="tabs" role="tablist" aria-label="Filtrar pedidos por estado">
            @foreach($tabLinks as $tabKey => $tabLabel)
                @php($tabUrl=route('restaurant.operations.orders',array_filter(['date'=>$dateForLinks,'search'=>$search,'status'=>$tabKey])))
                <a class="tab {{ $statusFilter === $tabKey ? 'active' : '' }}" href="{{ $tabUrl }}" role="tab" @if($statusFilter === $tabKey) aria-selected="true" aria-current="page" @else aria-selected="false" @endif>{{ $tabLabel }} <span class="muted">{{ $tabCounts[$tabKey] ?? 0 }}</span></a>
            @endforeach
        </nav>

        <div class="orders-toolbar-tools">
            <details class="tool-pop" id="filtros-pedidos">
                <summary>Filtros <span class="pop-caret" aria-hidden="true">▾</span></summary>
                <div class="pop-panel">
                    <h3>Filtros de fecha y búsqueda</h3>
                    <form method="get" action="{{ route('restaurant.operations.orders') }}" class="form-grid">
                        <input type="hidden" name="status" value="{{ $statusFilter }}">
                        @if($canBrowseHistory)
                        <label>
                            <span class="label">Fecha</span>
                            <input class="input" type="date" name="date" value="{{ $allDates ? '' : $selectedDate?->toDateString() }}">
                        </label>
                        @endif
                        <label>
                            <span class="label">Buscar</span>
                            <input class="input" type="search" name="search" value="{{ $search }}" placeholder="Código, cliente o teléfono">
                        </label>
                        <div class="quick">
                            <button class="btn btn-primary" type="submit">Filtrar</button>
                            @if($canBrowseHistory)
                            <a class="btn btn-secondary" href="{{ route('restaurant.operations.orders',$quickQuery + ['date'=>now()->toDateString()]) }}">Hoy</a>
                            <a class="btn btn-secondary" href="{{ route('restaurant.operations.orders',$quickQuery + ['date'=>'all']) }}">Todas las fechas</a>
                            @endif
                            @if($search!=='')
                                <a class="btn btn-ghost" href="{{ route('restaurant.operations.orders',array_filter(['date'=>$allDates?'all':$selectedDate?->toDateString(),'status'=>$statusFilter!=='all'?$statusFilter:null])) }}">Limpiar búsqueda</a>
                            @endif
                        </div>
                    </form>
                </div>
            </details>

            @if($canViewMoney)
            <details class="tool-pop" id="resumen-hoy">
                <summary>Total del día <span class="pop-caret" aria-hidden="true">▾</span></summary>
                <div class="pop-panel">
                    <h3>Resumen del día</h3>
                    <div class="list" style="gap:8px">
                        <div class="list-item" style="padding:11px 12px">
                            <span class="small muted">Vendido en transferencia</span>
                            <strong class="price" id="summary-transfer">${{ number_format((float)$todaySummary['transfer'],0,',','.') }}</strong>
                        </div>
                        <div class="list-item" style="padding:11px 12px">
                            <span class="small muted">Vendido en efectivo</span>
                            <strong class="price" id="summary-cash">${{ number_format((float)$todaySummary['cash'],0,',','.') }}</strong>
                        </div>
                        <div class="list-item" style="padding:11px 12px">
                            <span class="small muted">Cancelados</span>
                            <strong class="price" id="summary-cancelled">${{ number_format((float)$todaySummary['cancelled'],0,',','.') }}</strong>
                        </div>
                    </div>
                    <a class="btn btn-secondary btn-block" href="{{ route('restaurant.closing') }}">Ver cierre del día completo</a>
                </div>
            </details>
            @endif
        </div>
    </div>

    @php($humanRequests = $humanRequests ?? collect())
    @if($humanRequests->isNotEmpty())
        <div class="orders-alert" role="alert" aria-live="polite">
            <div class="alert-copy">
                <div class="eyebrow">Solicitud de atención humana</div>
                <strong>{{ $humanRequests->count() === 1 ? '1 cliente solicita atención humana' : $humanRequests->count().' clientes solicitan atención humana' }}</strong>
                @foreach($humanRequests as $humanRequest)
                    @php($requestMeta = is_array($humanRequest->meta) ? $humanRequest->meta : [])
                    <span class="small muted">
                        {{ $humanRequest->created_at?->format('g:i a') }}
                        @if(! empty($requestMeta['customer_phone']))
                            · {{ $requestMeta['customer_phone'] }}
                        @endif
                        @if(! empty($requestMeta['message']))
                            · “{{ \Illuminate\Support\Str::limit((string) $requestMeta['message'], 160) }}”
                        @elseif(! empty($requestMeta['reason']))
                            · {{ \Illuminate\Support\Str::limit((string) $requestMeta['reason'], 160) }}
                        @endif
                    </span>
                @endforeach
                <span class="small muted">El cliente pidió hablar con una persona. Atiéndelo por WhatsApp y luego continúa el pedido.</span>
            </div>
        </div>
    @endif

    {{-- Aviso compacto: pedidos que requieren revisión/validación --}}
    @if(($bucketCounts['review'] ?? 0) > 0)
        <div class="orders-alert" role="status" aria-live="polite">
            <div class="alert-copy">
                <div class="eyebrow">Requieren revisión</div>
                <strong>{{ $bucketCounts['review'] }} {{ $bucketCounts['review'] === 1 ? 'pedido espera' : 'pedidos esperan' }} validación</strong>
                <span class="small muted">Confírmalos o cancélalos para que no se pasen por alto.</span>
            </div>
            <a class="btn btn-primary" href="{{ route('restaurant.operations.orders', array_filter(['date'=>$dateForLinks,'search'=>$search,'status'=>'new'])) }}">Revisar ahora</a>
        </div>
    @endif

    {{-- Pedidos: protagonistas, agrupados por día y estado --}}
    <div class="orders-list">
        @forelse($grouped as $day => $dayOrders)
            @php($summary=$daySummaries[$day] ?? ['count'=>$dayOrders->count(),'total'=>(float)$dayOrders->sum('total')])
            @php($dayDate=$dayOrders->first()->created_at)
            <div class="orders-day">
                <div class="orders-day-label">
                    <span class="eyebrow">{{ $dayDate->isToday() ? 'HOY' : 'Día' }}</span>
                    <strong>{{ $dayDate->format('d/m/Y') }}</strong>
                    <span class="small muted">{{ $summary['count'] }} {{ $summary['count']==1 ? 'pedido' : 'pedidos' }}</span>
                </div>
                @if($canViewMoney)
                <span class="orders-day-total">Total ${{ number_format((float)$summary['total'],0,',','.') }}</span>
                @endif
            </div>

            @foreach(['review','preparing','on_the_way','delivered','other'] as $bucket)
                @php($bucketOrders=$dayOrders->filter(fn($o)=>$bucketOf($o->status)===$bucket)->sortBy('created_at'))
                @if($bucketOrders->isNotEmpty())
                    @php($meta=$bucketMeta[$bucket])
                    <section class="status-group {{ $bucket }}" aria-label="{{ $meta['label'] }}">
                        <div class="status-group-head">
                            <span class="bar" aria-hidden="true"></span>
                            <span class="badge {{ $meta['badge'] }}">{{ $meta['label'] }}</span>
                            <span class="small muted">{{ $bucketOrders->count() }} · {{ $meta['hint'] }}</span>
                        </div>

                        @foreach($bucketOrders as $order)
                            @php($display=$order->status==='accepted'?'preparing':$order->status)
                            @php($next=\App\Services\OrderStatusTransitionService::allowedStatuses($order->status,auth()->user()->role))
                            @php($awaitingProofValidation=$order->hasPendingPaymentProof() && auth()->user()->canValidatePayments())
                            @php($paymentAlreadyPaid=$order->payment_status==='paid')
                            @php($actionStatuses=array_values(array_filter($next,fn($status)=>$status!=='cancelled' && !($order->status==='accepted' && $status==='preparing') && !($awaitingProofValidation && $status==='preparing') && !($paymentAlreadyPaid && $status==='paid'))))
                            @php($nextLabels=['preparing'=>$order->status==='pending'?'Aceptar pedido':'En preparación','ready'=>'Marcar listo','delivered'=>$order->order_type==='dine_in'?'Marcar servido':'Marcar entregado','paid'=>$order->status==='ready'?($order->order_type==='dine_in'?'Servido y pagado':'Entregado y pagado'):'Marcar pagado','cancelled'=>'Cancelar'])
                            <article class="order-card{{ $order->status==='pending' ? ' needs-review' : '' }}" data-order-card data-order-id="{{ $order->id }}" data-status="{{ $display }}">
                                <div class="order-head">
                                    <div class="order-identity">
                                        <a class="order-title" href="{{ route('restaurant.operations.orders.show',$order->id) }}">{{ $order->order_number }}</a>
                                        <div class="order-meta">
                                            <span>{{ $order->created_at->format('g:i a') }}</span>
                                            <span class="sep" aria-hidden="true">·</span>
                                            <span>{{ $order->order_type==='delivery' ? 'Domicilio' : ($order->table?->name ?? 'Mesa') }}</span>
                                            @if($order->order_type==='delivery' && $order->customer_name)
                                                <span class="sep" aria-hidden="true">·</span>
                                                <span>{{ $order->customer_name }}</span>
                                            @endif
                                        </div>
                                        @if($order->status==='pending')
                                            <div class="review-pill">Requiere revisión</div>
                                        @endif
                                    </div>
                                    <div class="order-summary">
                                        <div class="order-badges">
                                            <span class="badge {{ $display }}" data-status-badge>{{ $labels[$display] ?? ucfirst($display) }}</span>
                                            @if($canViewMoney && $order->payment_proof_path)
                                                <span class="badge {{ $order->payment_status==='paid' ? 'paid' : 'pending' }}" data-payment-badge>{{ $order->payment_status==='paid' ? 'Pago aprobado' : ($order->payment_status==='failed' ? 'Pago rechazado' : 'Comprobante') }}</span>
                                            @endif
                                        </div>
                                        @if($canViewMoney)
                                        <div class="price">${{ number_format((float)$order->total,0,',','.') }}</div>
                                        @endif
                                    </div>
                                </div>
                                <div class="order-actions">
                                    <form method="post" action="{{ route('restaurant.operations.orders.status',$order->id) }}" class="order-actions-form">@csrf @method('PATCH')
                                        @foreach($actionStatuses as $status)
                                            <button class="btn {{ $status==='paid'?'btn-secondary':'btn-primary' }}" name="status" value="{{ $status }}">{{ $nextLabels[$status] ?? ucfirst($status) }}</button>
                                        @endforeach
                                        @if(in_array('cancelled',$next,true))
                                            <button class="btn btn-danger" type="button" onclick="document.getElementById('cancel-{{ $order->id }}').showModal()">Cancelar</button>
                                        @endif
                                    </form>
                                    @if($order->hasPendingPaymentProof() && auth()->user()->canValidatePayments())
                                        <button class="btn btn-primary order-proof" type="button" data-proof-open data-proof-target="proof-{{ $order->id }}">Validar comprobante</button>
                                    @endif
                                    <span class="order-proof-feedback" data-proof-feedback hidden></span>
                                    <a class="btn btn-secondary order-detail" href="{{ route('restaurant.operations.orders.show',$order->id) }}">Detalle</a>
                                </div>
                            </article>
                            @if($order->hasPendingPaymentProof() && auth()->user()->canValidatePayments())
                            <dialog class="modal proof-modal" id="proof-{{ $order->id }}" data-proof-modal>
                                <div class="proof-modal-head">
                                    <div>
                                        <div class="eyebrow">Comprobante de pago</div>
                                        <h3>{{ $order->order_number }} · ${{ number_format((float)$order->total,0,',','.') }}</h3>
                                    </div>
                                    <button type="button" class="btn btn-ghost" data-proof-close aria-label="Cerrar">✕</button>
                                </div>
                                <div class="proof-preview">
                                    <img src="{{ route('restaurant.operations.orders.proof',$order->id) }}" alt="Comprobante de pago del pedido {{ $order->order_number }}" loading="lazy">
                                </div>
                                <div class="small muted">{{ $order->payment_proof_name ?: 'Comprobante de transferencia' }}</div>
                                <form class="form-grid" data-proof-form data-payment-url="{{ route('restaurant.operations.orders.payment',$order->id) }}">
                                    <label>
                                        <span class="label">Motivo del rechazo (opcional)</span>
                                        <textarea class="textarea" name="note" maxlength="120" placeholder="Ej. el comprobante no se ve claro"></textarea>
                                    </label>
                                    <div class="quick">
                                        <button class="btn btn-primary" type="submit" name="decision" value="approve">Aprobar pago</button>
                                        <button class="btn btn-danger" type="submit" name="decision" value="reject">Rechazar comprobante</button>
                                    </div>
                                    <p class="small muted" data-proof-error hidden></p>
                                </form>
                            </dialog>
                            @endif
                            @if(in_array('cancelled',$next,true))
                            <dialog class="modal" id="cancel-{{ $order->id }}">
                                <form method="post" action="{{ route('restaurant.operations.orders.status',$order->id) }}" class="form-grid">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="status" value="cancelled">
                                    <div class="inline" style="justify-content:space-between">
                                        <h3 style="margin:0">Cancelar {{ $order->order_number }}</h3>
                                        <button type="button" class="btn btn-ghost" onclick="this.closest('dialog').close()">✕</button>
                                    </div>
                                    <label>
                                        <span class="label">Motivo de cancelación</span>
                                        <textarea class="textarea" name="cancellation_reason" maxlength="500" required></textarea>
                                    </label>
                                    <button class="btn btn-danger">Cancelar pedido</button>
                                </form>
                            </dialog>
                            @endif
                        @endforeach
                    </section>
                @endif
            @endforeach
        @empty
            <div class="card empty">No hay pedidos para los filtros seleccionados.</div>
        @endforelse
    </div>

    @if($orders->hasPages())
        <div class="spacer"></div>
        <div class="card orders-pager">
            @if($orders->onFirstPage())
                <span class="btn btn-secondary" aria-disabled="true" style="opacity:.5">Anterior</span>
            @else
                <a class="btn btn-secondary" href="{{ $orders->previousPageUrl() }}">Anterior</a>
            @endif
            <span class="small muted">Página {{ $orders->currentPage() }} de {{ $orders->lastPage() }} · {{ $orders->total() }} pedidos</span>
            @if($orders->hasMorePages())
                <a class="btn btn-secondary" href="{{ $orders->nextPageUrl() }}">Siguiente</a>
            @else
                <span class="btn btn-secondary" aria-disabled="true" style="opacity:.5">Siguiente</span>
            @endif
        </div>
    @endif

    {{-- Aviso flotante para pedidos nuevos detectados por el auto-refresco --}}
    <div class="new-orders-toast" id="new-orders-toast" role="alert" aria-live="polite" hidden>
        <span data-toast-text>Nuevos pedidos recibidos.</span>
        <button class="btn btn-primary" type="button" id="new-orders-refresh">Actualizar</button>
    </div>

</div>
@endsection

@push('scripts')
<script>
(() => {
    const root = document.querySelector('[data-orders-root]');
    if (!root) return;

    const pollUrl = root.dataset.pollUrl;
    const toast = document.getElementById('new-orders-toast');
    const toastText = toast ? toast.querySelector('[data-toast-text]') : null;
    const refreshBtn = document.getElementById('new-orders-refresh');
    const liveStatus = document.getElementById('live-status');
    const soundToggle = document.getElementById('sound-toggle');
    const soundLabel = soundToggle ? soundToggle.querySelector('[data-sound-label]') : null;
    const SOUND_KEY = 'restaurant_orders_sound';

    const state = {
        latestOrderId: Number(root.dataset.latestOrderId || 0),
        latestUpdate: root.dataset.latestUpdate || '',
        reception: (root.dataset.receptionState || '') + '|' + (root.dataset.receptionSource || ''),
        timer: null,
        pollTimer: null,
        failures: 0,
        offline: false,
        audio: null,
    };

    const POLL_BASE = 15000;
    const POLL_MAX = 60000;

    function readSoundEnabled() {
        try {
            return localStorage.getItem(SOUND_KEY) !== 'off';
        } catch (_) {
            return true;
        }
    }

    let soundEnabled = readSoundEnabled();

    function applySoundState() {
        if (!soundToggle) return;
        soundToggle.classList.toggle('is-muted', !soundEnabled);
        soundToggle.classList.toggle('is-on', soundEnabled);
        soundToggle.setAttribute('aria-pressed', soundEnabled ? 'true' : 'false');
        soundToggle.setAttribute('title', soundEnabled
            ? 'Silenciar aviso sonoro de pedidos nuevos'
            : 'Activar aviso sonoro de pedidos nuevos');
        if (soundLabel) soundLabel.textContent = soundEnabled ? 'Sonido' : 'Silenciado';
    }
    applySoundState();

    function unlockAudio() {
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            state.audio = state.audio || new Ctx();
            if (state.audio.state === 'suspended') state.audio.resume().catch(() => {});
        } catch (_) {}
    }

    window.addEventListener('pointerdown', unlockAudio, { once: true });
    window.addEventListener('keydown', unlockAudio, { once: true });

    function beep() {
        if (!soundEnabled) return;
        try {
            unlockAudio();
            if (!state.audio) return;
            const osc = state.audio.createOscillator();
            const gain = state.audio.createGain();
            osc.type = 'sine';
            osc.frequency.value = 880;
            gain.gain.value = 0.06;
            osc.connect(gain);
            gain.connect(state.audio.destination);
            osc.start();
            setTimeout(() => { try { osc.stop(); } catch (_) {} }, 240);
        } catch (_) {}
    }

    if (soundToggle) {
        soundToggle.addEventListener('click', () => {
            soundEnabled = !soundEnabled;
            try {
                localStorage.setItem(SOUND_KEY, soundEnabled ? 'on' : 'off');
            } catch (_) {}
            applySoundState();
            if (soundEnabled) {
                unlockAudio();
                beep();
            }
        });
    }

    function isBusy() {
        if (document.querySelector('dialog[open]')) return true;
        const active = document.activeElement;
        return !!active && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName);
    }

    const statusLabels = {
        pending: 'Nuevo',
        accepted: 'Aceptado',
        preparing: 'En preparación',
        ready: 'Listo',
        delivered: 'Entregado',
        paid: 'Pagado',
        cancelled: 'Cancelado',
    };

    function updateOrderCard(data) {
        const card = root.querySelector('[data-order-card][data-order-id="' + data.order_id + '"]');
        if (!card) return;

        const approved = data.payment_status === 'paid';
        const paymentBadge = card.querySelector('[data-payment-badge]');

        if (paymentBadge) {
            paymentBadge.textContent = approved ? 'Pago aprobado' : 'Pago rechazado';
            paymentBadge.classList.remove('pending', 'paid');
            paymentBadge.classList.add(approved ? 'paid' : 'pending');
        }

        const statusBadge = card.querySelector('[data-status-badge]');

        if (statusBadge && data.status) {
            statusBadge.textContent = statusLabels[data.status] || data.status;
            statusBadge.classList.remove('pending', 'accepted', 'preparing', 'ready', 'delivered', 'paid');
            statusBadge.classList.add(data.status);
        }

        card.classList.remove('needs-review');

        const proofButton = card.querySelector('[data-proof-open]');
        if (proofButton) proofButton.remove();

        const feedback = card.querySelector('[data-proof-feedback]');
        if (feedback) {
            feedback.hidden = false;
            feedback.textContent = data.message || (approved ? 'Pago aprobado.' : 'Comprobante rechazado.');
        }
    }

    function bindProofValidation() {
        root.querySelectorAll('[data-proof-open]').forEach((button) => {
            button.addEventListener('click', () => {
                const dialog = document.getElementById(button.dataset.proofTarget);
                if (dialog) dialog.showModal();
            });
        });

        root.querySelectorAll('[data-proof-close]').forEach((button) => {
            button.addEventListener('click', () => {
                const dialog = button.closest('dialog');
                if (dialog) dialog.close();
            });
        });

        root.querySelectorAll('[data-proof-form]').forEach((form) => {
            form.addEventListener('submit', async (event) => {
                event.preventDefault();

                const decision = event.submitter ? event.submitter.value : 'approve';
                const noteInput = form.querySelector('textarea[name="note"]');
                const note = noteInput ? noteInput.value : '';
                const dialog = form.closest('dialog');
                const errorBox = form.querySelector('[data-proof-error]');
                const buttons = form.querySelectorAll('button[type="submit"]');

                if (errorBox) errorBox.hidden = true;
                buttons.forEach((btn) => { btn.disabled = true; });

                try {
                    const response = await fetch(form.dataset.paymentUrl, {
                        method: 'PATCH',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') || {}).content || '',
                        },
                        credentials: 'same-origin',
                        body: JSON.stringify({ decision: decision, note: note }),
                    });

                    const data = await response.json().catch(() => ({}));

                    if (!response.ok) {
                        const firstError = data.errors ? Object.values(data.errors).flat()[0] : '';
                        throw new Error(data.message || firstError || 'No se pudo procesar el comprobante.');
                    }

                    if (dialog) dialog.close();
                    updateOrderCard(data);
                } catch (error) {
                    if (errorBox) {
                        errorBox.hidden = false;
                        errorBox.textContent = error.message || 'No se pudo procesar el comprobante.';
                    }
                    buttons.forEach((btn) => { btn.disabled = false; });
                }
            });
        });
    }

    bindProofValidation();

    function showToast(message) {
        if (!toast) return;
        if (toastText && message) toastText.textContent = message;
        toast.hidden = false;
        root.classList.add('has-new-order');
        setTimeout(() => root.classList.remove('has-new-order'), 1200);
        if (liveStatus) liveStatus.textContent = 'Nuevos pedidos detectados';
    }

    function scheduleReload(delay) {
        if (state.timer) return;
        state.timer = setTimeout(() => {
            state.timer = null;
            // Si el usuario está escribiendo o con un diálogo abierto, no
            // recargamos encima de su trabajo: reintentamos hasta que libere.
            if (isBusy()) {
                scheduleReload(2500);
                return;
            }
            window.location.reload();
        }, delay);
    }

    function setOffline(offline) {
        if (state.offline === offline) return;
        state.offline = offline;
        root.classList.toggle('is-offline', offline);
        if (!liveStatus) return;
        liveStatus.textContent = offline
            ? 'Sin conexión. Reintentando…'
            : 'Actualización automática activa';
    }

    function scheduleNextPoll(delay) {
        clearTimeout(state.pollTimer);
        state.pollTimer = setTimeout(poll, delay);
    }

    async function poll() {
        let nextDelay = POLL_BASE;

        try {
            const response = await fetch(pollUrl, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store',
            });

            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }

            const data = await response.json();
            state.failures = 0;
            setOffline(false);

            const pending = Number(data.pending || 0);
            const latestOrderId = Number(data.latest_order_id || 0);
            const latestUpdate = String(data.latest_update || '');

            document.querySelectorAll('[data-pending-count]').forEach((el) => { el.textContent = pending; });

            const hasNewOrder = latestOrderId > state.latestOrderId;
            state.latestOrderId = latestOrderId;

            if (hasNewOrder) {
                showToast('Nuevos pedidos recibidos. Actualizando…');
                beep();
                scheduleReload(6000);
                return;
            }

            if (latestUpdate !== '' && latestUpdate !== state.latestUpdate) {
                state.latestUpdate = latestUpdate;
                if (!isBusy()) {
                    showToast('Hay cambios en los pedidos. Actualizando…');
                    scheduleReload(3000);
                } else if (liveStatus) {
                    liveStatus.textContent = 'Hay cambios disponibles';
                }
            }

            const receptionKey = String(data.reception_state || '') + '|' + String(data.reception_source || '');

            if (receptionKey !== '|' && receptionKey !== state.reception) {
                state.reception = receptionKey;
                if (!isBusy()) {
                    showToast('Cambió el estado del servicio. Actualizando…');
                    scheduleReload(2500);
                } else if (liveStatus) {
                    liveStatus.textContent = 'Estado del servicio actualizado';
                }
            }
        } catch (_) {
            // Internet lento o caído: no rompemos el panel, avisamos y
            // espaciamos los reintentos para no saturar la red.
            state.failures += 1;
            setOffline(true);
            nextDelay = Math.min(POLL_MAX, POLL_BASE * Math.pow(2, state.failures));
        } finally {
            scheduleNextPoll(nextDelay);
        }
    }

    if (refreshBtn) {
        refreshBtn.addEventListener('click', () => window.location.reload());
    }

    poll();
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') poll();
    });
    window.addEventListener('online', () => {
        state.failures = 0;
        poll();
    });
})();
</script>
@endpush
