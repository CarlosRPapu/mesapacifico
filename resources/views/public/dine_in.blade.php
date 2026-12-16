@extends('layouts.public')
@section('title',$restaurant->business?->name.' · Pedido en mesa')
@section('content')
@php($serviceActive = $serviceActive ?? $restaurant->isServiceActive())
@php($availability = $restaurant->ordersAvailability())
@php($ordersOpen = $availability['state'] === 'open')
@php($paymentMethods = app(\App\Services\PaymentMethodsService::class)->enabled($restaurant))
@php($paymentProofRequired = $restaurant->paymentProofRequired())
@php($cashUnavailable = $restaurant->cashEnabled() && ! $restaurant->acceptsCashNow())
@php($cashWindowLabel = $restaurant->cashWindowLabel())
<div class="menu-shell" data-order-flow="dine_in" data-endpoint="{{ route('order.flow.dine_in',$table->token) }}">
    <header class="menu-top">
        <div class="restaurant-brand">
            @if($restaurant->business?->logo_path)
                <img src="{{ asset('storage/'.$restaurant->business->logo_path) }}" alt="Logo de {{ $restaurant->business->name }}">
            @else
                <div class="brand-fallback">{{ strtoupper(substr($restaurant->business?->name ?? 'R',0,1)) }}</div>
            @endif
            <div class="brand-copy">
                <div class="restaurant-name">{{ $restaurant->business?->name }}</div>
                <div class="restaurant-subtitle">Pedido en mesa</div>
            </div>
        </div>
        <span class="table-pill">Mesa · {{ preg_replace('/[^0-9A-Za-zÁÉÍÓÚáéíóúÑñ -]/u','',$table->name) }}</span>
    </header>

    <main class="menu-main">
        <section class="menu-hero" aria-label="Pedido en mesa">
            @if($restaurant->cover_path)
                <img src="{{ asset('storage/'.$restaurant->cover_path) }}" alt="{{ $restaurant->business?->name }}" fetchpriority="high">
            @endif
            <div class="menu-hero-content">
                <span class="eyebrow">Estás en</span>
                <h1>{{ $table->name }}</h1>
                <p>{{ $restaurant->description ?: 'Elige tus platos, ajusta cantidades y envía el pedido.' }}</p>
            </div>
        </section>

        <form id="dineInForm" class="menu-section" novalidate>
            @if(! $ordersOpen)
                <div class="empty-state">{{ $availability['message'] }}</div>
            @endif
            @if($products->isEmpty())
                <div class="empty-state">No hay productos disponibles en este momento.</div>
            @else
                <div class="menu-section-title"><div><span class="eyebrow">Carta</span><h2>Productos</h2></div></div>
                <div class="product-list">
                    @foreach($products as $product)
                        <article class="menu-product" data-product-id="{{ $product->id }}" data-price="{{ (float)$product->price }}" style="grid-template-columns:minmax(0,1fr) auto">
                            <div class="product-main">
                                <div class="product-photo image-frame">
                                    @if($product->image_path)<img src="{{ asset('storage/'.$product->image_path) }}" alt="{{ $product->name }}" loading="lazy">@endif
                                    <span class="image-fallback" aria-hidden="true">{{ strtoupper(substr($product->name,0,1)) }}</span>
                                </div>
                                <div class="product-copy">
                                    <div class="product-category">{{ $product->category?->name }}</div>
                                    <strong>{{ $product->name }}</strong>
                                    @if($product->description)<div class="small" style="color:#a6afa9">{{ \Illuminate\Support\Str::limit($product->description,70) }}</div>@endif
                                    <div class="menu-price">${{ number_format((float)$product->price,0,',','.') }}</div>
                                </div>
                            </div>
                            <div class="qty" style="flex-direction:column;gap:6px">
                                <button type="button" data-step="1" aria-label="Agregar uno">+</button>
                                <input data-qty type="number" min="0" max="20" value="0" inputmode="numeric" aria-label="Cantidad de {{ $product->name }}" style="width:44px;text-align:center;background:#0b1513;border:1px solid #29443d;color:#e7ede9;border-radius:10px;padding:6px 2px">
                                <button type="button" data-step="-1" aria-label="Quitar uno">−</button>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif

            <div class="field-block order-note-block">
                <label for="orderNotes">¿Algo que debamos saber? <span>(opcional)</span></label>
                <textarea id="orderNotes" class="note" data-notes maxlength="500" placeholder="Ej. Todo junto, sin cubiertos o alguna indicación general."></textarea>
            </div>

            @include('public.partials.payment_methods', ['paymentMethods' => $paymentMethods, 'paymentProofRequired' => $paymentProofRequired, 'cashUnavailable' => $cashUnavailable, 'cashWindowLabel' => $cashWindowLabel])

            <div class="track-line" style="font-size:1.05rem;border-top:1px solid #26332f;padding-top:10px"><strong>Total</strong><strong class="menu-price" data-total>$0</strong></div>
            <div data-feedback class="small" style="color:#f0a6a6;margin-top:8px" role="alert" aria-live="polite"></div>
                <button class="client-btn" type="submit" data-submit @if(! $ordersOpen) disabled @endif>Enviar pedido</button>
        </form>
    </main>
</div>
@endsection
@push('scripts')
<script src="{{ asset('js/payment-methods.js') }}" defer></script>
<script>
(()=>{
 const root=document.querySelector('[data-order-flow]');if(!root)return;
 const form=document.getElementById('dineInForm');
 const endpoint=root.dataset.endpoint;
 const money=n=>'$'+Number(n).toLocaleString('es-CO',{maximumFractionDigits:0});
 function submitKeyStore(){return 'order_submit_key_dine_'+endpoint;}
 function getSubmitKey(){
  let key='';
  try{key=localStorage.getItem(submitKeyStore())||'';}catch(_){}
  key=key.trim();
  if(!key){
   key=window.crypto?.randomUUID?window.crypto.randomUUID():String(Date.now())+'-'+Math.random().toString(36).slice(2);
   try{localStorage.setItem(submitKeyStore(),key);}catch(_){}
  }
  return key;
 }
 function clearSubmitKey(){try{localStorage.removeItem(submitKeyStore());}catch(_){}}
 function recalc(){
  let total=0;
  root.querySelectorAll('[data-product-id]').forEach(p=>{const q=Number(p.querySelector('[data-qty]').value)||0;total+=q*Number(p.dataset.price);});
  const t=root.querySelector('[data-total]');if(t)t.textContent=money(total);
 }
 root.querySelectorAll('[data-step]').forEach(b=>b.addEventListener('click',()=>{
  const input=b.closest('[data-product-id]').querySelector('[data-qty]');
  const next=Math.max(0,Math.min(20,(Number(input.value)||0)+Number(b.dataset.step)));
  input.value=next;recalc();
 }));
 root.querySelectorAll('[data-qty]').forEach(i=>i.addEventListener('input',recalc));
 recalc();
 form.addEventListener('submit',async e=>{
  e.preventDefault();
  const items=[];
  root.querySelectorAll('[data-product-id]').forEach(p=>{const q=Number(p.querySelector('[data-qty]').value)||0;if(q>0)items.push({product_id:Number(p.dataset.productId),quantity:q});});
  const fb=root.querySelector('[data-feedback]');const btn=root.querySelector('[data-submit]');
  if(!items.length){fb.textContent='Agrega al menos un producto.';return;}
  const picker=root.querySelector('[data-payment-picker]');
  const method=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.selected(picker):null;
  const digital=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.isDigital(picker):false;
  const proof=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.proofFile(picker):null;
  const cashAmount=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.cashAmount(picker):null;
  if(picker&&digital&&picker.dataset.proofRequired==='1'&&!proof){
   if(window.PaymentMethodsUI)window.PaymentMethodsUI.showError(picker,'Adjunta el comprobante (JPG, PNG o WEBP de hasta 5 MB) para continuar.');
   fb.textContent='Adjunta el comprobante de pago para continuar.';return;
  }
  if(picker&&window.PaymentMethodsUI)window.PaymentMethodsUI.showError(picker,'');
  fb.textContent='';btn.disabled=true;btn.textContent='Enviando…';
  const notes=(root.querySelector('[data-notes]')?.value||'').trim();
  const formData=new FormData();
  formData.append('items',JSON.stringify(items));
  if(notes)formData.append('notes',notes);
  if(method)formData.append('payment_method',method);
  if(cashAmount!==null)formData.append('cash_amount',String(cashAmount));
  if(proof)formData.append('payment_proof',proof);
  formData.append('idempotency_key',getSubmitKey());
  try{
   const controller=new AbortController();
   const timeout=setTimeout(()=>controller.abort(),20000);
   let res;
   try{
    res=await fetch(endpoint,{method:'POST',headers:{'Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:formData,signal:controller.signal});
   }finally{clearTimeout(timeout);}
   const data=await res.json().catch(()=>({}));
   if(!res.ok){
    const msg=(data.errors?Object.values(data.errors).flat()[0]:data.message)||'No se pudo enviar el pedido.';
    fb.textContent=msg;btn.disabled=false;btn.textContent='Enviar pedido';return;
   }
   const token=data.order?.tracking_token||data.reference?.tracking_token;
   clearSubmitKey();
   if(token){window.location.href='/pedido/'+token;}
   else{fb.textContent='Pedido enviado. Consulta con el personal.';}
  }catch(_){
   fb.textContent='Error de conexión. Intenta nuevamente.';
   btn.disabled=false;btn.textContent='Enviar pedido';
  }
 });
})();
</script>
@endpush
