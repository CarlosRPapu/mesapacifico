@extends('layouts.public')
@section('title',$restaurant->business?->name.' · Domicilio')
@section('content')
<?php
    $inputStyle = 'width:100%;background:linear-gradient(180deg,#08111e,#0b1625);border:1px solid rgba(122,231,255,.24);color:#eaf6ff;border-radius:12px;padding:11px 12px;box-shadow:inset 0 2px 6px rgba(0,0,0,.45)';
    $waRaw = trim((string) ($restaurant->whatsapp ?: $restaurant->phone));
    $waBase = $waRaw !== '' ? explode('?', app(\App\Services\WhatsApp\Drivers\WaMeLinkDriver::class)->link($waRaw, ''))[0] : '';
    $paymentMethods = app(\App\Services\PaymentMethodsService::class)->enabled($restaurant);
    $paymentProofRequired = $restaurant->paymentProofRequired();
    $cashUnavailable = $restaurant->cashEnabled() && ! $restaurant->acceptsCashNow();
    $cashWindowLabel = $restaurant->cashWindowLabel();
    $serviceActive = $serviceActive ?? $restaurant->isServiceActive();
    $availability = $restaurant->ordersAvailability();
    $ordersOpen = $availability['state'] === 'open';
    $deliveryPaused = $restaurant->deliveryPausedNow();
    $paused = $deliveryPaused || ! $ordersOpen;
    $categories = $products->map(fn ($p) => $p->category?->name)->filter()->unique()->values();
    $activeZones = $zones->where('active', true)->values();
    $visibleZones = $paused ? collect() : $activeZones;
    $hasZones = $activeZones->isNotEmpty();
    $heroCoverFile = $restaurant->cover_path ? storage_path('app/public/'.$restaurant->cover_path) : null;
    $heroCoverUrl = $heroCoverFile ? asset('storage/'.$restaurant->cover_path).'?v='.(file_exists($heroCoverFile) ? filemtime($heroCoverFile) : '1') : null;
?>
<div class="menu-shell" data-delivery-root
    data-endpoint="{{ route('order.flow.delivery') }}"
    data-restaurant-id="{{ $restaurant->id }}"
    data-can-order="{{ (! $paused && $hasZones && ($products->isNotEmpty() || (isset($combos) && $combos->isNotEmpty()))) ? '1' : '0' }}"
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
        <header class="restaurant-home {{ $restaurant->cover_path ? 'has-media' : 'no-media' }}" data-home-hero aria-label="Pedido a domicilio">
            <span class="restaurant-home-halo" aria-hidden="true"></span>
            <div class="restaurant-home-main">
                <div class="home-status {{ (! $ordersOpen || $deliveryPaused) ? 'is-paused' : '' }}">
                    <span class="home-status-dot" aria-hidden="true"></span>
                    <span>
                        @if(! $ordersOpen)
                            No está recibiendo pedidos · Domicilios
                        @elseif($deliveryPaused)
                            Entrega pausada · Domicilios
                        @else
                            Recibiendo pedidos · Domicilios
                        @endif
                    </span>
                </div>
                <h1 class="home-title">{{ $restaurant->business?->name }}</h1>
                <p class="home-description">{{ $restaurant->description ?: 'Elige tus platos y te los llevamos hasta la puerta.' }}</p>
                <div class="home-meta">
                    <span class="home-delivery-pill">
                        <span class="home-delivery-dot" aria-hidden="true"></span>
                        Entrega a domicilio · Confirmación por WhatsApp
                    </span>
                </div>
                @if(! $ordersOpen)
                    <p class="home-notice">{{ $availability['message'] }}</p>
                @elseif($deliveryPaused)
                    <p class="home-notice">Estamos pausando los domicilios en este momento. Vuelve pronto.</p>
                @elseif(! $hasZones)
                    <p class="home-notice">Las zonas de entrega están en configuración. Intenta más tarde.</p>
                @endif
            </div>
            @if($heroCoverUrl)
                <div class="restaurant-home-media" aria-hidden="true" data-hero-media data-hero-cover="{{ $heroCoverUrl }}" style="--hero-cover:url('{{ $heroCoverUrl }}')"></div>
            @endif
        </header>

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

        @if(isset($combos) && $combos->isNotEmpty())
            <section id="deliveryCombosSection" class="menu-section combos-section" aria-label="Combos disponibles">
                <div class="menu-section-title">
                    <div><span class="eyebrow">Para compartir</span><h2>Combos</h2></div>
                    <span class="catalog-meta">{{ $combos->count() }} {{ $combos->count() === 1 ? 'combo' : 'combos' }}</span>
                </div>
                <div class="product-list">
                    @foreach($combos as $combo)
                        <article class="menu-product combo-product" data-delivery-combo-card="{{ $combo->id }}">
                            <div class="product-main">
                                <div class="product-photo image-frame">
                                    @if($combo->image_path)<img src="{{ asset('storage/'.$combo->image_path) }}" alt="{{ $combo->name }}" loading="lazy" decoding="async">@endif
                                    <span class="image-fallback" aria-hidden="true">{{ strtoupper(substr($combo->name,0,1)) }}</span>
                                </div>
                                <div class="product-copy">
                                    <div class="product-category">Combo</div>
                                    <h3>{{ $combo->name }}</h3>
                                    <p>{{ $combo->description }}</p>
                                    <div class="small muted">
                                        @foreach($combo->componentSnapshot() as $component)
                                            {{ $component['quantity'] }}× {{ $component['product_name'] }}@if(! $loop->last) · @endif
                                        @endforeach
                                    </div>
                                    <div class="menu-price">${{ number_format($combo->price,0,',','.') }}</div>
                                </div>
                            </div>
                            <div class="add-control" data-add-control="{{ $combo->id }}" data-add-kind="combo">
                                <button class="add-trigger" type="button" data-add-combo="{{ $combo->id }}" aria-label="Agregar {{ $combo->name }}">
                                    <span class="add-trigger-dot" aria-hidden="true"></span>
                                    <span class="add-trigger-label">Agregar</span>
                                </button>
                                <div class="qty-control hidden" data-qty-bar role="group" aria-label="Cantidad de {{ $combo->name }}">
                                    <button class="qty-btn" type="button" data-qty-dec-combo="{{ $combo->id }}" aria-label="Quitar una unidad de {{ $combo->name }}">−</button>
                                    <span class="qty-readout">
                                        <strong class="qty-value" data-qty-value aria-live="polite">1</strong>
                                        <small class="qty-caption">en pedido</small>
                                    </span>
                                    <button class="qty-btn" type="button" data-qty-inc-combo="{{ $combo->id }}" aria-label="Agregar una unidad de {{ $combo->name }}">+</button>
                                </div>
                            </div>
                        </article>
                        <script type="application/json" data-combo-json>{!! json_encode(['id'=>$combo->id,'name'=>$combo->name,'description'=>$combo->description,'price'=>(float)$combo->price,'image'=>$combo->image_path?asset('storage/'.$combo->image_path):null], JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP) !!}</script>
                    @endforeach
                </div>
            </section>
        @endif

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
                            <div class="add-control" data-add-control="{{ $product->id }}">
                                <button class="add-trigger" type="button" data-add-product="{{ $product->id }}" aria-label="Agregar {{ $product->name }}">
                                    <span class="add-trigger-dot" aria-hidden="true"></span>
                                    <span class="add-trigger-label">Agregar</span>
                                </button>
                                <div class="qty-control hidden" data-qty-bar role="group" aria-label="Cantidad de {{ $product->name }}">
                                    <button class="qty-btn" type="button" data-qty-dec="{{ $product->id }}" aria-label="Quitar una unidad de {{ $product->name }}">−</button>
                                    <span class="qty-readout">
                                        <strong class="qty-value" data-qty-value aria-live="polite">1</strong>
                                        <small class="qty-caption">en pedido</small>
                                    </span>
                                    <button class="qty-btn" type="button" data-qty-inc="{{ $product->id }}" aria-label="Agregar una unidad de {{ $product->name }}">+</button>
                                </div>
                            </div>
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
                    @if($paused)
                        <option value="">Domicilio no disponible</option>
                    @elseif($visibleZones->isEmpty())
                        <option value="">Sin zonas configuradas</option>
                    @else
                        <option value="">Selecciona tu zona</option>
                        @foreach($visibleZones as $zone)
                            <option value="{{ $zone->id }}" data-fee="{{ (float) $zone->delivery_fee }}">{{ $zone->name }} · ${{ number_format((float)$zone->delivery_fee,0,',','.') }}</option>
                        @endforeach
                    @endif
                </select>
                <small class="field-error" data-error-for="zone_id" role="alert"></small>
                @if($paused)
                    <small class="field-hint">El servicio a domicilio está pausado en este momento.</small>
                @elseif(! $hasZones)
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
@php($menuUiJsV = @filemtime(public_path('js/menu-ui.js')) ?: '1')
@php($deliveryJsV = @filemtime(public_path('js/delivery.js')) ?: '1')
@php($paymentJsV = @filemtime(public_path('js/payment-methods.js')) ?: '1')
<script src="{{ asset('js/payment-methods.js') }}?v={{ $paymentJsV }}" defer></script>
<script src="{{ asset('js/menu-ui.js') }}?v={{ $menuUiJsV }}" defer></script>
<script src="{{ asset('js/delivery.js') }}?v={{ $deliveryJsV }}" defer></script>
@endpush