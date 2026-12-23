@extends('layouts.public')
@section('title',$business->name.' · Menú')
@section('content')
@php($paymentMethods = app(\App\Services\PaymentMethodsService::class)->enabled($restaurant))
@php($paymentProofRequired = $restaurant->paymentProofRequired())
@php($cashUnavailable = $restaurant->cashEnabled() && ! $restaurant->acceptsCashNow())
@php($cashWindowLabel = $restaurant->cashWindowLabel())
@php($availability = $restaurant->ordersAvailability())
@php($ordersOpen = $availability['state'] === 'open')
@php($heroCoverFile = $restaurant->cover_path ? storage_path('app/public/'.$restaurant->cover_path) : null)
@php($heroCoverUrl = $heroCoverFile ? asset('storage/'.$restaurant->cover_path).'?v='.(file_exists($heroCoverFile) ? filemtime($heroCoverFile) : '1') : null)
@php($tableSession = $tableSession ?? null)
@php($tableAccount = $tableAccount ?? null)
@php($origin = $origin ?? 'direct')
<div class="menu-shell" data-menu-root data-restaurant-id="{{ $restaurant->id }}" data-table-id="{{ $table?->id ?? 0 }}" data-table-token="{{ $table?->token }}" data-session-token="{{ $tableSession?->token }}" data-origin="{{ $origin }}" data-slug="{{ $business->slug }}" data-catalog-url="{{ route('public.menu.catalog', $business->slug) }}" data-category="all" data-can-order="{{ $table && $ordersOpen ? '1' : '0' }}" data-service-active="{{ $ordersOpen ? '1' : '0' }}">
    <div class="offline-banner" id="offlineBanner" data-order-queue hidden role="status" aria-live="polite">
        <span class="offline-banner-dot" aria-hidden="true"></span>
        <div class="offline-banner-copy">
            <strong>Sin conexión</strong>
            <small>Puedes seguir armando tu pedido. Se enviará automáticamente al volver la red.</small>
        </div>
        <span class="offline-banner-count" id="offlineQueueCount" hidden>0 pendientes</span>
    </div>
    <header class="menu-top">
        <div class="restaurant-brand">
            @if($business->logo_path)
                <img src="{{ asset('storage/'.$business->logo_path) }}" alt="Logo de {{ $business->name }}" width="42" height="42" decoding="async">
            @else
                <div class="brand-fallback">{{ strtoupper(substr($business->name,0,1)) }}</div>
            @endif
            <div class="brand-copy">
                <div class="restaurant-name">{{ $business->name }}</div>
                <div class="restaurant-subtitle">Menú digital</div>
            </div>
        </div>
        @if($table)<span class="table-pill">Mesa · {{ preg_replace('/[^0-9A-Za-zÁÉÍÓÚáéíóúÑñ -]/u','',$table->name) }}</span>@endif
    </header>

    @if($table && $tableSession)
        <section class="table-session-panel" aria-label="Resumen de tu mesa">
            <div class="table-session-copy">
                <span class="eyebrow">Tu mesa</span>
                <strong>{{ $table->name }} · {{ $tableAccount['rounds_count'] ?? 0 }} {{ ($tableAccount['rounds_count'] ?? 0) === 1 ? 'ronda' : 'rondas' }}</strong>
                <span class="small muted">Pedido acumulado: ${{ number_format((float) ($tableAccount['total'] ?? 0), 0, ',', '.') }} · {{ strtoupper($origin) }}</span>
            </div>
            <a class="table-session-link" href="{{ route('order.flow.dine_in.show', $table->token) }}">Ver lo pedido de mi mesa →</a>
        </section>
    @endif

    <main class="menu-main">
        <header class="restaurant-home {{ $restaurant->cover_path ? 'has-media' : 'no-media' }}" data-home-hero aria-label="Presentación del restaurante">
            <span class="restaurant-home-halo" aria-hidden="true"></span>
            <div class="restaurant-home-main">
                <div class="home-status {{ $ordersOpen ? '' : 'is-paused' }}">
                    <span class="home-status-dot" aria-hidden="true"></span>
                    <span>{{ $ordersOpen ? 'Recibiendo pedidos' : 'Pedidos pausados' }} · {{ $table ? 'Mesa '.$table->name : 'Menú digital' }}</span>
                </div>
                <h1 class="home-title">{{ $business->name }}</h1>
                <p class="home-description">{{ $restaurant->description ?: 'Descubre nuestros sabores y disfruta una experiencia hecha para compartir.' }}</p>
                <div class="home-meta">
                    <a class="home-delivery-pill" href="{{ route('order.flow.delivery.show', $restaurant->id) }}">
                        <span class="home-delivery-dot" aria-hidden="true"></span>
                        Entrega a domicilio · Confirmación por WhatsApp
                    </a>
                </div>
                @unless($ordersOpen)
                    <p class="home-notice">{{ $availability['message'] }}</p>
                @endunless
                <div id="activeOrder" class="active-order hide">
                    <span>Pedido en curso</span>
                    <a href="#">Ver pedido →</a>
                </div>
            </div>
            @if($heroCoverUrl)
                <div class="restaurant-home-media" aria-hidden="true" data-hero-media data-hero-cover="{{ $heroCoverUrl }}" style="--hero-cover:url('{{ $heroCoverUrl }}')"></div>
            @endif
        </header>

        <section class="menu-tools" aria-label="Buscar y filtrar el menú">
            <div class="search-wrap">
                <label class="search">
                    <span aria-hidden="true">⌕</span>
                    <input id="menuSearch" type="search" placeholder="Buscar platos, bebidas o ingredientes…" aria-label="Buscar en el menú" autocomplete="off">
                    <button id="clearSearch" class="clear-search hidden" type="button" aria-label="Limpiar búsqueda">×</button>
                </label>
            </div>
            <nav class="categories" aria-label="Categorías">
                <button class="category-btn active" type="button" data-category-btn data-category="all" data-category-name="Todos">Todos</button>
                @foreach($categories as $category)
                    <button class="category-btn" type="button" data-category-btn data-category="{{ $category->id }}" data-category-name="{{ $category->name }}">{{ $category->name }}</button>
                @endforeach
            </nav>
        </section>

        @if($promotions->isNotEmpty())
            <section class="promo-strip" aria-label="Promociones activas">
                <div class="promo-strip-title"><span class="eyebrow">Promociones activas</span><strong>Aprovecha antes de pedir</strong></div>
                <div class="promo-strip-list">
                    @foreach($promotions as $promotion)
                        <span class="promo-chip">{{ $promotion->name }} · {{ $promotion->discountLabel() }} · {{ $promotion->scopeLabel() }}</span>
                    @endforeach
                </div>
            </section>
        @endif

        @if(isset($combos) && $combos->isNotEmpty())
            <section id="combosSection" class="menu-section combos-section" aria-label="Combos disponibles">
                <div class="menu-section-title">
                    <div><span class="eyebrow">Para compartir</span><h2>Combos</h2></div>
                    <span class="catalog-meta">{{ $combos->count() }} {{ $combos->count() === 1 ? 'combo' : 'combos' }}</span>
                </div>
                <div class="product-list">
                    @foreach($combos as $combo)
                        <article class="menu-product combo-product" data-combo-card="{{ $combo->id }}">
                            <div class="product-main">
                                <div class="product-photo image-frame">
                                    @if($combo->image_path)<img src="{{ asset('storage/'.$combo->image_path) }}" alt="{{ $combo->name }}" width="92" height="92" loading="lazy" decoding="async">@endif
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

        @php($featured=$categories->flatMap->products->where('featured',true)->take(6))
        @if($featured->isNotEmpty())
            <section id="featuredSection" class="menu-section featured-section">
                <div class="menu-section-title">
                    <div><span class="eyebrow">Recomendados</span><h2>Favoritos de la casa</h2></div>
                    <button id="showAllProducts" class="text-action" type="button">Ver todo →</button>
                </div>
                <div class="featured">
                    @foreach($featured as $p)
                        <article class="feature-card">
                            <button class="feature-open" type="button" data-open-product="{{ $p->id }}" aria-label="Ver {{ $p->name }}">
                                <div class="feature-photo image-frame">
                                    @if($p->image_path)<img src="{{ asset('storage/'.$p->image_path) }}" alt="{{ $p->name }}" width="400" height="300" @if(! $loop->first) loading="lazy" @endif decoding="async">@endif
                                    <span class="image-fallback" aria-hidden="true">{{ strtoupper(substr($p->name,0,1)) }}</span>
                                </div>
                                <div class="feature-body">
                                    <div>
                                        <strong>{{ $p->name }}</strong>
                                        <span>{{ $p->category?->name }}</span>
                                    </div>
                                    <div class="menu-price">${{ number_format($p->price,0,',','.') }}</div>
                                    @php($promo=$p->active_promotion ?? null)
                                    @if($promo)
                                        <div class="promo-line">Promo {{ $promo['label'] }} · Ahorra hasta ${{ number_format((float)$promo['estimated_savings'],0,',','.') }}</div>
                                    @endif
                                </div>
                            </button>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif

        <section id="catalogSection" class="menu-section catalog-section">
            <div class="menu-section-title catalog-heading">
                <div>
                    <span id="catalogEyebrow" class="eyebrow">Carta completa</span>
                    <h2 id="catalogTitle">Nuestro menú</h2>
                </div>
                <span id="catalogMeta" class="catalog-meta">{{ $categories->sum(fn($c)=>$c->products->count()) }} opciones</span>
            </div>

            <div id="emptyState" class="empty-state hidden" role="status">
                <div class="empty-icon">⌕</div>
                <strong>No encontramos coincidencias</strong>
                <p>Prueba con otro nombre, ingrediente o categoría.</p>
                <button id="resetFilters" class="empty-action" type="button">Ver todo el menú</button>
            </div>

            <div class="product-list">
                @foreach($categories as $category)
                    @foreach($category->products as $p)
                        <article class="menu-product" data-product-card data-category="{{ $category->id }}" data-category-name="{{ $category->name }}" data-search="{{ strtolower($p->name.' '.$p->description.' '.$category->name) }}">
                            <button class="product-main" type="button" data-open-product="{{ $p->id }}" aria-label="Ver {{ $p->name }}">
                                <div class="product-photo image-frame">
                                    @if($p->image_path)<img src="{{ asset('storage/'.$p->image_path) }}" alt="{{ $p->name }}" width="92" height="92" loading="lazy" decoding="async">@endif
                                    <span class="image-fallback" aria-hidden="true">{{ strtoupper(substr($p->name,0,1)) }}</span>
                                </div>
                                <div class="product-copy">
                                    <div class="product-category">{{ $category->name }}</div>
                                    <h3>{{ $p->name }}</h3>
                                    <p>{{ $p->description }}</p>
                                    <div class="menu-price">${{ number_format($p->price,0,',','.') }}</div>
                                    @php($promo=$p->active_promotion ?? null)
                                    @if($promo)
                                        <div class="promo-line">Promo {{ $promo['label'] }} · Ahorra hasta ${{ number_format((float)$promo['estimated_savings'],0,',','.') }}</div>
                                    @endif
                                </div>
                            </button>
                            <div class="add-control" data-add-control="{{ $p->id }}" data-add-kind="product">
                                <button class="add-trigger" type="button" data-add-product="{{ $p->id }}" aria-label="Agregar {{ $p->name }}">
                                    <span class="add-trigger-dot" aria-hidden="true"></span>
                                    <span class="add-trigger-label">Agregar</span>
                                </button>
                                <div class="qty-control hidden" data-qty-bar role="group" aria-label="Cantidad de {{ $p->name }}">
                                    <button class="qty-btn" type="button" data-qty-dec-product="{{ $p->id }}" aria-label="Quitar una unidad de {{ $p->name }}">−</button>
                                    <span class="qty-readout">
                                        <strong class="qty-value" data-qty-value aria-live="polite">1</strong>
                                        <small class="qty-caption">en pedido</small>
                                    </span>
                                    <button class="qty-btn" type="button" data-qty-inc-product="{{ $p->id }}" aria-label="Agregar una unidad de {{ $p->name }}">+</button>
                                </div>
                            </div>
                        </article>
                        <script type="application/json" data-product-json>{!! json_encode(['id'=>$p->id,'name'=>$p->name,'description'=>$p->description,'price'=>(float)$p->price,'image'=>$p->image_path?asset('storage/'.$p->image_path):null,'promotion'=>$p->active_promotion ?? null], JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP) !!}</script>
                    @endforeach
                @endforeach
            </div>
        </section>
    </main>
</div>

<button id="cartBar" class="cart-bar hidden" type="button">
    <span><span class="cart-count" id="cartCount">0</span> Ver pedido</span>
    <span id="cartTotal">$0</span>
</button>

<dialog id="productDialog" class="client-dialog">
    <div class="dialog-hero image-frame">
        <img id="dialogImage" alt="" decoding="async">
        <span class="image-fallback dialog-fallback" aria-hidden="true">EP</span>
        <button id="closeProduct" class="dialog-close" type="button" aria-label="Cerrar">←</button>
    </div>
    <div class="dialog-body">
        <div class="dialog-title-row"><h2 id="dialogName"></h2><div id="dialogPrice" class="menu-price dialog-price"></div></div>
        <p id="dialogDescription" class="dialog-desc"></p>
        <div class="qty-row"><strong>Cantidad</strong><div class="qty"><button id="qtyMinus" type="button">−</button><strong id="dialogQty">1</strong><button id="qtyPlus" type="button">+</button></div></div>
        <button id="dialogAdd" class="dialog-action" type="button">Agregar al pedido</button>
    </div>
</dialog>

<dialog id="cartDialog" class="client-dialog">
    <div class="dialog-body">
        <div class="dialog-cart-header"><div><span class="eyebrow">Antes de enviar</span><h2>Tu pedido</h2></div><button id="closeCart" class="dialog-close dialog-close-static" type="button" aria-label="Cerrar">✕</button></div>
        <div id="cartItems"></div>
        <label class="field-block table-alias-block" for="orderAlias">
            <span>Tu nombre <span>(opcional)</span></span>
            <input id="orderAlias" class="alias-input" type="text" maxlength="60" placeholder="Ej. Ana" autocomplete="nickname">
        </label>
        <div class="field-block order-note-block"><label for="orderNotes">¿Algo que debamos saber? <span>(opcional)</span></label><textarea id="orderNotes" class="note" maxlength="500" placeholder="Ej. Todo junto, sin cubiertos o alguna indicación general…"></textarea><small class="field-hint">Esta nota aplica a todo el pedido.</small></div>
        @include('public.partials.payment_methods', ['paymentMethods' => $paymentMethods, 'paymentProofRequired' => $paymentProofRequired, 'cashUnavailable' => $cashUnavailable, 'cashWindowLabel' => $cashWindowLabel])
        <div id="cartPromotion" class="cart-promotion" hidden></div>
        <div class="cart-total"><span>Total</span><span id="cartDialogTotal">$0</span></div>
        <button id="sendOrder" class="dialog-action" type="button">Enviar pedido</button>
    </div>
</dialog>

<div id="menuToast" class="menu-toast" role="status" aria-live="polite" aria-atomic="true"></div>
@endsection
@push('scripts')<script src="@assetv('js/payment-methods.js')" defer></script><script src="@assetv('js/menu-ui.js')" defer></script><script src="@assetv('js/menu.js')" defer></script>@endpush
