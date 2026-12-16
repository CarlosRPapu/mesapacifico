@extends('layouts.public')
@section('title','Tu pedido')
@section('content')
@php($labels=['pending'=>'En espera de validación','accepted'=>'En preparación','preparing'=>'En preparación','ready'=>'¡Tu pedido está listo!','delivered'=>'Entregado','paid'=>'Entregado','cancelled'=>'Pedido cancelado'])
@php($statusLabel=$labels[$order->status] ?? ucfirst($order->status))
<div class="tracking" data-order-token="{{ $order->tracking_token }}">
 <a class="client-btn" href="{{ route('public.menu',$order->restaurant->business->slug) }}" style="margin-top:0;margin-bottom:14px">← Volver al menú</a>
 <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:18px">
  <div><div style="font-size:.72rem;color:#e1c178;text-transform:uppercase;font-weight:800">{{ $order->restaurant->business->name }}</div><h1 style="font-family:Georgia,serif;margin:3px 0">Tu pedido</h1></div>
  @if($order->table)<span class="table-pill">▣ {{ $order->table->name }}</span>@endif
 </div>
 <div class="track-card">
  <div style="color:#a6afa9;font-size:.8rem">Pedido {{ $order->order_number }}</div>
  <div id="trackStatus" class="track-status">{{ $statusLabel }}</div>
  <div id="etaBox" class="eta-box">
   <div style="font-size:.78rem;color:#a6afa9">Tiempo estimado</div>
   <strong id="etaText" style="font-size:1.25rem">{{ $order->status === 'pending' ? 'Esperando validación del restaurante' : ($order->estimated_minutes ? $order->estimated_minutes.' minutos aprox.' : 'Confirmando…') }}</strong>
  </div>

  @if($order->order_type==='delivery')
   <div class="order-note" style="margin-bottom:16px">
    <span>Entrega</span>
    <strong>{{ $order->customer_name ?? '—' }}</strong>
    <div class="small" style="color:#a6afa9">{{ $order->customer_phone ?? '' }}</div>
    <div class="small" style="color:#a6afa9">{{ $order->customer_address ?? '' }}</div>
    @if($order->zone)<div class="small" style="color:#a6afa9">Zona: {{ $order->zone->name }}</div>@endif
   </div>
   @php($waRaw = trim((string) ($order->restaurant->whatsapp ?: $order->restaurant->phone)))
   <div class="order-note" style="margin-bottom:16px">
    <span>Estado del pedido</span>
    <strong>Pedido recibido con éxito</strong>
    <div class="small" style="color:#a6afa9">Estamos esperando que el restaurante confirme tu pedido y el pago. Te contactará por WhatsApp o teléfono.</div>
   </div>
   @if($waRaw !== '')
    @php($waLink = app(\App\Services\WhatsApp\Drivers\WaMeLinkDriver::class)->link($waRaw, 'Hola, consulto por mi pedido '.$order->order_number.'.'))
    <a class="client-btn" href="{{ $waLink }}" target="_blank" rel="noopener">Contactar al restaurante</a>
   @else
    <p class="small" style="color:#a6afa9;margin:8px 0 16px">El restaurante no configuró un número de WhatsApp. Te contactaremos por teléfono.</p>
   @endif
  @endif

  <div id="timeline" class="timeline">
   @php($steps=['pending'=>'Enviado','preparing'=>'En preparación','ready'=>'Listo','delivered'=>'Entregado'])
   @foreach($steps as $key=>$label)
    <div class="step" data-step="{{ $key }}"><div class="step-dot">✓</div><div class="step-text"><strong>{{ $label }}</strong><div class="small" style="color:#a6afa9">@if($key==='pending')Recibimos tu pedido y esperamos confirmación.@elseif($key==='preparing')El restaurante confirmó tu pedido y ya lo está preparando.@elseif($key==='ready')Tu pedido ya está listo.@else Pedido entregado.@endif</div></div></div>
   @endforeach
  </div>

  @if($order->notes)<div class="order-note" style="margin-bottom:16px"><span>Tu nota general</span><strong>{{ $order->notes }}</strong></div>@endif

  <div class="track-lines">
   @foreach($order->items as $item)
    <div class="track-line"><span>{{ $item->quantity }} × {{ $item->product_name }}</span><strong>${{ number_format((float)$item->subtotal,0,',','.') }}</strong></div>
   @endforeach
   @if((float)$order->discount_total>0)
    <div class="track-line"><span>Descuento{{ $order->promotion_label ? ' ('.$order->promotion_label.')' : '' }}</span><strong style="color:#8fe3b3">-${{ number_format((float)$order->discount_total,0,',','.') }}</strong></div>
   @endif
   @if((float)$order->delivery_fee>0)
    <div class="track-line"><span>Envío</span><strong>${{ number_format((float)$order->delivery_fee,0,',','.') }}</strong></div>
   @endif
   <div class="track-line" style="font-size:1.05rem;border-top:1px solid #26332f;padding-top:10px"><strong>Total</strong><strong style="color:#e1c178">${{ number_format((float)$order->total,0,',','.') }}</strong></div>
  </div>

  @include('public.partials.review_invite', ['order' => $order])
 </div>
</div>
@endsection
@push('scripts')
<script>
 (()=>{
 const root=document.querySelector('[data-order-token]');if(!root)return;
 const token=root.dataset.orderToken,order=['pending','preparing','ready','delivered'];
 function paint(s){
  const labels={pending:'En espera de validación',preparing:'En preparación',ready:'¡Tu pedido está listo!',delivered:'Entregado',paid:'Entregado',cancelled:'Pedido cancelado'};
  const st=document.getElementById('trackStatus');if(st)st.textContent=labels[s.status]||s.status;
  const eta=document.getElementById('etaText');
  if(eta){
   if(s.status==='pending')eta.textContent='Esperando validación del restaurante';
   else if(s.status==='ready')eta.textContent='Puedes recibirlo ahora';
   else if(['delivered','paid'].includes(s.status))eta.textContent='Pedido finalizado';
   else if(s.status==='cancelled')eta.textContent='Consulta con el restaurante';
   else if(s.estimated_minutes)eta.textContent=s.estimated_minutes+' minutos aprox.';
   else eta.textContent='Confirmando…';
  }
  const normalized=s.status==='accepted'?'preparing':(s.status==='paid'?'delivered':s.status);
  const idx=order.indexOf(normalized);
  document.querySelectorAll('[data-step]').forEach((el,i)=>{el.classList.toggle('done',i<idx);el.classList.toggle('current',i===idx);});
  const invite=document.getElementById('reviewInvite');
  if(invite)invite.hidden=!['delivered','paid','completed'].includes(s.status);
 }
 async function poll(){try{const r=await fetch(`/pedido/${token}/status`,{headers:{Accept:'application/json'}});if(r.ok)paint(await r.json());}catch(_){}}
 poll();setInterval(poll,5000);
})();
</script>
@endpush
