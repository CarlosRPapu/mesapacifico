@php
    $pushUser = auth()->user();
    $pushVisible = $pushUser
        && session('pin_verified')
        && $pushUser->active
        && in_array($pushUser->role, ['owner', 'cashier', 'waiter', 'kitchen', 'delivery'], true);
@endphp

@if($pushVisible)
    <section class="card push-card" data-push-card
             data-status-url="{{ route('push.status') }}"
             data-public-key-url="{{ route('push.key') }}"
             data-subscription-url="{{ route('push.store') }}"
             data-test-url="{{ route('push.test') }}"
             aria-labelledby="pushCardTitle">
        <div class="push-head">
            <div class="push-heading">
                <h2 class="push-title" id="pushCardTitle">Notificaciones push</h2>
                <p class="push-subtitle">Recibe avisos de pedidos nuevos, comandas y pedidos listos en este dispositivo.</p>
            </div>
            <span class="push-status-badge" data-push-badge data-tone="neutral">Comprobando…</span>
        </div>

        <p class="push-summary" data-push-summary role="status" aria-live="polite">Revisando el estado de las notificaciones…</p>
        <p class="push-detail" data-push-detail hidden></p>
        <p class="push-feedback" data-push-feedback role="status" aria-live="polite" hidden></p>

        <div class="push-actions">
            <button type="button" class="btn btn-primary" data-push-enable>Activar notificaciones</button>
            @if($pushUser->canSendPushTest())
                <button type="button" class="btn btn-secondary" data-push-test hidden>Enviar prueba</button>
            @endif
        </div>

        <div class="push-links">
            <button type="button" class="push-link" data-push-refresh>Actualizar estado</button>
            <button type="button" class="push-link" data-push-disable hidden>Desactivar este dispositivo</button>
        </div>
    </section>
@endif
