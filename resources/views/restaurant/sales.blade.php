@extends('layouts.app')
@section('title','Ventas')
@section('content')
<div class="sales-page">
 <div class="topbar sales-topbar">
  <div>
   <div class="eyebrow">Análisis del negocio</div>
   <h1 class="page-title">Ventas</h1>
   <p class="sales-subtitle">{{ $report['range_label'] }} · {{ $report['filters']['channel_label'] }} · {{ $report['filters']['payment_label'] }}</p>
  </div>
 </div>

 <div class="tabs sales-tabs" role="tablist" aria-label="Periodo de ventas">
  <a class="tab {{ $period==='today'?'active':'' }}" href="{{ route('restaurant.sales', ['period'=>'today','channel'=>$report['filters']['channel'],'payment_method'=>$report['filters']['payment_method']]) }}">Hoy</a>
  <a class="tab {{ $period==='week'?'active':'' }}" href="{{ route('restaurant.sales', ['period'=>'week','channel'=>$report['filters']['channel'],'payment_method'=>$report['filters']['payment_method']]) }}">Semana</a>
  <a class="tab {{ $period==='month'?'active':'' }}" href="{{ route('restaurant.sales', ['period'=>'month','channel'=>$report['filters']['channel'],'payment_method'=>$report['filters']['payment_method']]) }}">Mes</a>
  <button class="tab {{ $period==='custom'?'active':'' }}" type="button" onclick="document.getElementById('customDates').showModal()">Fechas</button>
 </div>

 <dialog class="modal sales-date-modal" id="customDates">
  <form class="form-grid" method="get" action="{{ route('restaurant.sales') }}" novalidate>
   <input type="hidden" name="period" value="custom">
   <input type="hidden" name="channel" value="{{ $report['filters']['channel'] }}">
   <input type="hidden" name="payment_method" value="{{ $report['filters']['payment_method'] }}">
   <input type="hidden" name="form_id" value="salesDates">
   @php($sd = old('form_id') === 'salesDates')
   <div class="inline" style="justify-content:space-between">
    <h3 style="margin:0">Elegir fechas</h3>
    <button class="btn btn-ghost" type="button" onclick="document.getElementById('customDates').close()">✕</button>
   </div>
   <label>
    <span class="label">Desde</span>
    <input class="input @if($sd && $errors->has('from')) is-invalid @endif" type="date" name="from" value="{{ old('from', $from->toDateString()) }}" required @if($sd && $errors->has('from')) aria-describedby="from-error" @endif>
    @includeWhen($sd, 'partials.field-error', ['field' => 'from', 'id' => 'from-error'])
   </label>
   <label>
    <span class="label">Hasta</span>
    <input class="input @if($sd && $errors->has('to')) is-invalid @endif" type="date" name="to" value="{{ old('to', $to->toDateString()) }}" required @if($sd && $errors->has('to')) aria-describedby="to-date-error" @endif>
    @includeWhen($sd, 'partials.field-error', ['field' => 'to', 'id' => 'to-date-error'])
   </label>
   <button class="btn btn-primary" type="submit">Ver análisis</button>
  </form>
 </dialog>

 <div class="sales-toolbar">
  <form class="sales-filters" method="get" action="{{ route('restaurant.sales') }}">
   <input type="hidden" name="period" value="{{ $period }}">
   @if($period === 'custom')
    <input type="hidden" name="from" value="{{ $from->toDateString() }}">
    <input type="hidden" name="to" value="{{ $to->toDateString() }}">
   @endif
   <label class="sales-filter-field">
    <span class="label">Canal</span>
    <select class="select" name="channel">
     @foreach($channels as $key => $label)
      <option value="{{ $key }}" @selected($report['filters']['channel'] === $key)>{{ $label }}</option>
     @endforeach
    </select>
   </label>
   <label class="sales-filter-field">
    <span class="label">Medio de pago</span>
    <select class="select" name="payment_method">
     <option value="all" @selected($report['filters']['payment_method'] === 'all')>Todos los medios</option>
     @foreach($paymentOptions as $key => $label)
      <option value="{{ $key }}" @selected($report['filters']['payment_method'] === $key)>{{ $label }}</option>
     @endforeach
    </select>
   </label>
   <button class="btn btn-secondary" type="submit">Aplicar filtros</button>
  </form>
  <div class="sales-export-actions" aria-label="Exportar reporte">
   <a class="btn btn-export btn-export-pdf" data-sales-export data-working="Generando PDF…" data-testid="sales-export-pdf" aria-busy="false" href="{{ route('restaurant.sales.export.pdf', array_filter(['period'=>$period,'from'=>$period==='custom'?$from->toDateString():null,'to'=>$period==='custom'?$to->toDateString():null,'channel'=>$report['filters']['channel'],'payment_method'=>$report['filters']['payment_method']])) }}">
    <span class="export-format">PDF</span><span data-export-label>PDF ejecutivo</span>
   </a>
   <a class="btn btn-export btn-export-excel" data-sales-export data-working="Generando Excel…" data-testid="sales-export-excel" aria-busy="false" href="{{ route('restaurant.sales.export.excel', array_filter(['period'=>$period,'from'=>$period==='custom'?$from->toDateString():null,'to'=>$period==='custom'?$to->toDateString():null,'channel'=>$report['filters']['channel'],'payment_method'=>$report['filters']['payment_method']])) }}">
    <span class="export-format">XLS</span><span data-export-label>Excel (.csv)</span>
   </a>
  </div>
 </div>

 @if(!$report['has_sales'])
  <div class="sales-empty-banner" role="status">
   <span class="sales-empty-icon" aria-hidden="true">!</span>
   <div>
    <strong>{{ $report['has_data'] ? 'Sin ventas completadas en el rango seleccionado' : 'Sin pedidos en el rango seleccionado' }}</strong>
    <p>{{ $report['has_data'] ? 'Hay pedidos pendientes o cancelados, pero no ventas completadas con los filtros actuales. Ajusta el canal o el medio de pago.' : 'Prueba ampliar las fechas o cambiar los filtros de canal y medio de pago para ver tu reporte.' }}</p>
   </div>
  </div>
 @endif

 <div class="sales-kpi-grid">
  <article class="sales-kpi">
   <span class="sales-kpi-label">Ventas netas</span>
   <strong class="sales-kpi-value">${{ number_format($report['sales'],0,',','.') }}</strong>
   <span class="sales-kpi-sub {{ $report['sales_pct'] < 0 ? 'is-down' : 'is-up' }}">
    @if($report['previous']['sales'] > 0)
     {{ $report['sales_pct'] >= 0 ? '↑' : '↓' }} {{ number_format(abs($report['sales_pct']),1,',','.') }}% vs. periodo anterior
    @else
     Sin base previa comparable
    @endif
   </span>
  </article>
  <article class="sales-kpi">
   <span class="sales-kpi-label">Pedidos completados</span>
   <strong class="sales-kpi-value">{{ number_format($report['completed_count'],0,',','.') }}</strong>
   <span class="sales-kpi-sub">{{ $report['cancelled_count'] }} cancelados · {{ $report['pending_count'] }} pendientes</span>
  </article>
  <article class="sales-kpi">
   <span class="sales-kpi-label">Ticket promedio</span>
   <strong class="sales-kpi-value">${{ number_format($report['avg'],0,',','.') }}</strong>
   <span class="sales-kpi-sub {{ $report['avg_pct'] < 0 ? 'is-down' : 'is-up' }}">
    @if($report['previous']['count'] > 0 && $report['previous']['avg'] > 0)
     {{ $report['avg_pct'] >= 0 ? '↑' : '↓' }} {{ number_format(abs($report['avg_pct']),1,',','.') }}% vs. periodo anterior
    @else
     Sin base previa comparable
    @endif
   </span>
  </article>
  <article class="sales-kpi sales-kpi-projection {{ $report['projection']['confidence'] === 'initial' ? 'is-initial' : 'is-historical' }}">
   <span class="sales-kpi-label">Proyección de cierre</span>
   <strong class="sales-kpi-value">${{ number_format($report['projection']['projected'],0,',','.') }}</strong>
   <span class="sales-kpi-sub">{{ $report['projection']['confidence'] === 'initial' ? 'Estimación inicial' : 'Basado en historial real' }}</span>
  </article>
 </div>

 <div class="sales-two-col">
  <section class="card sales-panel sales-cash-panel">
   <div class="sales-panel-head">
    <div>
     <div class="eyebrow">Cuadre</div>
     <h2 class="section-title">Caja y medios</h2>
    </div>
    <span class="sales-pill">{{ $report['completed_count'] }} pedidos</span>
   </div>
   <div class="sales-cash-list">
    <div class="sales-cash-row">
     <div class="sales-cash-top"><span><i class="sales-dot is-cash"></i>Efectivo</span><strong>${{ number_format($report['cash']['cash_total'],0,',','.') }}</strong></div>
     <div class="sales-cash-meta">{{ $report['cash']['cash_count'] }} pagos</div>
     <div class="progress sales-progress"><span style="width:{{ $report['sales'] > 0 ? min(100, round($report['cash']['cash_total'] / $report['sales'] * 100, 1)) : 0 }}%"></span></div>
    </div>
    <div class="sales-cash-row">
     <div class="sales-cash-top"><span><i class="sales-dot is-digital"></i>Medios digitales</span><strong>${{ number_format($report['cash']['digital_total'],0,',','.') }}</strong></div>
     <div class="sales-cash-meta">{{ $report['cash']['digital_count'] }} pagos</div>
     <div class="progress sales-progress"><span style="width:{{ $report['sales'] > 0 ? min(100, round($report['cash']['digital_total'] / $report['sales'] * 100, 1)) : 0 }}%"></span></div>
    </div>
    <div class="sales-cash-row">
     <div class="sales-cash-top"><span><i class="sales-dot is-other"></i>Otros / sin método</span><strong>${{ number_format($report['cash']['other_total'],0,',','.') }}</strong></div>
     <div class="sales-cash-meta">{{ $report['cash']['other_count'] }} pagos</div>
     <div class="progress sales-progress"><span style="width:{{ $report['sales'] > 0 ? min(100, round($report['cash']['other_total'] / $report['sales'] * 100, 1)) : 0 }}%"></span></div>
    </div>
   </div>
  </section>

  <section class="card sales-panel">
   <div class="sales-panel-head">
    <div>
     <div class="eyebrow">Detalle</div>
     <h2 class="section-title">Medios de pago</h2>
    </div>
   </div>
   @forelse($report['payment_breakdown'] as $method)
    <div class="sales-method-row">
     <div class="sales-method-main">
      <span class="sales-method-name"><i class="sales-dot {{ $method['group']==='cash'?'is-cash':($method['group']==='digital'?'is-digital':'is-other') }}"></i>{{ $method['label'] }}</span>
      <strong>${{ number_format($method['total'],0,',','.') }}</strong>
     </div>
     <div class="sales-method-meta"><span>{{ $method['count'] }} pagos</span><span>{{ number_format($method['pct'],1,',','.') }}%</span></div>
     <div class="progress sales-progress"><span style="width:{{ min(100, $method['pct']) }}%"></span></div>
    </div>
   @empty
    <p class="empty">Sin pagos registrados en el rango.</p>
   @endforelse
  </section>
 </div>

 <section class="card sales-panel sales-chart-panel">
  <div class="sales-panel-head">
   <div>
    <div class="eyebrow">Tendencia</div>
    <h2 class="section-title">Ventas por día</h2>
   </div>
   <span class="sales-pill">{{ $report['days'] }} día(s) · máx. ${{ number_format($maxDaily,0,',','.') }}</span>
  </div>
  @if($maxDaily > 0)
   <div class="sales-chart-scroll">
    <div class="sales-chart-bars" style="--sales-bars:{{ max(7, count($report['daily'])) }}">
     @foreach($report['daily'] as $day)
      <div class="sales-bar-col" title="{{ $day['label'] }}: ${{ number_format($day['total'],0,',','.') }} · {{ $day['orders'] }} pedidos">
       <div class="sales-bar-track">
        <span class="sales-bar-fill {{ $day['total'] > 0 && $day['total'] == $maxDaily ? 'is-max' : '' }}" style="height:{{ $maxDaily > 0 ? max(3, round($day['total'] / $maxDaily * 100)) : 0 }}%"></span>
       </div>
       <span class="sales-bar-orders">{{ $day['orders'] > 0 ? $day['orders'] : '' }}</span>
       <span class="sales-bar-label">{{ ($loop->index % $labelStep === 0 || $loop->last) ? $day['label'] : '' }}</span>
      </div>
     @endforeach
    </div>
   </div>
  @else
   <p class="empty">Sin ventas registradas en este rango.</p>
  @endif
 </section>

 <div class="sales-two-col">
  <section class="card sales-panel">
   <div class="sales-panel-head">
    <div>
     <div class="eyebrow">Horario</div>
     <h2 class="section-title">Franjas pico</h2>
    </div>
   </div>
   @forelse($report['peak_slots'] as $slot)
    <div class="sales-rank-row">
     <div class="sales-rank-top"><strong>{{ $slot['label'] }}</strong><span>{{ number_format($slot['pct'],1,',','.') }}%</span></div>
     <div class="sales-method-meta"><span>{{ $slot['count'] }} pedidos</span></div>
     <div class="progress sales-progress"><span style="width:{{ min(100, $slot['pct']) }}%"></span></div>
    </div>
   @empty
    <p class="empty">Sin pedidos suficientes para calcular franjas pico.</p>
   @endforelse
  </section>

  <section class="card sales-panel">
   <div class="sales-panel-head">
    <div>
     <div class="eyebrow">Mix</div>
     <h2 class="section-title">Canales de venta</h2>
    </div>
   </div>
   @php($hasChannels = collect($report['channels'])->where('total', '>', 0)->isNotEmpty())
   @if($hasChannels)
    @foreach($report['channels'] as $channel)
     <div class="sales-rank-row">
      <div class="sales-rank-top"><strong>{{ $channel['label'] }}</strong><span>${{ number_format($channel['total'],0,',','.') }}</span></div>
      <div class="sales-method-meta"><span>{{ $channel['count'] }} pedidos</span><span>{{ number_format($channel['pct'],1,',','.') }}%</span></div>
      <div class="progress sales-progress"><span style="width:{{ min(100, $channel['pct']) }}%"></span></div>
     </div>
    @endforeach
   @else
    <p class="empty">Sin ventas para comparar canales.</p>
   @endif
  </section>
 </div>

 <section class="card sales-panel">
  <div class="sales-panel-head">
   <div>
    <div class="eyebrow">Carta</div>
    <h2 class="section-title">Productos más vendidos</h2>
   </div>
  </div>
  @forelse($report['top_products'] as $product)
   <div class="sales-product-row">
    <span class="sales-product-pos">{{ $loop->iteration }}</span>
    <div class="sales-product-info">
     <strong>{{ $product->name }}</strong>
     <span>{{ $product->qty }} unidades · ${{ number_format($product->revenue,0,',','.') }}</span>
    </div>
    <span class="sales-product-pct">{{ number_format($product->pct,1,',','.') }}%</span>
    <div class="progress sales-progress sales-product-bar"><span style="width:{{ min(100, $product->pct) }}%"></span></div>
   </div>
  @empty
   <p class="empty">Sin productos vendidos en el rango seleccionado.</p>
  @endforelse
 </section>

 <div class="sales-two-col">
  <section class="card sales-panel">
   <div class="sales-panel-head">
    <div>
     <div class="eyebrow">Categorías</div>
     <h2 class="section-title">Ventas por categoría</h2>
    </div>
   </div>
   @forelse($report['categories'] as $category)
    <div class="sales-rank-row">
     <div class="sales-rank-top"><strong>{{ $category->name }}</strong><span>${{ number_format($category->revenue,0,',','.') }}</span></div>
     <div class="sales-method-meta"><span>{{ number_format($category->pct,1,',','.') }}% del ingreso</span></div>
     <div class="progress sales-progress"><span style="width:{{ min(100, $category->pct) }}%"></span></div>
    </div>
   @empty
    <p class="empty">Sin categorías con ventas en este rango.</p>
   @endforelse
  </section>

  <section class="card sales-panel">
   <div class="sales-panel-head">
    <div>
     <div class="eyebrow">Inventario</div>
     <h2 class="section-title">Rotación de carta</h2>
    </div>
   </div>
   <div class="sales-rotation-summary">
    <div><strong>{{ $report['rotation']['sold_out_count'] }}</strong><span>agotados</span></div>
    <div><strong>{{ $report['rotation']['low_rotation_count'] }}</strong><span>sin ventas</span></div>
    <div><strong>{{ number_format($report['rotation']['low_rotation_rate'],1,',','.') }}%</strong><span>baja rotación</span></div>
   </div>
   @if($report['rotation']['sold_out'] !== [])
    <div class="sales-chip-group"><span class="sales-chip-label">Agotados</span>@foreach($report['rotation']['sold_out'] as $name)<span class="sales-chip is-danger">{{ $name }}</span>@endforeach</div>
   @endif
   @if($report['rotation']['low_rotation'] !== [])
    <div class="sales-chip-group"><span class="sales-chip-label">Sin ventas</span>@foreach($report['rotation']['low_rotation'] as $name)<span class="sales-chip">{{ $name }}</span>@endforeach</div>
   @endif
   @if(!$report['has_sales'])
    <p class="empty">La rotación se evalúa cuando existan ventas completadas.</p>
   @elseif($report['rotation']['sold_out'] === [] && $report['rotation']['low_rotation'] === [])
    <p class="empty">Todo el catálogo disponible tuvo movimiento.</p>
   @endif
  </section>
 </div>

 <section class="card sales-panel sales-projection-panel {{ $report['projection']['confidence'] === 'initial' ? 'is-initial' : 'is-historical' }}">
  <div class="sales-panel-head">
   <div>
    <div class="eyebrow">Predicción</div>
    <h2 class="section-title">{{ $report['projection']['label'] }}</h2>
   </div>
   <span class="sales-badge {{ $report['projection']['confidence'] === 'initial' ? 'is-initial' : 'is-historical' }}">{{ $report['projection']['badge'] }}</span>
  </div>
  <div class="sales-projection-grid">
   <div class="sales-projection-main">
    <span>Cierre estimado</span>
    <strong>${{ number_format($report['projection']['projected'],0,',','.') }}</strong>
   </div>
   <div><span>Promedio diario</span><strong>${{ number_format($report['projection']['daily_avg'],0,',','.') }}</strong></div>
   <div><span>Días transcurridos</span><strong>{{ $report['projection']['elapsed_days'] }} / {{ $report['projection']['period_days'] }}</strong></div>
   <div><span>Días con ventas (30d)</span><strong>{{ $report['projection']['active_days'] }}</strong></div>
  </div>
  <p class="sales-projection-note">{{ $report['projection']['note'] }}</p>
  <div class="sales-projection-peaks">
   <span><strong>Días pico:</strong> @forelse($report['projection']['peak_days'] as $peak){{ $peak['label'] }} (${{ number_format($peak['avg'],0,',','.') }})@if(!$loop->last) · @endif @empty Sin datos @endforelse</span>
   <span><strong>Franjas pico:</strong> {{ $report['projection']['peak_slots'] !== [] ? implode(' · ', $report['projection']['peak_slots']) : 'Sin datos' }}</span>
  </div>
 </section>

 <section class="sales-diagnostics">
  <div class="sales-section-head">
   <div>
    <div class="eyebrow">Semáforo</div>
    <h2 class="section-title">Diagnóstico del negocio</h2>
   </div>
  </div>
  <div class="sales-diagnostic-grid">
   @foreach($report['diagnostics'] as $diagnostic)
    <article class="sales-diagnostic-card is-{{ $diagnostic['level'] }}">
     <div class="sales-diagnostic-head">
      <span class="sales-semaforo is-{{ $diagnostic['level'] }}" aria-hidden="true"></span>
      <strong>{{ $diagnostic['label'] }}</strong>
      <span class="sales-diagnostic-level">{{ match($diagnostic['level']) { 'red' => 'Alerta', 'amber' => 'Atención', default => 'Bien' } }}</span>
     </div>
     <p class="sales-diagnostic-detail">{{ $diagnostic['detail'] }}</p>
     <p class="sales-diagnostic-context">{{ $diagnostic['context'] }}</p>
    </article>
   @endforeach
  </div>
 </section>

 <section class="card sales-panel sales-recommendations">
  <div class="sales-panel-head">
   <div>
    <div class="eyebrow">Acciones</div>
    <h2 class="section-title">Recomendaciones accionables</h2>
   </div>
  </div>
  <ol class="sales-recommendation-list">
   @foreach($report['recommendations'] as $recommendation)
    <li><span>{{ $loop->iteration }}</span><p>{{ $recommendation }}</p></li>
   @endforeach
  </ol>
 </section>

 <section class="card sales-panel sales-access-panel">
  <div class="sales-panel-head">
   <div>
    <div class="eyebrow">Operación</div>
    <h2 class="section-title">Uso del acceso y preparación</h2>
   </div>
  </div>
  <div class="sales-access-grid">
   <div><span>NFC</span><strong>{{ $stats['channels']['nfc'] ?? 0 }}%</strong></div>
   <div><span>QR</span><strong>{{ $stats['channels']['qr'] ?? 0 }}%</strong></div>
   <div><span>Tiempo promedio de preparación</span><strong>{{ $stats['prep']['average'] ?? 0 }} min</strong></div>
   <div><span>Dentro del tiempo estimado</span><strong>{{ $stats['prep']['on_time_pct'] ?? 0 }}%</strong></div>
  </div>
 </section>
</div>
@endsection
@push('scripts')
<script>
(() => {
 document.querySelectorAll('[data-sales-export]').forEach((link) => {
  const label = link.querySelector('[data-export-label]');
  if (!label) return;
  const idleText = label.textContent;
  link.addEventListener('click', () => {
   link.classList.add('is-working');
   link.setAttribute('aria-busy', 'true');
   label.textContent = link.dataset.working || 'Generando…';
   window.setTimeout(() => {
    link.classList.remove('is-working');
    link.setAttribute('aria-busy', 'false');
    label.textContent = idleText;
   }, 4000);
  });
 });
})();
</script>
@endpush
