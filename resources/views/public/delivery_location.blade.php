@extends('layouts.public')
@section('title', 'Confirma tu ubicación · '.($restaurant->business?->name ?? 'Restaurante'))
@section('content')
<?php
    $inputStyle = 'width:100%;background:#0b1513;border:1px solid #29443d;color:#e7ede9;border-radius:12px;padding:11px 12px';
    $restaurantName = $restaurant->business?->name ?? 'el restaurante';
    $locationCode = $locationCode ?? '';
    $locationSummary = $locationSummary ?? '';
    $waBase = $waBase ?? null;
    $whatsappUrl = $whatsappUrl ?? null;
    $whatsappTextUrl = $whatsappTextUrl ?? null;
?>
<div class="menu-shell">
    <header class="menu-top">
        <div class="restaurant-brand">
            @if($restaurant->business?->logo_path)
                <img src="{{ asset('storage/'.$restaurant->business->logo_path) }}" alt="Logo de {{ $restaurantName }}" decoding="async">
            @else
                <div class="brand-fallback">{{ strtoupper(substr($restaurantName, 0, 1)) }}</div>
            @endif
            <div class="brand-copy">
                <div class="restaurant-name">{{ $restaurantName }}</div>
                <div class="restaurant-subtitle">Ubicación de entrega</div>
            </div>
        </div>
    </header>

    <main class="menu-main">
        <section class="track-card loc-card">
            @if($saved)
                <div class="loc-saved" role="status">
                    <strong>Ubicación guardada</strong>
                    @if($locationCode !== '')
                        <p>Código de ubicación: <strong>{{ $locationCode }}</strong></p>
                    @endif
                    @if(trim($locationSummary) !== '')
                        <p class="loc-saved-summary">{{ $locationSummary }}</p>
                    @endif
                    <p>Ya registramos el punto exacto de entrega.</p>
                    @if($whatsappUrl)
                        <a id="locWhatsappCta" class="client-btn loc-cta" href="{{ $whatsappUrl }}" target="_blank" rel="noopener">Volver a WhatsApp y confirmar mi pedido</a>
                    @else
                        <p>Escribe <strong>SI</strong> en el chat de WhatsApp para confirmar tu pedido.</p>
                    @endif
                </div>
            @endif

            <span class="eyebrow">Paso rápido</span>
            <h1>Confirma tu ubicación</h1>
            <p class="loc-help">Toca «Usar mi ubicación» o busca tu dirección y se guarda automáticamente. Si ajustas el pin a mano, confirma abajo.</p>

            <div class="loc-guide" role="note">
                <strong>¿No sabes cómo usar este enlace?</strong>
                Toca «Usar mi ubicación» o escribe tu dirección: se guarda solo. Mueve el pin solo si hace falta y pulsa «Confirmar ubicación».
            </div>

            @if($hasConfirmed && ! $saved && $whatsappUrl)
                <div class="loc-cta-box">
                    <a id="locWhatsappCta" class="client-btn loc-cta" href="{{ $whatsappUrl }}" target="_blank" rel="noopener">Volver a WhatsApp y confirmar mi pedido</a>
                </div>
            @endif

            <form id="locationForm" method="POST" action="{{ $storeUrl }}" data-auto-submit="1">
                @csrf

                <div class="loc-quick">
                    <button id="locLocate" class="map-btn loc-quick-btn" type="button">Usar mi ubicación</button>
                    <p class="loc-quick-hint">Se guarda automáticamente al seleccionar tu ubicación.</p>
                </div>

                <div class="field-block loc-search-block">
                    <label for="locSearch">O busca tu dirección</label>
                    <div class="loc-search-row">
                        <input id="locSearch" type="search" maxlength="200" autocomplete="street-address" enterkeyhint="search" placeholder="Calle, barrio o referencia" style="{{ $inputStyle }}">
                        <button id="locSearchBtn" class="map-btn" type="button">Buscar</button>
                    </div>
                </div>

                <div
                    id="locationMap"
                    class="delivery-map"
                    data-lat="{{ $defaultLat }}"
                    data-lng="{{ $defaultLng }}"
                    data-confirmed="{{ $hasConfirmed ? '1' : '0' }}"
                ></div>

                <div id="locStatus" class="pin-status warn" role="status" aria-live="polite">
                    {{ $hasConfirmed ? '📍 Ubicación ya confirmada. Puedes ajustar el pin.' : '⚠️ Falta marcar tu ubicación: usa «Usar mi ubicación», busca tu dirección o toca el mapa.' }}
                </div>

                <div class="field-block">
                    <label for="locReference">Referencia (opcional)</label>
                    <input id="locReference" name="reference" type="text" maxlength="500" enterkeyhint="done" placeholder="Ej. casa verde, portón negro" value="{{ $reference }}" style="{{ $inputStyle }}">
                </div>

                <input type="hidden" name="latitude" id="locLat" value="{{ $hasConfirmed ? $defaultLat : '' }}">
                <input type="hidden" name="longitude" id="locLng" value="{{ $hasConfirmed ? $defaultLng : '' }}">

                <small class="field-error" data-error-for="latitude" role="alert"></small>
            </form>

            <div class="loc-alt">
                <span>¿El mapa no funciona?</span>
                @if($whatsappTextUrl)
                    <a id="locTextFallback" class="loc-alt-link" href="{{ $whatsappTextUrl }}" target="_blank" rel="noopener" data-wa-base="{{ $waBase }}">Enviar dirección por texto</a>
                @else
                    <span>Escríbeme tu dirección y referencia por el chat.</span>
                @endif
            </div>

            @unless($saved)
                <p class="loc-back">Al terminar, vuelve al chat de WhatsApp y confirma tu pedido escribiendo <strong>SI</strong>.</p>
            @endunless
        </section>
    </main>
</div>

<div class="loc-submit-bar" role="region" aria-label="Confirmar ubicación">
    <button id="locSubmit" class="dialog-action" type="submit" form="locationForm" @disabled(! $hasConfirmed)>Confirmar ubicación</button>
</div>
@endsection

@push('head')
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<style>
.loc-card{max-width:640px;margin:0 auto;padding-bottom:calc(96px + env(safe-area-inset-bottom))}
.loc-help{color:#a6afa9;margin:4px 0 10px;line-height:1.4;font-size:.9rem}
.loc-guide{background:#0f211c;border:1px solid #29443d;border-radius:12px;padding:9px 11px;margin:0 0 12px;color:#d9e6df;font-size:.82rem;line-height:1.4}
.loc-guide strong{display:block;margin-bottom:3px;color:#fff}
.loc-quick{display:grid;gap:5px;margin:0 0 10px}
.loc-quick-btn{width:100%;min-height:52px;font-size:.95rem;background:linear-gradient(180deg,#13a094,#08635c);border-color:#39c9bb}
.loc-quick-hint{margin:0;text-align:center;color:#a6afa9;font-size:.76rem}
.loc-search-block{margin:8px 0 6px}
.loc-search-row{display:flex;gap:8px;align-items:stretch}
.loc-search-row input{flex:1 1 auto;min-width:0}
#locSearch,#locReference{font-size:16px}
.loc-saved{background:#123d2a;border:1px solid #245b41;color:#baf4d2;border-radius:14px;padding:12px 14px;margin-bottom:16px}
.loc-saved p{margin:4px 0 0;font-size:.88rem}
.loc-saved-summary{white-space:pre-line}
.loc-cta{margin-top:12px}
.loc-cta-box{margin:0 0 16px}
.loc-submit-bar{position:fixed;left:0;right:0;bottom:0;z-index:999;width:100%;padding:10px clamp(12px,4vw,24px) calc(10px + env(safe-area-inset-bottom));background:linear-gradient(180deg,rgba(7,16,14,.92),rgba(7,16,14,.99));border-top:1px solid #29443d;backdrop-filter:blur(8px);pointer-events:auto}
.loc-submit-bar .dialog-action{display:block;width:100%;max-width:640px;margin:0 auto;min-height:52px;opacity:1}
.loc-submit-bar .dialog-action:disabled{opacity:.72}
.loc-alt{display:flex;flex-wrap:wrap;justify-content:center;gap:6px;margin-top:14px;font-size:.86rem;color:#a6afa9;text-align:center}
.loc-alt-link{color:#7fe3d5;font-weight:800;text-decoration:underline}
.loc-back{margin-top:14px;color:#a6afa9;font-size:.86rem;text-align:center}
.delivery-map{height:clamp(230px,38vh,320px);border-radius:16px;overflow:hidden;margin:10px 0;border:1px solid #29443d;background:#0b1513}
.map-actions{display:flex;flex-wrap:wrap;gap:8px;margin:10px 0}
.map-btn{border:1px solid #2aa397;background:linear-gradient(180deg,#108d82,#08635c);color:#fff;border-radius:12px;padding:11px 14px;font-weight:800;font-size:.82rem;min-height:44px;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:6px}
.map-btn:hover{filter:brightness(1.08)}
.pin-status{margin-top:4px;padding:9px 11px;border-radius:12px;font-size:.82rem;font-weight:700;border:1px solid}
.pin-status.warn{background:#3b2418;border-color:#7a4a24;color:#ffd2a1}
.pin-status.ok{background:#123d2a;border-color:#245b41;color:#baf4d2}
.field-error{display:block;margin-top:5px;font-size:.8rem;line-height:1.3;color:#f0a6a6;font-weight:600}
.field-error:empty{display:none}
</style>
@endpush

@push('scripts')
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script>
(() => {
    const form = document.getElementById('locationForm');
    const mapEl = document.getElementById('locationMap');
    if (!form || !mapEl) return;

    const latInput = document.getElementById('locLat');
    const lngInput = document.getElementById('locLng');
    const refInput = document.getElementById('locReference');
    const searchInput = document.getElementById('locSearch');
    const searchBtn = document.getElementById('locSearchBtn');
    const locateBtn = document.getElementById('locLocate');
    const statusEl = document.getElementById('locStatus');
    const submitBtn = document.getElementById('locSubmit');
    const errorEl = form.querySelector('[data-error-for="latitude"]');
    const textFallback = document.getElementById('locTextFallback');

    function updateTextFallback() {
        if (!textFallback) return;
        const base = textFallback.dataset.waBase;
        if (!base) return;
        const reference = (refInput?.value || '').trim();
        const message = 'Hola, no pude usar el mapa. Mi dirección y referencia son:' + (reference ? ' ' + reference : ' ');
        textFallback.href = base + '?text=' + encodeURIComponent(message);
    }

    refInput?.addEventListener('input', updateTextFallback);
    updateTextFallback();

    const configuredLat = parseFloat(mapEl.dataset.lat);
    const configuredLng = parseFloat(mapEl.dataset.lng);
    const hasConfigured = Number.isFinite(configuredLat) && Number.isFinite(configuredLng) && !(configuredLat === 0 && configuredLng === 0);
    const alreadyConfirmed = mapEl.dataset.confirmed === '1';

    const FALLBACK_LAT = 4.7110;
    const FALLBACK_LNG = -74.0721;

    let map = null;
    let marker = null;
    let locating = false;
    let submitting = false;

    function setStatus(text, type = 'warn') {
        if (!statusEl) return;
        statusEl.textContent = text;
        statusEl.classList.remove('ok', 'warn');
        statusEl.classList.add(type);
    }

    function clearError() {
        if (errorEl) errorEl.textContent = '';
    }

    function submitLocation() {
        if (submitting || !latInput?.value || !lngInput?.value) return;

        submitting = true;
        clearError();
        setStatus('Guardando tu ubicación…', 'ok');

        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Guardando…';
        }

        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
    }

    function writePin(lat, lng) {
        if (latInput) latInput.value = String(lat);
        if (lngInput) lngInput.value = String(lng);
        if (submitBtn) submitBtn.disabled = false;
        clearError();
    }

    function applyPin(lat, lng, center = true) {
        if (!Number.isFinite(lat) || !Number.isFinite(lng)) return;

        const L = window.L;
        if (L && map) {
            if (marker) {
                marker.setLatLng([lat, lng]);
            } else {
                marker = L.marker([lat, lng], { draggable: true }).addTo(map);
                marker.on('dragend', () => {
                    const position = marker.getLatLng();
                    writePin(position.lat, position.lng);
                    setStatus('Pin actualizado. Revisa que sea tu dirección.', 'ok');
                });
            }

            if (center) map.setView([lat, lng], Math.max(map.getZoom(), 16));
        }

        writePin(lat, lng);
    }

    function initMap() {
        if (map) return;
        const L = window.L;
        if (!L) {
            mapEl.innerHTML = '<div style="padding:14px;color:#f0a6a6;font-size:.85rem">El mapa no está disponible ahora. Inténtalo de nuevo.</div>';
            return;
        }

        const startLat = hasConfigured ? configuredLat : FALLBACK_LAT;
        const startLng = hasConfigured ? configuredLng : FALLBACK_LNG;

        map = L.map(mapEl, { scrollWheelZoom: false }).setView([startLat, startLng], 15);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap',
        }).addTo(map);

        map.on('click', (event) => {
            applyPin(event.latlng.lat, event.latlng.lng);
            setStatus('Pin movido. Revisa que sea tu dirección y confirma.', 'ok');
        });

        if (alreadyConfirmed && hasConfigured) {
            applyPin(configuredLat, configuredLng, false);
            setStatus('📍 Ubicación ya confirmada. Puedes ajustar el pin.', 'ok');
        }
    }

    function revealMap() {
        try {
            mapEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
        } catch (_) {}
    }

    async function runSearch() {
        const query = (searchInput?.value || '').trim();
        if (!query) {
            setStatus('Escribe una dirección o referencia para buscar en el mapa.', 'warn');
            searchInput?.focus();
            return;
        }

        initMap();
        setStatus('Buscando en el mapa…', 'warn');

        if (searchBtn) {
            searchBtn.disabled = true;
            searchBtn.textContent = 'Buscando…';
        }

        try {
            const url = 'https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&accept-language=es&q=' + encodeURIComponent(query);
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('nominatim');
            const data = await response.json();
            if (!Array.isArray(data) || !data.length) {
                setStatus('No encontramos esa dirección. Prueba con calle y barrio, o mueve el pin manualmente.', 'warn');
                return;
            }

            const hit = data[0];
            const lat = Number(hit.lat);
            const lng = Number(hit.lon);
            if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
                setStatus('La búsqueda no devolvió una ubicación válida. Mueve el pin manualmente.', 'warn');
                return;
            }

            applyPin(lat, lng);
            if (refInput && !refInput.value.trim()) refInput.value = String(hit.display_name || query).slice(0, 500);
            setStatus('Ubicación encontrada. Guardando…', 'ok');
            revealMap();
            submitLocation();
        } catch (_) {
            setStatus('No pudimos buscar la dirección ahora. Mueve el pin manualmente o inténtalo de nuevo.', 'warn');
        } finally {
            if (searchBtn) {
                searchBtn.disabled = false;
                searchBtn.textContent = 'Buscar';
            }
        }
    }

    searchBtn?.addEventListener('click', runSearch);
    searchInput?.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            runSearch();
        }
    });

    function locateNow() {
        if (locating) return;
        if (!navigator.geolocation) {
            setStatus('Tu navegador no permite usar la ubicación actual. Mueve el pin manualmente.', 'warn');
            return;
        }

        initMap();
        if (!map) return;

        locating = true;
        if (locateBtn) {
            locateBtn.disabled = true;
            locateBtn.textContent = 'Ubicando…';
        }
        setStatus('Obteniendo tu ubicación…', 'warn');

        const finish = () => {
            locating = false;
            if (locateBtn) {
                locateBtn.disabled = false;
                locateBtn.textContent = 'Usar mi ubicación';
            }
        };

        navigator.geolocation.getCurrentPosition(
            (position) => {
                finish();
                applyPin(position.coords.latitude, position.coords.longitude);
                setStatus('Ubicación detectada. Guardando…', 'ok');
                revealMap();
                submitLocation();
            },
            () => {
                finish();
                setStatus('No pudimos obtener tu ubicación. Revisa los permisos, busca tu dirección o mueve el pin.', 'warn');
            },
            { enableHighAccuracy: true, timeout: 8000, maximumAge: 60000 },
        );
    }

    locateBtn?.addEventListener('click', locateNow);

    if (!alreadyConfirmed && navigator.geolocation && navigator.permissions?.query) {
        navigator.permissions.query({ name: 'geolocation' })
            .then((permission) => {
                if (permission.state === 'granted') locateNow();
            })
            .catch(() => {});
    }

    form.addEventListener('submit', (event) => {
        if (!latInput?.value || !lngInput?.value) {
            event.preventDefault();
            setStatus('⚠️ Falta marcar tu ubicación: usa «Usar mi ubicación», busca tu dirección o toca el mapa.', 'warn');
            if (errorEl) errorEl.textContent = 'Marca tu ubicación en el mapa antes de confirmar.';
            return;
        }

        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Guardando…';
        }
    });

    initMap();
})();
</script>
@endpush
