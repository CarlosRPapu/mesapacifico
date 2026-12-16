@extends('layouts.public')
@section('title',$restaurant->business?->name.' · Domicilio')
@section('content')
<?php
    $inputStyle = 'width:100%;background:#0b1513;border:1px solid #29443d;color:#e7ede9;border-radius:12px;padding:11px 12px';
    $waRaw = trim((string) ($restaurant->whatsapp ?: $restaurant->phone));
    $waBase = $waRaw !== '' ? explode('?', app(\App\Services\WhatsApp\Drivers\WaMeLinkDriver::class)->link($waRaw, ''))[0] : '';
    $paymentMethods = app(\App\Services\PaymentMethodsService::class)->enabled($restaurant);
    $paymentProofRequired = $restaurant->paymentProofRequired();
    $cashUnavailable = $restaurant->cashEnabled() && ! $restaurant->acceptsCashNow();
    $cashWindowLabel = $restaurant->cashWindowLabel();
    $serviceActive = $serviceActive ?? $restaurant->isServiceActive();
    $availability = $restaurant->ordersAvailability();
    $ordersOpen = $availability['state'] === 'open';
    $paused = $restaurant->delivery_paused || ! $ordersOpen;
    $categories = $products->map(fn ($p) => $p->category?->name)->filter()->unique()->values();
    $activeZones = $zones->where('active', true)->values();
    $hasZones = $activeZones->isNotEmpty();
?>
<div class="menu-shell" data-delivery-root
    data-endpoint="{{ route('order.flow.delivery') }}"
    data-restaurant-id="{{ $restaurant->id }}"
    data-can-order="{{ (! $paused && $hasZones && $products->isNotEmpty()) ? '1' : '0' }}"
    data-paused="{{ $paused ? '1' : '0' }}"
    data-has-zones="{{ $hasZones ? '1' : '0' }}"
    data-wa-base="{{ $waBase }}"
    data-has-wa="{{ $waRaw !== '' ? '1' : '0' }}"
    data-business-name="{{ $restaurant->business?->name }}"
    data-restaurant-lat="{{ $restaurant->latitude }}"
    data-restaurant-lng="{{ $restaurant->longitude }}"
    data-default-lat="4.7110"
    data-default-lng="-74.0721">
    <header class="menu-top">
        <div class="restaurant-brand">
            @if($restaurant->business?->logo_path)
                <img src="{{ asset('storage/'.$restaurant->business->logo_path) }}" alt="Logo de {{ $restaurant->business->name }}">
            @else
                <div class="brand-fallback">{{ strtoupper(substr($restaurant->business?->name ?? 'R',0,1)) }}</div>
            @endif
            <div class="brand-copy">
                <div class="restaurant-name">{{ $restaurant->business?->name }}</div>
                <div class="restaurant-subtitle">Domicilio</div>
            </div>
        </div>
    </header>

    <main class="menu-main">
        <div class="menu-intro-grid">
            <section class="menu-hero" aria-label="Pedido a domicilio">
                @if($restaurant->cover_path)
                    <img src="{{ asset('storage/'.$restaurant->cover_path) }}" alt="{{ $restaurant->business?->name }}" fetchpriority="high">
                @endif
                <div class="menu-hero-content">
                    <span class="eyebrow">Pide a domicilio</span>
                    <h1>{{ $restaurant->business?->name }}</h1>
                    <p>{{ $restaurant->description ?: 'Elige tus platos y te los llevamos hasta la puerta.' }}</p>
                </div>
            </section>

            <aside class="guest-panel">
                <div class="welcome-card">
                    <div class="welcome-icon">✦</div>
                    <div>
                        @if(! $ordersOpen)
                            <strong>No disponible</strong>
                            <p>{{ $availability['message'] }}</p>
                        @elseif($restaurant->delivery_paused)
                            <strong>Entrega pausada</strong>
                            <p>Estamos pausando los domicilios en este momento. Vuelve pronto.</p>
                        @elseif(! $hasZones)
                            <strong>Zonas de entrega en configuración</strong>
                            <p>Este restaurante todavía no tiene zonas de entrega activas. Intenta más tarde.</p>
                        @else
                            <strong>Pide a domicilio</strong>
                            <p>Elige tus platos, elige tu zona y paga al confirmar por WhatsApp.</p>
                        @endif
                    </div>
                </div>
                <div class="service-note">
                    <span class="service-dot"></span>
                    <div>
                        <strong>{{ ! $ordersOpen ? 'No está recibiendo pedidos' : ($restaurant->delivery_paused ? 'Entrega pausada' : 'Recibiendo pedidos') }}</strong>
                        <small>{{ $restaurant->serviceStatusLabel() }} · Información actualizada por el restaurante.</small>
                    </div>
                </div>
            </aside>
        </div>

        <section class="menu-tools" aria-label="Buscar y filtrar el menú">
            <div class="search-wrap">
                <label class="search">
                    <span aria-hidden="true">⌕</span>
                    <input id="deliverySearch" type="search" placeholder="Buscar platos, bebidas o ingredientes…" aria-label="Buscar en el menú" autocomplete="off">
                    <button id="deliveryClearSearch" class="clear-search hidden" type="button" aria-label="Limpiar búsqueda">×</button>
                </label>
            </div>
            <nav class="categories" aria-label="Categorías">
                <button class="category-btn active" type="button" data-category-btn data-category="all">Todos</button>
                @foreach($categories as $categoryName)
                    <button class="category-btn" type="button" data-category-btn data-category="{{ $categoryName }}">{{ $categoryName }}</button>
                @endforeach
            </nav>
        </section>

        <section class="menu-section" data-delivery-catalog>
            <div class="menu-section-title">
                <div><span class="eyebrow">Carta</span><h2>Productos</h2></div>
                <span class="catalog-meta">{{ $products->count() }} opciones</span>
            </div>

            @if($products->isEmpty())
                <div class="empty-state">No hay productos disponibles en este momento.</div>
            @else
                <div class="product-list">
                    @foreach($products as $product)
                        <article class="menu-product"
                            data-product-card
                            data-product-id="{{ $product->id }}"
                            data-price="{{ (float)$product->price }}"
                            data-category-name="{{ $product->category?->name }}"
                            data-search="{{ strtolower($product->name.' '.$product->description.' '.$product->category?->name) }}">
                            <button class="product-main" type="button" data-open-delivery-product="{{ $product->id }}" aria-label="Ver detalles de {{ $product->name }}">
                                <div class="product-photo image-frame">
                                    @if($product->image_path)<img src="{{ asset('storage/'.$product->image_path) }}" alt="{{ $product->name }}" loading="lazy">@endif
                                    <span class="image-fallback" aria-hidden="true">{{ strtoupper(substr($product->name,0,1)) }}</span>
                                </div>
                                <div class="product-copy">
                                    <div class="product-category">{{ $product->category?->name }}</div>
                                    <h3>{{ $product->name }}</h3>
                                    @if($product->description)<p>{{ \Illuminate\Support\Str::limit($product->description,70) }}</p>@endif
                                    <div class="menu-price">${{ number_format((float)$product->price,0,',','.') }}</div>
                                </div>
                            </button>
                            <button class="add-btn" type="button" data-add-product="{{ $product->id }}" aria-label="Agregar {{ $product->name }}">+</button>
                        </article>
                        <script type="application/json" data-product-json>{!! json_encode(['id'=>$product->id,'name'=>$product->name,'description'=>$product->description,'category'=>$product->category?->name,'price'=>(float)$product->price,'image'=>$product->image_path?asset('storage/'.$product->image_path):null], JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP) !!}</script>
                    @endforeach
                </div>

                <div id="deliveryEmpty" class="empty-state hidden" role="status">
                    <div class="empty-icon">⌕</div>
                    <strong>No encontramos coincidencias</strong>
                    <p>Prueba con otro nombre o categoría.</p>
                </div>
            @endif
        </section>
    </main>
</div>

<button id="deliveryCartBar" class="cart-bar hidden" type="button" data-open-cart>
        <span><span class="cart-count" data-cart-count>0</span> Ver carrito</span>
        <strong data-cart-total>$0</strong>
    </button>

    <dialog id="deliveryCart" class="client-dialog" aria-labelledby="deliveryCartTitle">
        <div class="dialog-body">
            <div class="dialog-cart-header">
                <div><span class="eyebrow">Antes de enviar</span><h2 id="deliveryCartTitle">Tu carrito</h2></div>
                <button class="dialog-close dialog-close-static" type="button" data-close-cart aria-label="Cerrar">✕</button>
            </div>

            <div id="deliveryCartItems"></div>
            <div id="deliveryCartEmpty" class="small muted hidden">Tu carrito está vacío. Agrega productos del menú.</div>

            <div class="field-block">
                <label for="deliveryZone">Zona de entrega</label>
                <select id="deliveryZone" style="{{ $inputStyle }}">
                    @if($activeZones->isEmpty())
                        <option value="">Sin zonas configuradas</option>
                    @else
                        <option value="">Selecciona tu zona</option>
                        @foreach($activeZones as $zone)
                            <option value="{{ $zone->id }}" data-fee="{{ (float) $zone->delivery_fee }}">{{ $zone->name }} · ${{ number_format((float)$zone->delivery_fee,0,',','.') }}</option>
                        @endforeach
                    @endif
                </select>
                <small class="field-error" data-error-for="zone_id" role="alert"></small>
                @if(! $hasZones)
                    <small class="field-hint">El restaurante aún no tiene zonas de entrega activas.</small>
                @endif
            </div>

            <div class="field-block">
                <label for="deliveryName">Nombre</label>
                <input id="deliveryName" type="text" maxlength="120" autocomplete="name" style="{{ $inputStyle }}">
                <small class="field-error" data-error-for="customer_name" role="alert"></small>
            </div>
            <div class="field-block">
                <label for="deliveryPhone">Teléfono</label>
                <input id="deliveryPhone" type="tel" maxlength="40" autocomplete="tel" style="{{ $inputStyle }}">
                <small class="field-error" data-error-for="customer_phone" role="alert"></small>
            </div>
            <div class="field-block">
                <label for="deliveryAddress">Dirección</label>
                <input id="deliveryAddress" type="text" maxlength="500" autocomplete="street-address" style="{{ $inputStyle }}">
                <small class="field-error" data-error-for="customer_address" role="alert"></small>
            </div>

            <div class="field-block">
                <label for="deliveryRef">Ubicación en el mapa <span>(obligatoria para domicilio)</span></label>
                <input id="deliveryRef" type="text" maxlength="500" placeholder="Dirección o referencia, ej. Avenida La Playa, barrio Centro" style="{{ $inputStyle }}">
                <div class="map-actions">
                    <button id="deliverySearchMap" class="map-btn" type="button">Buscar en mapa</button>
                    <button id="deliveryLocate" class="map-btn" type="button">Mi ubicación</button>
                    <button id="deliveryMapToggle" class="map-btn map-btn-ghost" type="button" aria-expanded="false" aria-controls="deliveryMap">Marcar punto en el mapa</button>
                </div>
                <div id="deliveryMap" class="delivery-map hidden"></div>
                <div id="deliveryPinStatus" class="pin-status warn" role="status" aria-live="polite">⚠️ Falta marcar tu ubicación en el mapa</div>
                <small class="field-hint" id="deliveryMapStatus" role="status" aria-live="polite">Toca «Marcar punto en el mapa» para afinar tu ubicación exacta.</small>
                <small class="field-error" data-error-for="delivery_latitude" role="alert"></small>
                <input type="hidden" id="deliveryLat">
                <input type="hidden" id="deliveryLng">
                <input type="hidden" id="deliveryReference">
            </div>

            <div class="field-block">
                <label for="deliveryNotes">¿Algo que debamos saber? <span>(opcional)</span></label>
                <textarea id="deliveryNotes" class="note" maxlength="500" placeholder="Ej. Sin cebolla o indicaciones para llegar."></textarea>
            </div>

            <div class="field-block">
                <label>Método de pago</label>
                @include('public.partials.payment_methods', ['paymentMethods' => $paymentMethods, 'paymentProofRequired' => $paymentProofRequired, 'cashUnavailable' => $cashUnavailable, 'cashWindowLabel' => $cashWindowLabel])
                <small class="field-error" data-error-for="payment_method" role="alert"></small>
            </div>

            <div class="cart-total"><span>Subtotal</span><strong data-subtotal>$0</strong></div>
            <div class="cart-total"><span>Envío</span><strong data-shipping>$0</strong></div>
            <div class="cart-total" style="border-top:1px solid var(--m-line);padding-top:12px"><span>Total</span><strong class="menu-price" data-total>$0</strong></div>

            <div data-feedback class="field-error" role="alert" aria-live="polite"></div>
            <button id="deliverySubmit" class="dialog-action" type="button" disabled>Enviar pedido</button>
        </div>
    </dialog>

    <dialog id="deliveryProductDialog" class="client-dialog" aria-labelledby="deliveryProductTitle">
        <div class="dialog-hero image-frame">
            <img id="deliveryProductImage" alt="">
            <span id="deliveryProductFallback" class="image-fallback dialog-fallback" aria-hidden="true">P</span>
            <button class="dialog-close" type="button" data-close-product aria-label="Cerrar">←</button>
        </div>
        <div class="dialog-body">
            <div class="dialog-title-row"><h2 id="deliveryProductTitle"></h2><div id="deliveryProductPrice" class="menu-price dialog-price"></div></div>
            <div id="deliveryProductCategory" class="product-category"></div>
            <p id="deliveryProductDescription" class="dialog-desc"></p>
            <div class="qty-row"><strong>Cantidad</strong><div class="qty"><button id="deliveryProductMinus" type="button" aria-label="Quitar uno">−</button><strong id="deliveryProductQty">1</strong><button id="deliveryProductPlus" type="button" aria-label="Agregar uno">+</button></div></div>
            <div class="field-block">
                <label for="deliveryProductNote">Nota para este plato <span>(opcional)</span></label>
                <textarea id="deliveryProductNote" class="note" maxlength="500" placeholder="Ej. sin cebolla, bien cocido o alguna indicación."></textarea>
            </div>
            <button id="deliveryProductAdd" class="dialog-action" type="button">Agregar al carrito</button>
        </div>
    </dialog>

    <div id="deliveryToast" class="menu-toast" role="status" aria-live="polite" aria-atomic="true"></div>

<section id="deliverySuccess" class="menu-section hidden" aria-live="polite">
    <div class="track-card">
        <div class="eyebrow">Pedido registrado</div>
        <strong style="display:block;font-size:1.15rem;margin:4px 0 8px">Espera la confirmación por WhatsApp</strong>
        <p class="small" style="color:#a6afa9;margin:0 0 12px">Registramos tu pedido. Envía el mensaje por WhatsApp para confirmar el pago y que el restaurante lo valide.</p>
        <div class="track-lines">
            <div class="track-line"><span>Pedido</span><strong id="successOrderNumber">—</strong></div>
            <div class="track-line"><span>Método de pago</span><strong id="successPaymentMethod">—</strong></div>
            <div class="track-line" style="font-size:1.05rem;border-top:1px solid #26332f;padding-top:10px"><strong>Total</strong><strong style="color:#e1c178" id="successTotal">$0</strong></div>
        </div>
        <a id="successWhatsapp" class="client-btn hidden" href="#" target="_blank" rel="noopener">Enviar pedido por WhatsApp y pagar</a>
        <a id="successTracking" class="text-action" href="#" style="display:inline-block;margin-top:14px">Ver seguimiento →</a>
        <p class="small hidden" id="successNoWhatsapp" style="color:#a6afa9;margin:12px 0 0">El restaurante no configuró un número de WhatsApp. Revisa el seguimiento del pedido.</p>
    </div>
</section>
@endsection

@push('head')
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<style>
.field-error{display:block;margin-top:5px;font-size:.8rem;line-height:1.3;color:#f0a6a6;font-weight:600}
.field-error:empty{display:none}
.is-invalid{border-color:#e5484d !important;box-shadow:0 0 0 2px rgba(229,72,77,.25) !important}
.map-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px}
.map-btn{border:1px solid #2aa397;background:linear-gradient(180deg,#108d82,#08635c);color:#fff;border-radius:12px;padding:11px 14px;font-weight:800;font-size:.82rem;min-height:44px;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:6px;transition:filter .18s ease,transform .14s ease}
.map-btn:hover{filter:brightness(1.08)}
.map-btn:active{transform:scale(.97)}
.map-btn-ghost{background:#0b1513;border-color:#29443d;color:var(--m-text)}
.delivery-map{height:220px;border-radius:16px;overflow:hidden;margin-top:10px;border:1px solid #29443d;background:#0b1513}
.delivery-map .leaflet-container{border-radius:16px}
.pin-status{margin-top:8px;padding:9px 11px;border-radius:12px;font-size:.8rem;font-weight:700;border:1px solid}
.pin-status.warn{background:#3b2418;border-color:#7a4a24;color:#ffd2a1}
.pin-status.ok{background:#123d2a;border-color:#245b41;color:#baf4d2}
@media(max-width:359px){.map-btn{flex:1 1 100%}}
</style>
@endpush

@push('scripts')
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script src="{{ asset('js/payment-methods.js') }}" defer></script>
<script>
(()=>{
 const root=document.querySelector('[data-delivery-root]');if(!root)return;
 const endpoint=root.dataset.endpoint;
 const restaurantId=Number(root.dataset.restaurantId);
 const canOrder=root.dataset.canOrder==='1';
 const hasWa=root.dataset.hasWa==='1';
 const waBase=root.dataset.waBase||'';
 const businessName=root.dataset.businessName||'';
 const cartKey=`delivery_cart_${restaurantId}`;
 const noteKey=`delivery_note_${restaurantId}`;
 const zoneKey=`delivery_zone_${restaurantId}`;
 const submitKey=`delivery_submit_key_${restaurantId}`;
 const reduced=window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
 const money=n=>new Intl.NumberFormat('es-CO',{style:'currency',currency:'COP',maximumFractionDigits:0}).format(Number(n)||0);
 const $=sel=>document.querySelector(sel);
 const escapeHtml=s=>String(s).replace(/[&<>'"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
 function getSubmitKey(){
  let key='';
  try{key=localStorage.getItem(submitKey)||'';}catch(_){}
  key=key.trim();
  if(!key){
   key=window.crypto?.randomUUID?window.crypto.randomUUID():String(Date.now())+'-'+Math.random().toString(36).slice(2);
   try{localStorage.setItem(submitKey,key);}catch(_){}
  }
  return key;
 }
 function clearSubmitKey(){try{localStorage.removeItem(submitKey);}catch(_){}}
 const products={};
 document.querySelectorAll('[data-product-json]').forEach(s=>{try{const p=JSON.parse(s.textContent);products[p.id]=p;}catch(_){}});

 const cartBar=$('#deliveryCartBar');
 const cartDialog=$('#deliveryCart');
 const cartItemsEl=$('#deliveryCartItems');
 const emptyEl=$('#deliveryCartEmpty');
 const zoneSelect=$('#deliveryZone');
 const nameInput=$('#deliveryName');
 const phoneInput=$('#deliveryPhone');
 const addressInput=$('#deliveryAddress');
 const notesInput=$('#deliveryNotes');
 const refInput=$('#deliveryRef');
 const mapEl=$('#deliveryMap');
 const mapStatus=$('#deliveryMapStatus');
 const pinStatus=$('#deliveryPinStatus');
 const searchMapBtn=$('#deliverySearchMap');
 const locateBtn=$('#deliveryLocate');
 const mapToggleBtn=$('#deliveryMapToggle');
 const latInput=$('#deliveryLat');
 const lngInput=$('#deliveryLng');
 const referenceInput=$('#deliveryReference');
 const productDialog=$('#deliveryProductDialog');
 const productImage=$('#deliveryProductImage');
 const productFallback=$('#deliveryProductFallback');
 const productTitle=$('#deliveryProductTitle');
 const productCategory=$('#deliveryProductCategory');
 const productDescription=$('#deliveryProductDescription');
 const productPrice=$('#deliveryProductPrice');
 const productQtyEl=$('#deliveryProductQty');
 const productNote=$('#deliveryProductNote');
 const productAddBtn=$('#deliveryProductAdd');
 const fb=$('[data-feedback]');
 const submitBtn=$('#deliverySubmit');
 const toastEl=$('#deliveryToast');

 let cart=[];
 try{cart=JSON.parse(localStorage.getItem(cartKey)||'[]');if(!Array.isArray(cart))cart=[];}catch(_){cart=[];}
 cart=cart.filter(i=>i&&products[i.product_id]).map(({product_id,name,price,image,quantity,note})=>({product_id,name,price:Number(price)||0,image,quantity:Math.max(1,Number(quantity)||1),note:note||null}));

 let toastTimer=null;
 function toast(message,type='ok'){
   if(!toastEl)return;
   clearTimeout(toastTimer);
   toastEl.textContent=message;
   toastEl.dataset.type=type;
   toastEl.classList.add('show');
   toastTimer=setTimeout(()=>toastEl.classList.remove('show'),2000);
 }
 function save(){try{localStorage.setItem(cartKey,JSON.stringify(cart));}catch(_){}}
 function count(){return cart.reduce((n,i)=>n+i.quantity,0);}
 function subtotal(){return cart.reduce((s,i)=>s+i.price*i.quantity,0);}
 function zoneFee(){const opt=zoneSelect?.selectedOptions?.[0];return opt?Number(opt.dataset.fee)||0:0;}
 function total(){return subtotal()+zoneFee();}

 const DEFAULT_LAT=parseFloat(root.dataset.defaultLat)||4.7110;
 const DEFAULT_LNG=parseFloat(root.dataset.defaultLng)||-74.0721;
 const restLat=parseFloat(root.dataset.restaurantLat);
 const restLng=parseFloat(root.dataset.restaurantLng);
 const hasRestCoords=Number.isFinite(restLat)&&Number.isFinite(restLng)&&!(restLat===0&&restLng===0);
 let map=null,marker=null,mapVisible=false,pinConfirmed=false,locating=false;

 function updatePinStatus(){
   if(!pinStatus)return;
   if(pinConfirmed){
     pinStatus.textContent='📍 Ubicación confirmada en el mapa';
     pinStatus.classList.add('ok');
     pinStatus.classList.remove('warn');
   }else{
     pinStatus.textContent='⚠️ Falta marcar tu ubicación en el mapa';
     pinStatus.classList.add('warn');
     pinStatus.classList.remove('ok');
   }
 }

 function setMapStatus(text,type=''){
   if(!mapStatus)return;
   mapStatus.textContent=text;
   mapStatus.dataset.type=type;
 }
 function writePin(lat,lng){
   if(latInput)latInput.value=String(lat);
   if(lngInput)lngInput.value=String(lng);
 }
 function ensureMarker(lat,lng){
   const L=window.L;
   if(!L||!map)return null;
   if(marker){marker.setLatLng([lat,lng]);return marker;}
   marker=L.marker([lat,lng],{draggable:true}).addTo(map);
   marker.on('dragend',()=>{const p=marker.getLatLng();applyPin(p.lat,p.lng,false);setMapStatus('Pin actualizado. Revisa que sea tu dirección.','ok');});
   return marker;
 }
 function applyPin(lat,lng,center=true){
   if(!Number.isFinite(lat)||!Number.isFinite(lng))return;
   ensureMarker(lat,lng);
   if(center&&map)map.setView([lat,lng],Math.max(map.getZoom(),16));
   writePin(lat,lng);
   pinConfirmed=true;
   updatePinStatus();
 }
 function initMap(){
   if(map)return;
   const L=window.L;
   if(!L){
     if(mapEl)mapEl.innerHTML='<div style="padding:14px;color:#f0a6a6;font-size:.85rem">El mapa no está disponible ahora. Escribe tu dirección y el restaurante la usará.</div>';
     return;
   }
   const startLat=hasRestCoords?restLat:DEFAULT_LAT;
   const startLng=hasRestCoords?restLng:DEFAULT_LNG;
   map=L.map(mapEl,{scrollWheelZoom:false}).setView([startLat,startLng],15);
   L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'&copy; OpenStreetMap'}).addTo(map);
   ensureMarker(startLat,startLng);
   map.on('click',event=>{applyPin(event.latlng.lat,event.latlng.lng);setMapStatus('Pin movido. Revisa que sea tu dirección.','ok');});
   setMapStatus(hasRestCoords?'Mapa centrado en el restaurante. Arrastra el pin a tu dirección.':'Mueve el pin a tu dirección o usa tu ubicación actual.','');
 }
 function openCart(){
   if(!cartDialog)return;
   if(!cartDialog.open)cartDialog.showModal();
   requestAnimationFrame(()=>{if(mapVisible){initMap();if(map)map.invalidateSize();}});
 }
 function showMap(){
   if(mapEl)mapEl.classList.remove('hidden');
   mapVisible=true;
   if(mapToggleBtn){mapToggleBtn.setAttribute('aria-expanded','true');mapToggleBtn.textContent='Ocultar mapa';}
   initMap();
   requestAnimationFrame(()=>{if(map)map.invalidateSize();});
 }
 function hideMap(){
   if(mapEl)mapEl.classList.add('hidden');
   mapVisible=false;
   if(mapToggleBtn){mapToggleBtn.setAttribute('aria-expanded','false');mapToggleBtn.textContent='Marcar punto en el mapa';}
 }

 function render(){
   if(!cart.length){
     cartItemsEl.innerHTML='';
     emptyEl.classList.remove('hidden');
   }else{
     emptyEl.classList.add('hidden');
     cartItemsEl.innerHTML=cart.map((item,idx)=>`<div class="cart-item"><div class="cart-thumb">${item.image?`<img src="${escapeHtml(item.image)}" alt="${escapeHtml(item.name)}">`:''}</div><div><strong>${escapeHtml(item.name)}</strong><div class="small muted">${money(item.price)} c/u</div>${item.note?`<div class="small muted" style="margin-top:2px">${escapeHtml(item.note)}</div>`:''}</div><div class="cart-controls"><div class="qty"><button type="button" data-dec="${idx}" aria-label="Quitar uno">−</button><strong>${item.quantity}</strong><button type="button" data-inc="${idx}" aria-label="Agregar uno">+</button></div><button type="button" class="remove-item" data-remove="${idx}">Quitar</button></div></div>`).join('');
   }
   const items=count();
   if(cartBar){
     cartBar.classList.toggle('hidden',!cart.length);
     cartBar.querySelector('[data-cart-count]').textContent=items;
     cartBar.querySelector('[data-cart-total]').textContent=money(zoneSelect?.value?total():subtotal());
   }
   const sub=$('[data-subtotal]');if(sub)sub.textContent=money(subtotal());
   const fee=$('[data-shipping]');if(fee)fee.textContent=money(zoneFee());
   const tot=$('[data-total]');if(tot)tot.textContent=money(total());
   if(submitBtn)submitBtn.disabled=!canOrder||!cart.length||!zoneSelect||!zoneSelect.value;
   try{localStorage.setItem(zoneKey,zoneSelect?.value||'');}catch(_){}
 }

 function addProduct(id,quantity=1,note=null){
   if(!canOrder){toast('El servicio de domicilio no está disponible en este momento.','warn');return false;}
   const p=products[id];
   if(!p)return false;
   const qty=Math.max(1,Math.min(20,Number(quantity)||1));
   const cleanNote=(note||'').trim()||null;
   const existing=cart.find(i=>i.product_id===id);
   if(existing){existing.quantity=Math.min(20,existing.quantity+qty);if(cleanNote)existing.note=cleanNote;}
   else{cart.push({product_id:p.id,name:p.name,price:Number(p.price)||0,image:p.image,quantity:qty,note:cleanNote});}
   save();render();toast(`${p.name} agregado`);
   return true;
 }

 let selectedProduct=null,selectedQty=1;

 function openProduct(id){
   const p=products[id];
   if(!p)return;
   selectedProduct=p;
   selectedQty=1;
   if(productTitle)productTitle.textContent=p.name||'';
   if(productCategory)productCategory.textContent=p.category||'';
   if(productDescription)productDescription.textContent=p.description||'Sin descripción disponible.';
   if(productPrice)productPrice.textContent=money(p.price);
   if(productQtyEl)productQtyEl.textContent='1';
   if(productNote)productNote.value='';
   if(productImage){
     if(p.image){productImage.src=p.image;productImage.alt=p.name||'';productImage.style.display='';}
     else{productImage.removeAttribute('src');productImage.style.display='none';}
   }
   if(productFallback)productFallback.textContent=String(p.name||'P').trim().charAt(0).toUpperCase()||'P';
   if(productDialog&&!productDialog.open)productDialog.showModal();
 }
 function updateProductQty(delta){
   selectedQty=Math.max(1,Math.min(20,selectedQty+delta));
   if(productQtyEl)productQtyEl.textContent=String(selectedQty);
 }

 function clearErrors(){
   document.querySelectorAll('[data-error-for]').forEach(el=>{el.textContent='';});
   document.querySelectorAll('.is-invalid').forEach(el=>el.classList.remove('is-invalid'));
   if(fb)fb.textContent='';
 }
 function setError(key,message){
   const box=document.querySelector('[data-error-for="'+key+'"]');
   if(box)box.textContent=message;
   const field=key==='zone_id'?zoneSelect:key==='customer_name'?nameInput:key==='customer_phone'?phoneInput:key==='customer_address'?addressInput:null;
   if(field)field.classList.add('is-invalid');
 }
 function focusError(key){
   const target=key==='zone_id'?zoneSelect:key==='customer_name'?nameInput:key==='customer_phone'?phoneInput:key==='customer_address'?addressInput:key==='delivery_latitude'?mapEl:null;
   if(!target)return;
   target.scrollIntoView({behavior:reduced?'auto':'smooth',block:'center'});
   if(typeof target.focus==='function')target.focus({preventScroll:true});
 }
 function normalizeKey(key){
   if(key==='zone_id'||key==='customer_name'||key==='customer_phone'||key==='customer_address'||key==='payment_method')return key;
   if(key==='delivery_latitude'||key==='delivery_longitude'||key==='delivery_reference')return 'delivery_latitude';
   return null;
 }

 document.addEventListener('click',event=>{
   const addBtn=event.target.closest('[data-add-product]');
   if(addBtn){addProduct(Number(addBtn.dataset.addProduct));addBtn.classList.add('is-added');setTimeout(()=>addBtn.classList.remove('is-added'),420);return;}

   const inc=event.target.closest('[data-inc]');
   if(inc){const i=Number(inc.dataset.inc);if(cart[i]){cart[i].quantity=Math.min(20,cart[i].quantity+1);save();render();}return;}

   const dec=event.target.closest('[data-dec]');
   if(dec){const i=Number(dec.dataset.dec);if(cart[i]){cart[i].quantity-=1;if(cart[i].quantity<=0)cart.splice(i,1);save();render();}return;}

   const remove=event.target.closest('[data-remove]');
   if(remove){const i=Number(remove.dataset.remove);cart.splice(i,1);save();render();return;}

   const openProductBtn=event.target.closest('[data-open-delivery-product]');
   if(openProductBtn){openProduct(Number(openProductBtn.dataset.openDeliveryProduct));return;}
   if(event.target.closest('[data-close-product]')){productDialog?.close();return;}

   if(event.target.closest('[data-open-cart]')){openCart();return;}
   if(event.target.closest('[data-close-cart]')){cartDialog?.close();return;}
 });

 mapToggleBtn?.addEventListener('click',()=>{mapVisible?hideMap():showMap();});
 $('#deliveryProductMinus')?.addEventListener('click',()=>updateProductQty(-1));
 $('#deliveryProductPlus')?.addEventListener('click',()=>updateProductQty(1));
 productAddBtn?.addEventListener('click',()=>{
   if(!selectedProduct)return;
   if(addProduct(selectedProduct.id,selectedQty,productNote?.value||null))productDialog?.close();
 });

 zoneSelect?.addEventListener('change',render);
 notesInput?.addEventListener('input',()=>{try{localStorage.setItem(noteKey,notesInput.value);}catch(_){}});

 if(notesInput)notesInput.value=localStorage.getItem(noteKey)||'';
 const savedZone=localStorage.getItem(zoneKey)||'';
 if(savedZone&&zoneSelect&&[...zoneSelect.options].some(o=>o.value===savedZone)){zoneSelect.value=savedZone;}

 refInput?.addEventListener('input',()=>{if(referenceInput)referenceInput.value=refInput.value;});

 searchMapBtn?.addEventListener('click',async()=>{
   const q=(refInput?.value||'').trim();
   if(!q){setMapStatus('Escribe una dirección o referencia para buscar en el mapa.','warn');refInput?.focus();return;}
   showMap();
   setMapStatus('Buscando en el mapa…','');
   try{
     const url='https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&accept-language=es&q='+encodeURIComponent(q);
     const res=await fetch(url,{headers:{'Accept':'application/json'}});
     if(!res.ok)throw new Error('nominatim');
     const data=await res.json();
     if(!Array.isArray(data)||!data.length){setMapStatus('No encontramos esa dirección. Prueba con calle y barrio, o mueve el pin manualmente.','warn');return;}
     const hit=data[0];
     const lat=Number(hit.lat),lng=Number(hit.lon);
     if(!Number.isFinite(lat)||!Number.isFinite(lng)){setMapStatus('La búsqueda no devolvió una ubicación válida. Mueve el pin manualmente.','warn');return;}
     initMap();
     applyPin(lat,lng);
     if(referenceInput)referenceInput.value=q;
     if(addressInput&&!addressInput.value.trim())addressInput.value=String(hit.display_name||q).slice(0,500);
     setMapStatus('Pin movido a: '+(hit.display_name||q),'ok');
   }catch(_){
     setMapStatus('No pudimos buscar la dirección ahora. Mueve el pin manualmente o inténtalo de nuevo.','warn');
   }
 });

 locateBtn?.addEventListener('click',()=>{
   if(locating)return;
   if(!navigator.geolocation){setMapStatus('Tu navegador no permite la ubicación actual. Mueve el pin manualmente.','warn');return;}
   showMap();
   if(!map){setMapStatus('El mapa no está disponible ahora. Escribe tu dirección y el restaurante la usará.','warn');return;}
   locating=true;
   const label=locateBtn.textContent;
   locateBtn.disabled=true;locateBtn.textContent='Ubicando…';
   const finish=()=>{locating=false;locateBtn.disabled=false;locateBtn.textContent=label;};
   setMapStatus('Obteniendo tu ubicación…','');
   navigator.geolocation.getCurrentPosition(
     position=>{finish();applyPin(position.coords.latitude,position.coords.longitude);setMapStatus('Ubicación actual aplicada. Ajusta el pin si hace falta.','ok');},
     ()=>{finish();setMapStatus('No pudimos obtener tu ubicación. Revisa los permisos o mueve el pin manualmente.','warn');},
     {enableHighAccuracy:true,timeout:10000,maximumAge:60000}
   );
 });

 const search=$('#deliverySearch');
 const clearSearch=$('#deliveryClearSearch');
 const catalog=root.querySelector('[data-delivery-catalog]');
 function applyFilters(){
   const q=(search?.value||'').trim().toLowerCase();
   const active=root.querySelector('[data-category-btn].active')?.dataset.category||'all';
   let visible=0;
   root.querySelectorAll('[data-product-card]').forEach(card=>{
     const hay=(card.dataset.search||'').toLowerCase();
     const cat=card.dataset.categoryName||'';
     const show=(!q||hay.includes(q))&&(active==='all'||cat===active);
     card.classList.toggle('hidden',!show);
     if(show)visible++;
   });
   root.querySelector('#deliveryEmpty')?.classList.toggle('hidden',visible>0);
 }
 search?.addEventListener('input',()=>{clearSearch?.classList.toggle('hidden',!(search.value||''));applyFilters();});
 clearSearch?.addEventListener('click',()=>{if(search)search.value='';clearSearch.classList.add('hidden');applyFilters();});
  root.querySelectorAll('[data-category-btn]').forEach(btn=>btn.addEventListener('click',()=>{
    root.querySelectorAll('[data-category-btn]').forEach(x=>x.classList.toggle('active',x===btn));
    applyFilters();
  }));

  if(!canOrder){document.querySelectorAll('[data-add-product]').forEach(b=>{b.disabled=true;b.setAttribute('aria-disabled','true');});}

 updatePinStatus();
 render();applyFilters();

 submitBtn?.addEventListener('click',async()=>{
   clearErrors();
   if(!canOrder){toast('El servicio de domicilio no está disponible en este momento.','warn');return;}
   if(!cart.length){if(fb)fb.textContent='Agrega al menos un producto antes de enviar el pedido.';return;}
   const zoneId=zoneSelect?.value;
   if(!zoneId){setError('zone_id','Selecciona tu zona de entrega para continuar.');focusError('zone_id');return;}
   const name=(nameInput?.value||'').trim();
   const phone=(phoneInput?.value||'').trim();
   const address=(addressInput?.value||'').trim();
   if(!name){setError('customer_name','Escribe tu nombre para continuar.');focusError('customer_name');return;}
   if(!phone){setError('customer_phone','Escribe tu teléfono para continuar.');focusError('customer_phone');return;}
   if(!address){setError('customer_address','Escribe tu dirección para continuar.');focusError('customer_address');return;}
   if(!pinConfirmed||!latInput?.value||!lngInput?.value){
     setError('delivery_latitude','Marca tu ubicación en el mapa antes de enviar el pedido.');
     showMap();
     setMapStatus('⚠️ Falta marcar tu ubicación: usa «Mi ubicación», busca tu dirección o toca el mapa.','warn');
     focusError('delivery_latitude');
     return;
   }
   const picker=document.querySelector('[data-payment-picker]');
   const method=picker&&window.PaymentMethodsUI?(window.PaymentMethodsUI.selected(picker)||'efectivo'):'efectivo';
   const digital=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.isDigital(picker):false;
   const proof=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.proofFile(picker):null;
   const cashAmount=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.cashAmount(picker):null;
   if(picker&&digital&&picker.dataset.proofRequired==='1'&&!proof){
     if(window.PaymentMethodsUI)window.PaymentMethodsUI.showError(picker,'Adjunta el comprobante (JPG, PNG o WEBP de hasta 5 MB) para continuar.');
     picker.scrollIntoView({behavior:reduced?'auto':'smooth',block:'center'});
     return;
   }
   if(picker&&window.PaymentMethodsUI)window.PaymentMethodsUI.showError(picker,'');
   const notes=(notesInput?.value||'').trim();
   const original=submitBtn.textContent;
   const latValue=latInput?.value?Number(latInput.value):NaN;
   const lngValue=lngInput?.value?Number(lngInput.value):NaN;
   const hasPin=Number.isFinite(latValue)&&Number.isFinite(lngValue);
   const mapReference=(refInput?.value||referenceInput?.value||'').trim()||null;
   submitBtn.disabled=true;submitBtn.textContent='Enviando…';
   const formData=new FormData();
   formData.append('restaurant_id',String(restaurantId));
   formData.append('items',JSON.stringify(cart.map(i=>({product_id:i.product_id,quantity:i.quantity,notes:i.note||null}))));
   formData.append('zone_id',String(Number(zoneId)));
   formData.append('customer_name',name);
   formData.append('customer_phone',phone);
   formData.append('customer_address',address);
   if(hasPin){formData.append('delivery_latitude',String(latValue));formData.append('delivery_longitude',String(lngValue));}
   if(mapReference)formData.append('delivery_reference',mapReference);
   if(notes)formData.append('notes',notes);
   formData.append('payment_method',method);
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
       clearErrors();
       const errors=data.errors||{};
       let firstKey=null,general='';
       Object.keys(errors).forEach(key=>{
         const msg=Array.isArray(errors[key])?errors[key][0]:String(errors[key]);
         const mapped=normalizeKey(key);
         if(mapped){setError(mapped,msg);if(!firstKey)firstKey=mapped;}
         else if(!general){general=msg;}
       });
       if(firstKey){if(firstKey==='delivery_latitude'){showMap();setMapStatus('⚠️ Falta marcar tu ubicación: usa «Mi ubicación», busca tu dirección o toca el mapa.','warn');}focusError(firstKey);}
       else if(fb){fb.textContent=general||data.message||'No se pudo enviar el pedido. Revisa los datos e inténtalo de nuevo.';}
       submitBtn.disabled=false;submitBtn.textContent=original;return;
     }

     const token=data.order?.tracking_token||data.reference?.tracking_token||data.token||'';
     const orderNumber=data.order?.order_number||data.reference?.order_number||'';
     const totalValue=Number(data.order?.total??data.total??0);
     const methodLabel=picker?.querySelector('input[name="payment_method"]:checked')?.closest('.payment-option')?.textContent?.trim()||(method==='efectivo'?'Efectivo':'Transferencia');

      cart=[];save();render();clearSubmitKey();
      try{localStorage.removeItem(cartKey);localStorage.removeItem(noteKey);}catch(_){}
     cartDialog?.close();
     catalog?.classList.add('hidden');
     root.querySelector('.menu-tools')?.classList.add('hidden');
     cartBar?.classList.add('hidden');

     const success=document.getElementById('deliverySuccess');
     success?.classList.remove('hidden');
     const setText=(id,val)=>{const el=document.getElementById(id);if(el)el.textContent=val;};
     setText('successOrderNumber',orderNumber||'—');
     setText('successPaymentMethod',methodLabel);
     setText('successTotal',money(totalValue));
     const track=document.getElementById('successTracking');
     if(track&&token)track.href='/pedido/'+encodeURIComponent(token);

     const wa=document.getElementById('successWhatsapp');
     const noWa=document.getElementById('successNoWhatsapp');
     const notification=data.notification||{};
     const automatedSent=typeof data.whatsapp_sent==='boolean'?data.whatsapp_sent:(notification.success===true&&notification.driver&&notification.driver!=='wa_me');
     if(hasWa&&waBase&&!automatedSent){
       const msg=[
         'Nuevo pedido a domicilio '+(orderNumber||''),
         businessName?('Negocio: '+businessName):'',
         'Total: '+money(totalValue),
         'Método de pago: '+methodLabel,
         token?('Seguimiento: '+window.location.origin+'/pedido/'+token):'',
         'Quedo a la espera de la confirmación del pedido y del pago por WhatsApp.'
       ].filter(Boolean).join('\n');
       const waUrl=waBase+'?text='+encodeURIComponent(msg);
       if(wa){wa.href=waUrl;wa.classList.remove('hidden');}
       try{window.open(waUrl,'_blank','noopener');}catch(_){}
     }else{
       wa?.classList.add('hidden');
       if(!hasWa||!waBase)noWa?.classList.remove('hidden');
     }
     success?.scrollIntoView({behavior:reduced?'auto':'smooth',block:'start'});
   }catch(_){
     if(fb)fb.textContent='Error de conexión. Intenta nuevamente.';
     submitBtn.disabled=false;submitBtn.textContent=original;
   }
 });
})();
</script>
@endpush
