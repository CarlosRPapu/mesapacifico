@extends('layouts.app')

@section('title', 'Cocina · KDS')

@push('head')
<style>
.kds-root{--kds-line:var(--line);display:grid;gap:14px}
.kds-header{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:16px 18px;border-radius:22px;background:linear-gradient(180deg,rgba(19,33,30,.96),rgba(12,24,22,.98));border:1px solid var(--kds-line);box-shadow:0 12px 32px rgba(0,0,0,.18)}
.kds-heading{display:grid;gap:4px;min-width:0}
.kds-title{font-size:1.45rem;line-height:1.05;margin:0;font-weight:900;letter-spacing:-.03em}
.kds-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.kds-live{display:inline-flex;align-items:center;gap:7px;font-size:.74rem;font-weight:700;color:var(--muted);padding:6px 10px;border-radius:999px;background:#0e1b18;border:1px solid var(--kds-line);white-space:nowrap}
.kds-live-dot{width:7px;height:7px;border-radius:50%;background:var(--ok);box-shadow:0 0 0 4px rgba(53,199,125,.12)}
.kds-root.is-offline .kds-live{color:#f0b26b;border-color:rgba(240,178,107,.45);background:#241a10}
.kds-root.is-offline .kds-live-dot{background:#f0b26b}
.kds-sound{display:inline-flex;align-items:center;gap:7px;min-height:40px;padding:6px 12px;border-radius:999px;border:1px solid var(--kds-line);background:#0f1c19;color:var(--text);font-weight:800;font-size:.78rem;cursor:pointer}
.kds-sound.is-muted{color:var(--muted);background:#101a18}
.kds-sound-dot{width:8px;height:8px;border-radius:50%;background:var(--gold);box-shadow:0 0 0 4px rgba(223,192,122,.16)}
.kds-sound.is-muted .kds-sound-dot{background:#7c8d87;box-shadow:none}
.kds-alert{display:none;align-items:center;gap:10px;padding:12px 14px;border-radius:16px;border:1px solid #7c3437;border-left:4px solid #ef5d62;background:linear-gradient(180deg,rgba(74,32,33,.62),rgba(12,24,22,.97));font-weight:800;color:#ffd6d8}
.kds-alert.is-visible{display:flex;animation:kds-alert-in .25s ease both}
.kds-alert-dot{width:9px;height:9px;border-radius:50%;background:#ef5d62;box-shadow:0 0 0 4px rgba(239,93,98,.16);flex:none}
.kds-summary{display:flex;gap:8px;flex-wrap:wrap}
.kds-chip{display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border-radius:999px;background:#0f1c19;border:1px solid var(--kds-line);font-size:.74rem;font-weight:800;color:var(--muted)}
.kds-chip strong{color:var(--text)}
.kds-grid{display:grid;grid-template-columns:minmax(0,1fr);gap:12px}
.kds-card{display:grid;gap:12px;padding:15px 16px;border-radius:20px;background:linear-gradient(180deg,rgba(19,33,30,.99),rgba(12,24,22,.99));border:1px solid var(--kds-line);box-shadow:0 8px 22px rgba(0,0,0,.16)}
.kds-card.is-awaiting{border-color:#7a5a1f;box-shadow:0 0 0 1px rgba(226,168,74,.22),0 10px 26px rgba(0,0,0,.2)}
.kds-card.is-new{animation:kds-new-card 1.1s ease both}
.kds-card-head{display:flex;justify-content:space-between;gap:12px;align-items:flex-start;flex-wrap:wrap}
.kds-card-title{display:grid;gap:3px;min-width:0}
.kds-card-title strong{font-size:1.12rem;font-weight:900;letter-spacing:-.01em}
.kds-meta{display:flex;align-items:center;gap:6px;flex-wrap:wrap;color:var(--muted);font-size:.76rem;font-weight:700}
.kds-badges{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.kds-badge{padding:5px 9px;border-radius:999px;font-size:.7rem;font-weight:900;letter-spacing:.02em;background:#13231f;border:1px solid var(--kds-line);color:var(--text-soft,#e6efec)}
.kds-badge.pending{background:#4a2021;color:#ffb4b7;border-color:#6d3034}
.kds-badge.confirm{background:#4a3716;color:#ffe0a3;border-color:#75581f}
.kds-badge.printed{background:#1b2b45;color:#c7ddff;border-color:#33507c}
.kds-badge.preparing{background:#47371a;color:#ffd996;border-color:#6d571f}
.kds-badge.ready{background:#123d2a;color:#a5efc7;border-color:#2b6b48}
.kds-badge.origin{background:#122925;color:#b7f3d2;border-color:#285247}
.kds-items{display:grid;gap:8px;padding:11px 12px;border-radius:14px;background:#0b1513;border:1px solid var(--kds-line)}
.kds-item{display:grid;grid-template-columns:auto minmax(0,1fr) auto;gap:8px;align-items:start;font-size:.92rem}
.kds-item-qty{font-weight:900;color:var(--gold);min-width:30px}
.kds-item-name{font-weight:800;line-height:1.25;overflow-wrap:anywhere}
.kds-item-note{grid-column:2/-1;font-size:.74rem;color:#f0c78d;line-height:1.3;margin-top:-4px}
.kds-item-price{font-size:.78rem;color:var(--muted);white-space:nowrap}
.kds-note{padding:9px 11px;border-radius:12px;background:#231f13;border:1px solid #514529;color:#f5ead2;font-size:.8rem;line-height:1.4}
.kds-card-foot{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;border-top:1px solid var(--kds-line);padding-top:12px}
.kds-card-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.kds-card-actions form{margin:0}
.kds-card-actions .btn{min-height:40px;padding:9px 13px;font-size:.8rem}
.kds-total{font-weight:900;color:var(--gold);font-size:.95rem}
.kds-empty{padding:34px 18px;text-align:center;border-radius:20px;border:1px dashed #31443e;background:#0b1412;color:var(--muted)}
.kds-empty strong{display:block;color:var(--text);font-size:1rem;margin-bottom:4px}
@media(min-width:860px){.kds-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:480px){.kds-header{padding:14px}.kds-actions{width:100%}.kds-actions .btn{flex:1 1 auto}.kds-card-actions{width:100%}.kds-card-actions .btn,.kds-card-actions form{flex:1 1 auto}.kds-card-actions form .btn{width:100%}}
@keyframes kds-new-card{0%{box-shadow:0 0 0 0 rgba(239,93,98,.55);transform:translateY(-4px)}45%{box-shadow:0 0 0 10px rgba(239,93,98,0);transform:translateY(0)}100%{box-shadow:0 8px 22px rgba(0,0,0,.16)}}
@keyframes kds-alert-in{from{opacity:0;transform:translateY(-5px)}to{opacity:1;transform:translateY(0)}}
@media(prefers-reduced-motion:reduce){.kds-card.is-new,.kds-alert.is-visible{animation:none!important}}
</style>
@endpush

@section('content')
@php($canConfirm = in_array(auth()->user()->role, ['owner', 'cashier', 'waiter'], true))
@php($canCancel = in_array(auth()->user()->role, ['owner', 'cashier'], true))
@php($money = fn ($value) => '$'.number_format((float) $value, 0, ',', '.'))

<div class="kds-root" data-kds-root data-poll-url="{{ route('restaurant.kds.poll') }}" data-latest-round-id="{{ $latestRoundId }}" data-can-view-money="{{ $canViewMoney ? '1' : '0' }}">
    <header class="kds-header">
        <div class="kds-heading">
            <div class="eyebrow">Operación</div>
            <h1 class="kds-title">Pantalla de cocina</h1>
            <div class="small muted">{{ $restaurant->business?->name }} · {{ $restaurant->requiresOrderConfirmation() ? 'Confirmación en caja/mesero' : 'Entrada directa a cocina' }}</div>
        </div>
        <div class="kds-actions">
            <span class="kds-live" aria-live="polite"><span class="kds-live-dot" aria-hidden="true"></span><span data-kds-live-text>Actualización automática activa</span></span>
            <button class="kds-sound" type="button" data-kds-sound aria-pressed="true" title="Silenciar aviso sonoro de nuevas rondas">
                <span class="kds-sound-dot" aria-hidden="true"></span>
                <span data-kds-sound-label>Sonido</span>
            </button>
            <a class="btn btn-secondary" href="{{ route('restaurant.operations.orders') }}">Ver pedidos</a>
            @if(auth()->user()->hasRole('owner'))
                <a class="btn btn-secondary" href="{{ route('restaurant.more') }}#comandas">Configurar</a>
            @endif
        </div>
    </header>

    <div class="kds-alert" data-kds-alert role="status" aria-live="assertive">
        <span class="kds-alert-dot" aria-hidden="true"></span>
        <span>Nueva ronda recibida en cocina.</span>
    </div>

    <div class="kds-summary">
        <span class="kds-chip">Rondas activas: <strong data-kds-active-count>{{ $rounds->count() }}</strong></span>
        <span class="kds-chip">Pendientes: <strong data-kds-pending-count>{{ $rounds->whereIn('status', ['pending', 'printed'])->count() }}</strong></span>
        @if($restaurant->requiresOrderConfirmation())
            <span class="kds-chip">Por confirmar: <strong data-kds-awaiting-count>{{ $rounds->filter(fn ($round) => $round->isAwaitingConfirmation())->count() }}</strong></span>
        @endif
        <span class="kds-chip">Salida: <strong>{{ ['kds_only' => 'Solo pantalla', 'browser_print' => 'Impresión navegador', 'hybrid' => 'Pantalla + impresión'][$restaurant->commandOutputMode()] ?? 'Solo pantalla' }}</strong></span>
        <span class="kds-chip">Ticket: <strong>{{ $restaurant->ticketPaperWidth() === 'a4' ? 'A4' : $restaurant->ticketPaperWidth() }}</strong></span>
    </div>

    @if($rounds->isEmpty())
        <div class="kds-empty" data-kds-empty>
            <strong>Sin rondas activas</strong>
            Las comandas nuevas aparecerán aquí automáticamente.
        </div>
    @endif

    <div class="kds-grid" data-kds-grid>
        @foreach($rounds as $round)
            <article class="kds-card {{ $round->isAwaitingConfirmation() ? 'is-awaiting' : '' }}" data-round-id="{{ $round->id }}">
                <div class="kds-card-head">
                    <div class="kds-card-title">
                        <strong>{{ $round->table?->name ?? 'Mesa' }} · {{ $round->fullLabel() }} <span class="small muted">({{ $round->roundLabel() }})</span></strong>
                        <div class="kds-meta">
                            <span>{{ $round->created_at?->format('H:i') }}</span>
                            <span>·</span>
                            <span>Origen {{ $round->originLabel() }}</span>
                            @if($round->diner_alias)
                                <span>·</span>
                                <span>Comensal: {{ $round->diner_alias }}</span>
                            @endif
                            @if($round->order)
                                <span>·</span>
                                <span>{{ $round->order->order_number }}</span>
                            @endif
                        </div>
                    </div>
                    <div class="kds-badges">
                        <span class="kds-badge {{ $round->status }}">{{ $round->statusLabel() }}</span>
                        <span class="kds-badge origin">{{ $round->originLabel() }}</span>
                    </div>
                </div>

                <div class="kds-items">
                    @foreach($round->items as $item)
                        <div class="kds-item">
                            <span class="kds-item-qty">{{ $item->quantity }}×</span>
                            <span class="kds-item-name">{{ $item->product_name }}</span>
                            @if($canViewMoney)
                                <span class="kds-item-price">{{ $money($item->subtotal) }}</span>
                            @endif
                            @php($modifierText = $item->modifierText())
                            @if($modifierText !== '')
                                <span class="kds-item-note">Modificadores: {{ $modifierText }}</span>
                            @endif
                            @if($item->notes)
                                <span class="kds-item-note">Nota: {{ $item->notes }}</span>
                            @endif
                        </div>
                    @endforeach
                </div>

                @if($round->notes)
                    <div class="kds-note"><strong>Nota de la ronda:</strong> {{ $round->notes }}</div>
                @endif

                <div class="kds-card-foot">
                    @if($canViewMoney)
                        <span class="kds-total">Total {{ $money($round->total) }}</span>
                    @else
                        <span></span>
                    @endif
                    <div class="kds-card-actions">
                        @if($round->isAwaitingConfirmation())
                            @if($canConfirm)
                                <form method="post" action="{{ route('restaurant.kds.confirm', $round->id) }}">
                                    @csrf
                                    <button class="btn btn-primary" type="submit">Aceptar comanda</button>
                                </form>
                            @else
                                <span class="kds-badge confirm">Pendiente de confirmar en caja</span>
                            @endif
                        @endif

                        <form method="post" action="{{ route('restaurant.kds.print', $round->id) }}" target="_blank" data-kds-print-form>
                            @csrf
                            <input type="hidden" name="auto" value="1">
                            <button class="btn btn-secondary" type="submit">{{ (int) $round->print_count > 0 ? 'Reimprimir' : 'Imprimir comanda' }}</button>
                        </form>

                        @if(! $round->isAwaitingConfirmation() && in_array($round->status, ['pending', 'printed'], true))
                            <form method="post" action="{{ route('restaurant.kds.preparing', $round->id) }}">
                                @csrf
                                <button class="btn btn-secondary" type="submit">En preparación</button>
                            </form>
                        @endif

                        @if(! $round->isAwaitingConfirmation() && ! in_array($round->status, ['ready', 'served'], true))
                            <form method="post" action="{{ route('restaurant.kds.ready', $round->id) }}">
                                @csrf
                                <button class="btn btn-primary" type="submit">Marcar lista</button>
                            </form>
                        @endif

                        @if($round->status === 'ready')
                            <form method="post" action="{{ route('restaurant.kds.served', $round->id) }}">
                                @csrf
                                <button class="btn btn-secondary" type="submit">Marcar servida</button>
                            </form>
                        @endif

                        @if($round->table)
                            <a class="btn btn-secondary" href="{{ route('restaurant.kds.table', $round->table->id) }}">Cuenta de mesa</a>
                        @endif

                        @if($canCancel && ! $round->isAwaitingConfirmation())
                            <form method="post" action="{{ route('restaurant.kds.cancel', $round->id) }}" onsubmit="return confirm('¿Cancelar esta ronda? Se restaurará el stock de sus platos.');">
                                @csrf
                                <button class="btn btn-danger" type="submit">Cancelar</button>
                            </form>
                        @endif
                    </div>
                </div>
            </article>
        @endforeach
    </div>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const root = document.querySelector('[data-kds-root]');
    if (!root) return;

    const pollUrl = root.dataset.pollUrl || '';
    let latestId = Number(root.dataset.latestRoundId || 0);
    const alertEl = root.querySelector('[data-kds-alert]');
    const soundButton = root.querySelector('[data-kds-sound]');
    const soundLabel = root.querySelector('[data-kds-sound-label]');
    const liveText = root.querySelector('[data-kds-live-text]');
    const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

    let soundEnabled = true;
    try { soundEnabled = localStorage.getItem('kds_sound_enabled') !== '0'; } catch (_) {}
    let audioCtx = null;

    function syncSoundButton() {
        if (!soundButton) return;
        soundButton.classList.toggle('is-muted', !soundEnabled);
        soundButton.setAttribute('aria-pressed', soundEnabled ? 'true' : 'false');
        if (soundLabel) soundLabel.textContent = soundEnabled ? 'Sonido' : 'Silencio';
    }
    syncSoundButton();

    function ensureAudio() {
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return null;
            if (!audioCtx) audioCtx = new Ctx();
            if (audioCtx.state === 'suspended') audioCtx.resume().catch(() => {});
            return audioCtx;
        } catch (_) { return null; }
    }

    let activeAlarmMaster = null;
    let activeAlarmOscillators = [];

    function stopAlarm() {
        if (!audioCtx) return;
        const now = audioCtx.currentTime;
        if (activeAlarmMaster) {
            try {
                activeAlarmMaster.gain.cancelScheduledValues(now);
                activeAlarmMaster.gain.setValueAtTime(0.0001, now);
            } catch (_) {}
        }
        activeAlarmOscillators.forEach(osc => {
            try { osc.stop(now + 0.03); } catch (_) {}
        });
        activeAlarmOscillators = [];
        activeAlarmMaster = null;
    }

    function playAlarm(durationMs = 6000) {
        if (!soundEnabled) return;
        const ctx = ensureAudio();
        if (!ctx) return;
        try {
            stopAlarm();
            const now = ctx.currentTime;
            const duration = Math.max(1200, durationMs) / 1000;
            const end = now + duration;

            const master = ctx.createGain();
            master.gain.setValueAtTime(0.0001, now);

            let cursor = now;
            while (cursor < end - 0.08) {
                const onEnd = Math.min(cursor + 0.36, end);
                master.gain.exponentialRampToValueAtTime(0.95, cursor + 0.015);
                master.gain.setValueAtTime(0.95, onEnd);
                master.gain.exponentialRampToValueAtTime(0.0001, Math.min(onEnd + 0.08, end));
                cursor += 0.5;
            }
            master.gain.setValueAtTime(0.0001, end);
            master.connect(ctx.destination);
            activeAlarmMaster = master;

            const high = ctx.createOscillator();
            high.type = 'square';
            const low = ctx.createOscillator();
            low.type = 'sawtooth';
            const highGain = ctx.createGain();
            highGain.gain.value = 0.65;
            const lowGain = ctx.createGain();
            lowGain.gain.value = 0.35;
            high.connect(highGain);
            low.connect(lowGain);
            highGain.connect(master);
            lowGain.connect(master);

            let t = now;
            let step = 0;
            while (t < end) {
                high.frequency.setValueAtTime(step % 2 === 0 ? 1000 : 1320, t);
                low.frequency.setValueAtTime(step % 2 === 0 ? 500 : 660, t);
                t += 0.25;
                step++;
            }

            high.start(now);
            low.start(now);
            high.stop(end + 0.05);
            low.stop(end + 0.05);
            activeAlarmOscillators = [high, low];
        } catch (_) {}
    }

    soundButton?.addEventListener('click', () => {
        soundEnabled = !soundEnabled;
        try { localStorage.setItem('kds_sound_enabled', soundEnabled ? '1' : '0'); } catch (_) {}
        syncSoundButton();
        if (soundEnabled) {
            ensureAudio();
            playAlarm(6000);
        } else {
            stopAlarm();
        }
    });

    window.addEventListener('pointerdown', () => { ensureAudio(); }, { once: true, passive: true });

    function highlightNewest() {
        let newId = null;
        try {
            newId = Number(sessionStorage.getItem('kds_new_round') || 0);
            if (newId) sessionStorage.removeItem('kds_new_round');
        } catch (_) {}
        if (!newId) return;
        const card = root.querySelector(`[data-round-id="${newId}"]`);
        if (card) {
            card.classList.add('is-new');
            if (alertEl) {
                alertEl.classList.add('is-visible');
                window.setTimeout(() => alertEl.classList.remove('is-visible'), 4200);
            }
        }
    }
    highlightNewest();

    async function poll() {
        if (!pollUrl || !navigator.onLine) return;
        try {
            const response = await fetch(pollUrl, { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
            if (!response.ok) throw new Error('poll failed');
            const data = await response.json();
            root.classList.remove('is-offline');
            if (liveText) liveText.textContent = 'Actualización automática activa';

            const activeCount = root.querySelector('[data-kds-active-count]');
            const pendingCount = root.querySelector('[data-kds-pending-count]');
            const awaitingCount = root.querySelector('[data-kds-awaiting-count]');
            if (activeCount) activeCount.textContent = String(data.active_count ?? 0);
            if (pendingCount) pendingCount.textContent = String(data.pending_count ?? 0);
            if (awaitingCount) awaitingCount.textContent = String(data.awaiting_confirmation_count ?? 0);

            const incomingId = Number(data.latest_round_id || 0);
            if (incomingId > latestId) {
                latestId = incomingId;
                playAlarm(6000);
                try { sessionStorage.setItem('kds_new_round', String(incomingId)); } catch (_) {}
                if (alertEl) alertEl.classList.add('is-visible');
                window.setTimeout(() => window.location.reload(), soundEnabled ? 6300 : 250);
            }
        } catch (_) {
            root.classList.add('is-offline');
            if (liveText) liveText.textContent = 'Sin conexión, reintentando…';
        }
    }

    root.querySelectorAll('[data-kds-print-form]').forEach(form => {
        form.addEventListener('submit', () => {
            window.setTimeout(() => window.location.reload(), 900);
        });
    });

    window.setInterval(poll, 5000);
})();
</script>
@endpush
