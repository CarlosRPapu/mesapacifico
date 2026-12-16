@php($editId = 'combo-'.$combo->id)
@php($regular = $combo->items->sum(fn ($item) => (float) ($item->product?->price ?? 0) * (int) $item->quantity))
@php($comboPrice = (float) $combo->price)
@php($discount = max(0, $regular - $comboPrice))
@php($discountPercent = $regular > 0 ? (int) round($discount / $regular * 100) : 0)
<div class="card" style="margin-bottom:12px">
    <div class="inline" style="justify-content:space-between;align-items:flex-start">
        <div>
            <h2 class="section-title" style="margin:0">{{ $combo->name }}</h2>
            <div class="small muted" style="margin-top:4px">
                ${{ number_format($comboPrice, 0, ',', '.') }} · {{ $combo->items->count() }} {{ $combo->items->count() === 1 ? 'producto' : 'productos' }}
                @if($combo->starts_on || $combo->ends_on)
                    · {{ $combo->starts_on?->format('d/m/Y') ?? 'hoy' }} al {{ $combo->ends_on?->format('d/m/Y') ?? 'sin límite' }}
                @endif
            </div>
            <div class="small muted" style="margin-top:2px">
                @foreach($combo->items as $item)
                    {{ $item->quantity }}× {{ $item->product?->name ?? 'Producto eliminado' }}@if(! $loop->last) · @endif
                @endforeach
            </div>
            <div class="small" style="margin-top:6px">
                Suma regular: <s>${{ number_format($regular, 0, ',', '.') }}</s>
                · Descuento: <strong>${{ number_format($discount, 0, ',', '.') }}</strong> ({{ $discountPercent }}%)
            </div>
        </div>
        <div class="inline" style="gap:6px">
            @if($combo->is_active)
                <span class="badge ready">Publicado</span>
                <span class="badge {{ $combo->isOrderable() ? 'ready' : 'cancelled' }}">{{ $combo->isOrderable() ? 'Pedible' : 'No pedible' }}</span>
            @else
                <span class="badge cancelled">Borrador · pendiente de revisión</span>
            @endif
        </div>
    </div>
    <div class="inline" style="margin-top:12px;flex-wrap:wrap">
        <form method="post" action="{{ route('restaurant.combos.toggle', $combo) }}">@csrf @method('PATCH')
            <button class="btn {{ $combo->is_active ? 'btn-secondary' : 'btn-primary' }}">{{ $combo->is_active ? 'Ocultar de la carta' : 'Aprobar y mostrar en carta' }}</button>
        </form>
        <button class="btn btn-secondary" type="button" onclick="document.getElementById('{{ $editId }}').showModal()">{{ $combo->is_active ? 'Editar' : 'Ajustar' }}</button>
        <form method="post" action="{{ route('restaurant.combos.destroy', $combo) }}" onsubmit="return confirm('¿Eliminar este combo? Los pedidos anteriores conservan su detalle guardado.');">@csrf @method('DELETE')<button class="btn btn-ghost" style="color:#ef6b6b">Eliminar</button></form>
    </div>
    <dialog class="modal" id="{{ $editId }}">
        <form class="form-grid" method="post" action="{{ route('restaurant.combos.update', $combo) }}" enctype="multipart/form-data" novalidate data-combo-form>
            @csrf
            @method('PUT')
            <div class="inline" style="justify-content:space-between">
                <h3 style="margin:0">Ajustar combo</h3>
                <button type="button" class="btn btn-ghost" onclick="this.closest('dialog').close()">✕</button>
            </div>
            @include('restaurant.combos._form', ['combo' => $combo, 'products' => $products])
            <div class="inline" style="margin-top:8px;flex-wrap:wrap">
                <button class="btn btn-secondary" type="submit" name="is_active" value="0">Guardar borrador</button>
                <button class="btn btn-primary" type="submit" name="is_active" value="1">Aprobar y mostrar en carta</button>
            </div>
        </form>
    </dialog>
</div>
