@php($paperWidth = $restaurant->ticketPaperWidth())
@php($isA4 = $paperWidth === 'a4')
@php($showPrices = $restaurant->showPricesOnTicket())
@php($money = fn ($value) => '$'.number_format((float) $value, 0, ',', '.'))
@php($timezone = $restaurant->timezoneName())
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ $round->fullLabel() }} · {{ $round->table?->name }} · {{ $business?->name ?? 'Comanda' }}</title>
<style>
@page {
    size: {{ $isA4 ? 'A4' : $paperWidth.' auto' }};
    margin: {{ $isA4 ? '12mm' : '2mm' }};
}
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: #fff; color: #000; }
body {
    width: {{ $isA4 ? '190mm' : ($paperWidth === '58mm' ? '54mm' : '76mm') }};
    max-width: 100%;
    margin: 0 auto;
    padding: {{ $isA4 ? '8mm 6mm' : '3mm 2mm' }};
    font-family: {{ $isA4 ? 'Arial, Helvetica, sans-serif' : '"Courier New", Courier, monospace' }};
    font-size: {{ $paperWidth === '58mm' ? '10px' : ($isA4 ? '13px' : '11px') }};
    line-height: 1.35;
    color: #000;
}
.ticket { width: 100%; }
.ticket-center { text-align: center; }
.ticket-brand { font-size: 1.12em; font-weight: 800; margin: 0 0 2px; letter-spacing: .02em; }
.ticket-sub { font-size: .92em; margin: 0; }
.ticket-rule { border: 0; border-top: 1px dashed #000; margin: 6px 0; }
.ticket-meta { display: grid; grid-template-columns: auto minmax(0,1fr); gap: 2px 8px; margin: 4px 0; }
.ticket-meta dt { font-weight: 700; margin: 0; }
.ticket-meta dd { margin: 0; text-align: right; overflow-wrap: anywhere; }
.ticket-round { font-size: 1.35em; font-weight: 900; text-align: center; margin: 4px 0; letter-spacing: .04em; }
.ticket-items { width: 100%; border-collapse: collapse; margin: 4px 0; }
.ticket-items th { text-align: left; font-size: .82em; text-transform: uppercase; letter-spacing: .06em; border-bottom: 1px solid #000; padding: 2px 0; }
.ticket-items td { vertical-align: top; padding: 3px 0; border-bottom: 1px dotted #999; }
.ticket-items .qty { width: 1.8em; font-weight: 800; white-space: nowrap; }
.ticket-items .name { font-weight: 700; overflow-wrap: anywhere; }
.ticket-items .price { text-align: right; white-space: nowrap; padding-left: 6px; }
.ticket-item-note { display: block; font-size: .9em; font-weight: 400; margin-top: 1px; }
.ticket-note { border: 1px dashed #000; padding: 4px 5px; margin-top: 6px; font-size: .92em; }
.ticket-total { display: flex; justify-content: space-between; gap: 8px; font-weight: 900; font-size: 1.08em; margin-top: 6px; padding-top: 4px; border-top: 1px solid #000; }
.ticket-foot { text-align: center; font-size: .85em; margin-top: 8px; }
.ticket-reprint { text-align: center; font-weight: 900; letter-spacing: .08em; border: 1px solid #000; padding: 2px 4px; margin-bottom: 4px; }
.ticket-actions { margin-top: 14px; display: flex; gap: 8px; justify-content: center; }
.ticket-actions button { border: 1px solid #000; background: #fff; color: #000; padding: 8px 14px; font: inherit; font-weight: 700; border-radius: 6px; cursor: pointer; }
@media print {
    body { width: 100%; padding: 0; }
    .ticket-actions { display: none !important; }
}
</style>
</head>
<body>
<main class="ticket">
    <header class="ticket-center">
        <h1 class="ticket-brand">{{ $business?->name ?? 'Restaurante' }}</h1>
        <p class="ticket-sub">Comanda de cocina</p>
    </header>

    <hr class="ticket-rule">

    @if($reprint || (int) $round->print_count > 1)
        <div class="ticket-reprint">REIMPRESIÓN</div>
    @endif

    <div class="ticket-round">{{ $round->fullLabel() }} <span>({{ $round->roundLabel() }})</span></div>

    <dl class="ticket-meta">
        <dt>Mesa</dt><dd>{{ $round->table?->name ?? '—' }}</dd>
        <dt>Ronda</dt><dd>{{ $round->roundLabel() }} · {{ $round->fullLabel() }}</dd>
        <dt>Hora</dt><dd>{{ $round->created_at?->copy()->setTimezone($timezone)->format('d/m/Y H:i') }}</dd>
        <dt>Origen</dt><dd>{{ $round->originLabel() }} ({{ strtoupper($round->origin) }})</dd>
        @if($round->diner_alias)
            <dt>Comensal</dt><dd>{{ $round->diner_alias }}</dd>
        @endif
        @if($round->order)
            <dt>Pedido</dt><dd>{{ $round->order->order_number }}</dd>
        @endif
        @if($round->session)
            <dt>Sesión mesa</dt><dd>#{{ $round->session->id }}</dd>
        @endif
    </dl>

    <hr class="ticket-rule">

    <table class="ticket-items">
        <thead>
            <tr>
                <th>Cant</th>
                <th>Plato</th>
                @if($showPrices)
                    <th style="text-align:right">Importe</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach($round->items as $item)
                <tr>
                    <td class="qty">{{ $item->quantity }}x</td>
                    <td class="name">
                        {{ $item->product_name }}
                        @php($modifierText = $item->modifierText())
                        @if($modifierText !== '')
                            <span class="ticket-item-note">Modificadores: {{ $modifierText }}</span>
                        @endif
                        @if($item->notes)
                            <span class="ticket-item-note">Nota: {{ $item->notes }}</span>
                        @endif
                    </td>
                    @if($showPrices)
                        <td class="price">{{ $money($item->subtotal) }}</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>

    @if($round->notes)
        <div class="ticket-note"><strong>Nota general:</strong> {{ $round->notes }}</div>
    @endif

    @if($showPrices)
        <div class="ticket-total"><span>Total ronda</span><span>{{ $money($round->total) }}</span></div>
    @else
        <div class="ticket-foot">Precios ocultos en cocina.</div>
    @endif

    <footer class="ticket-foot">
        {{ $round->statusLabel() }} · {{ $round->print_count > 0 ? 'Impresión #'.$round->print_count : 'Primera impresión' }}
        <br>
        {{ $round->isAwaitingConfirmation() ? 'Pendiente de confirmación en caja/mesero' : 'Comanda verificada' }}
    </footer>

    <div class="ticket-actions">
        <button type="button" onclick="window.print()">Imprimir</button>
        <button type="button" onclick="window.close()">Cerrar</button>
    </div>
</main>
@if($autoPrint)
<script>
window.addEventListener('load', function () {
    window.setTimeout(function () {
        try { window.print(); } catch (_) {}
    }, 120);
});
</script>
@endif
</body>
</html>
