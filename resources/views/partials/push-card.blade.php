<div class="card" style="margin-bottom:12px" data-push-card
     data-status-url="{{ route('push.status') }}"
     data-subscription-url="{{ route('push.store') }}"
     data-test-url="{{ route('push.test') }}">
    <div class="inline" style="justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
        <div>
            <strong>Avisos de pedidos en este dispositivo</strong>
            <div class="small muted">Recibe notificaciones de nuevos pedidos, comandas y pedidos listos.</div>
        </div>
        <span class="badge pending" data-push-badge>Comprobando…</span>
    </div>

    <div class="spacer"></div>

    <div class="small" data-push-summary role="status" aria-live="polite">Revisando el estado de las notificaciones…</div>
    <div class="small muted" data-push-detail style="margin-top:6px"></div>
    <div class="small" data-push-feedback role="status" aria-live="polite" style="margin-top:8px"></div>

    <div class="spacer"></div>

    <div class="inline" style="flex-wrap:wrap;gap:8px">
        <button type="button" class="btn btn-primary" data-push-enable>Activar avisos</button>
        <button type="button" class="btn btn-secondary" data-push-test>Enviar prueba</button>
        <button type="button" class="btn btn-secondary" data-push-disable>Desactivar este dispositivo</button>
        <button type="button" class="btn btn-secondary" data-push-refresh>Actualizar estado</button>
    </div>
</div>
