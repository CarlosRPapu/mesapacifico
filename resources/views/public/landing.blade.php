<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#050b0a">
<title>Mesa Pacífico · Carta QR/NFC, pedidos y KDS para restaurantes</title>
<meta name="description" content="Mesa Pacífico conecta tu carta QR/NFC, pedidos de mesa y domicilio y comandas en cocina en tiempo real. Sin comisiones por pedido, con KDS incluido e impresión flexible.">
<meta property="og:title" content="Mesa Pacífico · Tu restaurante más ágil">
<meta property="og:description" content="Carta QR/NFC, pedidos, KDS y WhatsApp con IA en una sola plataforma. 0% comisiones por pedido.">
<meta property="og:type" content="website">
<link rel="stylesheet" href="@assetv('css/landing.css')">
<script>
document.documentElement.classList.add('js');
window.__landingReady = false;
window.setTimeout(function () {
    if (window.__landingReady) return;
    document.querySelectorAll('[data-reveal]').forEach(function (el) { el.classList.add('is-visible'); });
}, 2500);
</script>
@stack('head')
</head>
<body class="landing">
@php
    $iconPaths = [
        'qr' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><path d="M14 14h3v3h-3zM20 14v.01M14 20h.01M20 20h.01M20 17v3"/>',
        'rounds' => '<path d="M8 6h13M8 12h13M8 18h13"/><circle cx="3.5" cy="6" r="1"/><circle cx="3.5" cy="12" r="1"/><circle cx="3.5" cy="18" r="1"/>',
        'kds' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
        'delivery' => '<path d="M3 7h11v10H3zM14 10h4l3 3v4h-7z"/><circle cx="7" cy="18" r="2"/><circle cx="17" cy="18" r="2"/>',
        'whatsapp' => '<path d="M20 11.5a8 8 0 0 1-11.8 7L4 20l1.6-4A8 8 0 1 1 20 11.5Z"/><path d="M9 9.5c.4 2.2 1.8 4 4 4.7"/>',
        'menu' => '<path d="M5 4h14v16H5z"/><path d="M8 8h8M8 12h8M8 16h5"/>',
        'check' => '<path d="m5 12 4 4 10-10"/>',
        'panel' => '<path d="M4 5h16v14H4z"/><path d="M4 10h16M9 10v9"/>',
    ];
    $brandMark = '<path d="M4 16c2.2-3 4.4-3 6.6 0s4.4 3 6.6 0"/><path d="M4 11c2.2-3 4.4-3 6.6 0s4.4 3 6.6 0"/><path d="M8 7.5V5M12 7V4M16 7.5V5"/>';
@endphp

<a class="skip-link" href="#contenido">Saltar al contenido</a>

<header class="site-header" id="siteHeader">
    <div class="nav-shell">
        <a class="brand" href="{{ url('/') }}" aria-label="Mesa Pacífico, inicio">
            <span class="brand-mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">{!! $brandMark !!}</svg>
            </span>
            <span class="brand-name">Mesa <strong>Pacífico</strong></span>
        </a>

        <nav class="nav-links" aria-label="Navegación principal">
            <a class="nav-link" href="#funciones" data-nav-link>Funciones</a>
            <a class="nav-link" href="#planes" data-nav-link>Planes</a>
            <a class="nav-link" href="#como-funciona" data-nav-link>Cómo funciona</a>
            <a class="nav-link" href="#preguntas" data-nav-link>FAQ</a>
        </nav>

        <div class="nav-actions">
            @if($panelUrl)
                <a class="btn btn-ghost btn-sm nav-auth" href="{{ $panelUrl }}">Ir a mi panel</a>
            @else
                <a class="btn btn-ghost btn-sm nav-auth" href="{{ route('login') }}">Iniciar sesión</a>
            @endif
            <a class="btn btn-primary btn-sm nav-cta" href="#planes">Ver planes</a>
            <button class="nav-toggle" type="button" aria-label="Abrir menú" aria-expanded="false" aria-controls="mobileMenu" data-nav-toggle>
                <span></span><span></span><span></span>
            </button>
        </div>
    </div>

    <div class="mobile-menu" id="mobileMenu" data-mobile-menu aria-hidden="true">
        <nav class="mobile-nav" aria-label="Navegación móvil">
            <a class="mobile-link" href="#funciones">Funciones</a>
            <a class="mobile-link" href="#planes">Planes</a>
            <a class="mobile-link" href="#como-funciona">Cómo funciona</a>
            <a class="mobile-link" href="#preguntas">Preguntas frecuentes</a>
            <div class="mobile-actions">
                @if($panelUrl)
                    <a class="btn btn-secondary btn-block" href="{{ $panelUrl }}">Ir a mi panel</a>
                @else
                    <a class="btn btn-secondary btn-block" href="{{ route('login') }}">Iniciar sesión</a>
                @endif
                <a class="btn btn-primary btn-block" href="#planes">Ver planes</a>
            </div>
        </nav>
    </div>
</header>

<main id="contenido">
    <section class="hero" aria-labelledby="hero-title">
        <div class="hero-orbit" aria-hidden="true"></div>
        <div class="container hero-grid">
            <div class="hero-copy">
                <span class="hero-badge hero-anim" style="--delay:.05s">
                    <span class="live-dot" aria-hidden="true"></span>
                    Carta QR/NFC · Cocina en tiempo real
                </span>
                <h1 id="hero-title" class="hero-title hero-anim" style="--delay:.12s">
                    Tu carta, tus pedidos y tu cocina
                    <span class="text-gradient">conectados en un solo lugar.</span>
                </h1>
                <p class="hero-lead hero-anim" style="--delay:.2s">
                    Mesa Pacífico lleva tu menú QR/NFC, los pedidos de mesa y domicilio y las comandas a cocina en tiempo real. Sin comisiones por pedido, con KDS incluido e impresión flexible cuando la necesites.
                </p>
                <div class="hero-actions hero-anim" style="--delay:.28s">
                    <a class="btn btn-primary btn-lg" href="#planes">Ver planes</a>
                    <a class="btn btn-secondary btn-lg" href="#como-funciona">Cómo funciona</a>
                </div>
                <ul class="hero-points hero-anim" style="--delay:.36s">
                    <li>0% comisiones por pedido</li>
                    <li>KDS incluido</li>
                    <li>Prueba Piloto de {{ $trialDays }} días</li>
                </ul>
            </div>

            <div class="hero-visual hero-anim" style="--delay:.3s" role="img" aria-label="Vista previa: un cliente pide desde la carta QR de la mesa 4 y la ronda 2 llega a la cocina.">
                <div class="hero-mockup" aria-hidden="true">
                    <div class="mock-phone float-slow">
                        <div class="mock-phone-top">
                            <span class="mock-brand-dot"></span>
                            <div>
                                <span class="mock-eyebrow">Mesa 4 · Carta digital</span>
                                <strong class="mock-title">El Pacífico</strong>
                            </div>
                            <span class="mock-chip">QR / NFC</span>
                        </div>
                        <div class="mock-dish">
                            <span class="mock-dish-thumb thumb-a"></span>
                            <div class="mock-dish-copy">
                                <strong>Ceviche de camarón</strong>
                                <span>Cítrico · picante suave</span>
                            </div>
                            <span class="mock-price">$ 32.000</span>
                        </div>
                        <div class="mock-dish">
                            <span class="mock-dish-thumb thumb-b"></span>
                            <div class="mock-dish-copy">
                                <strong>Pargo frito</strong>
                                <span>Con patacón y ensalada</span>
                            </div>
                            <span class="mock-price">$ 38.000</span>
                        </div>
                        <div class="mock-dish">
                            <span class="mock-dish-thumb thumb-c"></span>
                            <div class="mock-dish-copy">
                                <strong>Limonada de coco</strong>
                                <span>Bebida de la casa</span>
                            </div>
                            <span class="mock-price">$ 12.000</span>
                        </div>
                        <div class="mock-cart-bar">
                            <span>2 platos · 1 bebida</span>
                            <span class="mock-send">Enviar pedido</span>
                        </div>
                    </div>

                    <div class="mock-ticket float-mid">
                        <div class="mock-ticket-head">
                            <span class="mock-kds-dot"></span>
                            <span>KDS · Cocina</span>
                            <span class="mock-time">ahora</span>
                        </div>
                        <div class="mock-round">
                            <div class="mock-round-top">
                                <strong>Ronda #2</strong>
                                <span class="mock-round-table">Mesa 4</span>
                            </div>
                            <ul>
                                <li><span>2× Pargo frito</span><em>En preparación</em></li>
                                <li><span>1× Limonada de coco</span><em>Pendiente</em></li>
                            </ul>
                            <div class="mock-progress"><span></span></div>
                        </div>
                        <div class="mock-ticket-foot">
                            <span class="mock-pill ok">Nueva ronda recibida</span>
                        </div>
                    </div>

                    <span class="mock-float-chip chip-a">0% comisiones</span>
                    <span class="mock-float-chip chip-b">Ronda → cocina</span>
                </div>
            </div>
        </div>
    </section>

    <section class="section" id="funciones" aria-labelledby="funciones-title">
        <div class="container">
            <header class="section-head" data-reveal>
                <span class="eyebrow">Funciones</span>
                <h2 id="funciones-title" class="section-title">Todo lo que tu operación necesita, sin piezas sueltas</h2>
                <p class="section-lead">Desde que el cliente escanea hasta que cocina despacha: cada paso queda conectado y visible en tu panel.</p>
            </header>
            <div class="features-grid">
                @foreach(config('landing.features') as $index => $feature)
                    <article class="feature-card" data-reveal style="--reveal-delay: {{ $index * 60 }}ms">
                        <span class="feature-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">{!! $iconPaths[$feature['icon']] ?? '' !!}</svg>
                        </span>
                        <h3>{{ $feature['title'] }}</h3>
                        <p>{{ $feature['description'] }}</p>
                    </article>
                @endforeach
            </div>
        </div>
    </section>

    <section class="section plans" id="planes" aria-labelledby="planes-title">
        <div class="container">
            <header class="section-head" data-reveal>
                <span class="eyebrow">Planes</span>
                <h2 id="planes-title" class="section-title">Precios claros, sin comisiones por pedido</h2>
                <p class="section-lead">Elige el plan según tu operación y el ciclo que mejor te conviene. Puedes cambiar de plan o ciclo en tu siguiente renovación.</p>
            </header>

            <div class="billing-toggle-wrap" data-reveal>
                <div class="billing-toggle" role="group" aria-label="Ciclo de facturación" data-billing-toggle style="--billing-index: 0">
                    <span class="billing-thumb" aria-hidden="true"></span>
                    @foreach($billingOptions as $option)
                        <button type="button" class="billing-option {{ $loop->first ? 'is-active' : '' }}" data-cycle="{{ $option['key'] }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">
                            {{ $option['label'] }}
                            @if($option['hint'])
                                <span class="billing-hint">{{ $option['hint'] }}</span>
                            @endif
                        </button>
                    @endforeach
                </div>
                <p class="billing-caption">Precios en pesos colombianos (COP). Cambia el ciclo para ver el total y el ahorro.</p>
            </div>

            <div class="plans-grid">
                @foreach($plans as $plan)
                    <article class="plan-card {{ $plan['popular'] ? 'is-popular' : '' }}" data-reveal data-plan-card
                        style="--reveal-delay: {{ $loop->index * 90 }}ms"
                        data-price-monthly="{{ $plan['prices']['monthly'] }}"
                        data-price-quarterly="{{ $plan['prices']['quarterly'] }}"
                        data-price-semiannual="{{ $plan['prices']['semiannual'] }}"
                        data-note-monthly="Facturación mensual · sin permanencia"
                        data-note-quarterly="Ahorras {{ $plan['discounts']['quarterly'] }}% · equivale a $ {{ $plan['per_month']['quarterly'] }} / mes"
                        data-note-semiannual="Ahorras {{ $plan['discounts']['semiannual'] }}% · equivale a $ {{ $plan['per_month']['semiannual'] }} / mes"
                        data-period-monthly="{{ $plan['periods']['monthly'] }}"
                        data-period-quarterly="{{ $plan['periods']['quarterly'] }}"
                        data-period-semiannual="{{ $plan['periods']['semiannual'] }}">
                        @if($plan['badge'])
                            <span class="plan-badge">{{ $plan['badge'] }}</span>
                        @endif
                        <div class="plan-head">
                            <h3 class="plan-name">{{ $plan['name'] }}</h3>
                            <p class="plan-tagline">{{ $plan['tagline'] }}</p>
                        </div>
                        <div class="plan-price">
                            <span class="plan-currency">$</span>
                            <span class="plan-price-number">{{ $plan['prices']['monthly'] }}</span>
                            <span class="plan-period">COP / {{ $plan['periods']['monthly'] }}</span>
                        </div>
                        <p class="plan-note">Facturación mensual · sin permanencia</p>
                        <ul class="plan-features">
                            @foreach($plan['features'] as $feature)
                                <li>
                                    <span class="check" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">{!! $iconPaths['check'] !!}</svg>
                                    </span>
                                    {{ $feature }}
                                </li>
                            @endforeach
                            <li class="plan-feature-extra">
                                <span class="check" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">{!! $iconPaths['check'] !!}</svg>
                                </span>
                                0% comisiones por pedido
                            </li>
                        </ul>
                        <a class="btn {{ $plan['popular'] ? 'btn-primary' : 'btn-secondary' }} btn-block plan-cta" href="{{ route('planes.solicitar', ['plan' => $plan['slug']]) }}">{{ $plan['cta'] }}</a>
                        @if($plan['trial_days'] > 0)
                            <span class="plan-footnote">{{ $plan['trial_days'] }} días de prueba</span>
                        @endif
                    </article>
                @endforeach
            </div>

            <div class="free-trial-banner mt-10" data-reveal>
                <div class="free-trial-copy">
                    <span class="free-trial-tag">Prueba gratis</span>
                    <h3>Prueba el Plan Piloto durante {{ $trialDays }} días</h3>
                    <p>Incluye bot de WhatsApp con IA, hasta 3 usuarios, 1 sede, 1 instancia de WhatsApp, menú QR/NFC y alertas de comprobantes. Sin comisiones por pedido.</p>
                </div>
                <a class="btn btn-primary btn-lg free-trial-cta" href="{{ route('planes.prueba') }}">Probar {{ $trialDays }} días gratis</a>
            </div>
        </div>
    </section>

    <section class="section how" id="como-funciona" aria-labelledby="como-title">
        <div class="container">
            <header class="section-head" data-reveal>
                <span class="eyebrow">Cómo funciona</span>
                <h2 id="como-title" class="section-title">De la carta a la cocina en tres pasos</h2>
                <p class="section-lead">Sin instalaciones complicadas ni cambios de hardware. Publicas, compartes y empiezas a operar.</p>
            </header>
            <ol class="steps">
                @foreach(config('landing.steps') as $index => $step)
                    <li class="step-card" data-reveal style="--reveal-delay: {{ $index * 100 }}ms">
                        <span class="step-number">{{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }}</span>
                        <h3>{{ $step['title'] }}</h3>
                        <p>{{ $step['description'] }}</p>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    <section class="section faq" id="preguntas" aria-labelledby="faq-title">
        <div class="container faq-layout">
            <header class="section-head section-head-left" data-reveal>
                <span class="eyebrow">FAQ</span>
                <h2 id="faq-title" class="section-title">Preguntas frecuentes</h2>
                <p class="section-lead">Lo que más nos preguntan antes de empezar: impresoras, QR/NFC, WhatsApp y cambios de plan.</p>
            </header>
            <div class="faq-list" data-reveal>
                @foreach(config('landing.faqs') as $index => $faq)
                    <div class="faq-item {{ $loop->first ? 'is-open' : '' }}" data-faq>
                        <button class="faq-question" type="button" id="faq-q-{{ $index }}" aria-controls="faq-a-{{ $index }}" aria-expanded="{{ $loop->first ? 'true' : 'false' }}">
                            <span>{{ $faq['question'] }}</span>
                            <span class="faq-icon" aria-hidden="true"></span>
                        </button>
                        <div class="faq-answer" id="faq-a-{{ $index }}" role="region" aria-labelledby="faq-q-{{ $index }}" aria-hidden="{{ $loop->first ? 'false' : 'true' }}">
                            <div class="faq-answer-inner">
                                <p>{{ $faq['answer'] }}</p>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    <section class="final-cta" aria-labelledby="cta-title">
        <div class="container">
            <div class="cta-panel" data-reveal>
                <div class="cta-copy">
                    <span class="eyebrow">Empieza hoy</span>
                    <h2 id="cta-title">Lleva tu restaurante al siguiente nivel</h2>
                    <p>Centraliza carta, pedidos, cocina y domicilios con una plataforma pensada para operar todos los días.</p>
                </div>
                <div class="cta-actions">
                    @if($panelUrl)
                        <a class="btn btn-primary btn-lg" href="{{ $panelUrl }}">Ir a mi panel</a>
                    @else
                        <a class="btn btn-primary btn-lg" href="{{ route('login') }}">Iniciar sesión</a>
                    @endif
                    <a class="btn btn-secondary btn-lg" href="#planes">Ver planes</a>
                </div>
            </div>
        </div>
    </section>
</main>

<footer class="site-footer">
    <div class="container footer-grid">
        <div class="footer-brand">
            <a class="brand" href="{{ url('/') }}" aria-label="Mesa Pacífico, inicio">
                <span class="brand-mark" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">{!! $brandMark !!}</svg>
                </span>
                <span class="brand-name">Mesa <strong>Pacífico</strong></span>
            </a>
            <p>La plataforma que conecta carta QR/NFC, pedidos y cocina sin comisiones por pedido.</p>
        </div>
        <nav class="footer-col" aria-label="Producto">
            <h3>Producto</h3>
            <a href="#funciones">Funciones</a>
            <a href="#planes">Planes</a>
            <a href="#como-funciona">Cómo funciona</a>
            <a href="#preguntas">Preguntas frecuentes</a>
        </nav>
        <nav class="footer-col" aria-label="Acceso">
            <h3>Acceso</h3>
            @if($panelUrl)
                <a href="{{ $panelUrl }}">Ir a mi panel</a>
            @else
                <a href="{{ route('login') }}">Iniciar sesión</a>
            @endif
            <a href="#planes">Ver planes</a>
        </nav>
        <nav class="footer-col" aria-label="Legal">
            <h3>Legal</h3>
            <a href="{{ route('legal.terms') }}">Términos y Condiciones</a>
            <a href="{{ route('legal.privacy') }}">Política de Privacidad</a>
        </nav>
    </div>
    <div class="container footer-bottom">
        <span>© {{ now()->year }} Mesa Pacífico. Todos los derechos reservados.</span>
        <span class="footer-status"><span class="live-dot" aria-hidden="true"></span>Hecho para restaurantes en Colombia</span>
    </div>
</footer>

<script src="@assetv('js/landing.js')" defer></script>
</body>
</html>
