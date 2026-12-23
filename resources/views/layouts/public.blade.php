<!doctype html>
@php($themeRestaurant = $restaurant ?? (isset($order) ? ($order->restaurant ?? null) : null))
@php($themePalette = \App\Support\RestaurantTheme::resolve($themeRestaurant?->theme_palette ?? null))
@php($themeVars = \App\Support\RestaurantTheme::cssVars($themePalette['key']))
@php($loaderBusiness = ($business ?? null) ?: $themeRestaurant?->business)
@php($loaderName = $loaderBusiness?->name ?: 'Mesa Pacífico')
@php($loaderLogo = $loaderBusiness?->logo_path ? asset('storage/'.$loaderBusiness->logo_path) : null)
@php($loaderInitial = mb_strtoupper(mb_substr($loaderName, 0, 1)))
@php($loaderText = $loaderBusiness ? 'Cargando menú…' : 'Cargando…')
<html lang="es" data-theme="{{ $themePalette['key'] }}" data-theme-mode="{{ $themePalette['mode'] }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="theme-color" content="{{ $themePalette['vars']['--bg-main'] }}">
<link rel="manifest" href="/manifest.webmanifest">
<link rel="stylesheet" href="@assetv('css/menu.css')">
<style id="restaurant-theme">:root{@foreach($themeVars as $name => $value){{ $name }}:{{ $value }};@endforeach}</style>
<style id="app-loader-css">
html.app-loading,html.app-loading body{overflow:hidden}
.app-loader{position:fixed;inset:0;z-index:9999;display:flex;align-items:center;justify-content:center;padding:24px;background:radial-gradient(90% 70% at 50% 18%,var(--halo) 0%,transparent 62%),radial-gradient(120% 90% at 50% 100%,var(--bg-card-2) 0%,var(--bg-main) 66%);font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;color:var(--text-main);opacity:1;visibility:visible;transition:opacity .45s ease,visibility .45s ease}
.app-ready .app-loader{opacity:0;visibility:hidden;pointer-events:none}
.app-loader-inner{display:flex;flex-direction:column;align-items:center;gap:clamp(14px,2.4vh,20px);width:min(100%,320px);text-align:center}
.app-loader-badge{position:relative;display:grid;place-items:center;width:clamp(84px,24vw,104px);height:clamp(84px,24vw,104px)}
.app-loader-ring{position:absolute;inset:0;border-radius:28px;border:1.5px solid var(--border-strong);animation:app-loader-pulse 1.8s ease-out infinite;pointer-events:none}
.app-loader-ring-delay{animation-delay:.9s}
.app-loader-logo,.app-loader-mark{position:relative;display:flex;align-items:center;justify-content:center;width:100%;height:100%;border-radius:24px;border:1px solid var(--border-strong);background:var(--bg-card);box-shadow:0 16px 40px var(--shadow),0 0 28px var(--halo),inset 0 1px 0 var(--bevel-light);animation:app-loader-breathe 2.4s ease-in-out infinite}
.app-loader-logo{object-fit:contain;padding:8px}
.app-loader-mark{background:linear-gradient(145deg,var(--accent-strong),var(--accent-2));color:var(--accent-contrast);font-weight:800;font-size:clamp(2rem,7vw,2.5rem)}
.app-loader-mark[hidden],.app-loader-logo[hidden]{display:none}
.app-loader-name{font-size:clamp(1.05rem,3.4vw,1.35rem);font-weight:800;letter-spacing:.01em;color:var(--text-main);max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.app-loader-bar{position:relative;width:min(180px,56vw);height:4px;border-radius:999px;background:var(--bg-elevated);border:1px solid var(--border);overflow:hidden;box-shadow:inset 0 1px 2px var(--shadow)}
.app-loader-bar::after{content:"";position:absolute;top:0;bottom:0;left:0;width:45%;border-radius:inherit;background:linear-gradient(90deg,transparent,var(--accent-strong),var(--accent-2),transparent);animation:app-loader-slide 1.2s ease-in-out infinite}
.app-loader-text{font-size:.72rem;font-weight:700;letter-spacing:.16em;text-transform:uppercase;color:var(--text-muted)}
@keyframes app-loader-breathe{0%,100%{transform:scale(1)}50%{transform:scale(1.045)}}
@keyframes app-loader-pulse{0%{transform:scale(1);opacity:.65}100%{transform:scale(1.24);opacity:0}}
@keyframes app-loader-slide{0%{transform:translateX(-120%)}100%{transform:translateX(320%)}}
@media (prefers-reduced-motion:reduce){.app-loader-ring,.app-loader-logo,.app-loader-mark,.app-loader-bar::after{animation:none}.app-loader-bar::after{width:100%;opacity:.55;transform:none}.app-loader{transition:none}}
@media (max-height:480px){.app-loader-inner{gap:10px}}
</style>
<script>document.documentElement.classList.add('has-hero-entry','app-loading');(function(){var root=document.documentElement,shownAt=Date.now(),minMs=450,done=false;function finish(){if(done)return;done=true;root.classList.remove('app-loading');root.classList.add('app-ready','hero-ready');var loader=document.getElementById('appLoader');if(loader){loader.setAttribute('aria-hidden','true');window.setTimeout(function(){if(loader.parentNode)loader.parentNode.removeChild(loader);},520);}}function schedule(){window.setTimeout(finish,Math.max(0,minMs-(Date.now()-shownAt)));}if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',schedule,{once:true});}else{schedule();}window.setTimeout(finish,2600);})();</script>
<noscript><style>#appLoader{display:none!important}html.app-loading,html.app-loading body{overflow:auto!important}</style></noscript>
<title>@yield('title','Menǧ')</title>
@stack('head')
</head>
<body>
<div id="appLoader" class="app-loader" role="status" aria-live="polite">
    <div class="app-loader-inner">
        <div class="app-loader-badge">
            <span class="app-loader-ring" aria-hidden="true"></span>
            <span class="app-loader-ring app-loader-ring-delay" aria-hidden="true"></span>
            @if($loaderLogo)
                <img class="app-loader-logo" src="{{ $loaderLogo }}" alt="" width="104" height="104" decoding="async" onerror="this.hidden=true;this.nextElementSibling.hidden=false;">
                <span class="app-loader-mark" hidden aria-hidden="true">{{ $loaderInitial }}</span>
            @else
                <span class="app-loader-mark" aria-hidden="true">{{ $loaderInitial }}</span>
            @endif
        </div>
        <span class="app-loader-name">{{ $loaderName }}</span>
        <span class="app-loader-bar" aria-hidden="true"></span>
        <span class="app-loader-text">{{ $loaderText }}</span>
    </div>
</div>
<div class="ambient-scene" aria-hidden="true">
    <span class="ambient-beam ambient-beam-a"></span>
    <span class="ambient-beam ambient-beam-b"></span>
    <span class="ambient-glow ambient-glow-a"></span>
    <span class="ambient-glow ambient-glow-b"></span>
    <span class="ambient-ring ambient-ring-a"></span>
    <span class="ambient-ring ambient-ring-b"></span>
    <span class="ambient-plane ambient-plane-a"></span>
    <span class="ambient-plane ambient-plane-b"></span>
</div>
@yield('content')
@include('public.partials.legal_footer')
@include('partials.error-focus')
@stack('scripts')
<script src="@assetv('js/pwa.js')" defer></script>
</body>
</html>
