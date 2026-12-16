@extends('layouts.app')
@section('title','Combos')
@section('content')
@php($draftCombos = $combos->where('is_active', false)->values())
@php($publishedCombos = $combos->where('is_active', true)->values())
<div class="topbar">
    <div>
        <div class="eyebrow">Contenido</div>
        <h1 class="page-title">Combos</h1>
        <div class="small muted">Crea paquetes de varios productos a un precio fijo. Los combos nuevos y los sugeridos por IA se guardan como borrador: revísalos y apruébalos antes de mostrarlos al cliente. El inventario de cada componente se descuenta y repone automáticamente.</div>
    </div>
    <div class="inline">
        <a class="btn btn-secondary" href="{{ route('restaurant.products') }}">Volver al menú</a>
        @if(auth()->user()?->role === 'owner')
            <form method="post" action="{{ route('restaurant.combos.suggest') }}" style="display:inline" data-combo-suggest>
                @csrf
                <button class="btn btn-secondary" type="submit">Sugerir combos con IA</button>
            </form>
        @endif
        <button class="btn btn-primary" type="button" onclick="document.getElementById('newCombo').showModal()">+ Nuevo combo</button>
    </div>
</div>

@if($draftCombos->isNotEmpty())
    <div class="card" style="margin-bottom:12px;border-left:4px solid #f0ad4e">
        <strong>{{ $draftCombos->count() }} {{ $draftCombos->count() === 1 ? 'combo pendiente' : 'combos pendientes' }} de revisión.</strong>
        <span class="small muted">Revisa el precio y el descuento, y aprueba los que quieras mostrar en la carta.</span>
    </div>
@endif

@if(session('combo_suggestions') !== null)
    <section style="margin-bottom:16px">
        <div class="inline" style="justify-content:space-between;align-items:center;margin-bottom:8px">
            <h2 class="section-title" style="margin:0">Sugerencias con IA</h2>
            <span class="small muted">Combos propuestos para vender más. Se guardan como borrador; revísalos y apruébalos para publicarlos.</span>
        </div>
        @php($suggestions = (array) session('combo_suggestions'))
        @if(count($suggestions) === 0)
            <div class="card"><div class="empty">No hay suficientes productos activos y disponibles para armar combos. Activa al menos 2 productos del menú e inténtalo de nuevo.</div></div>
        @else
            <div class="card">
                <div class="inline" style="flex-wrap:wrap;gap:12px;align-items:stretch">
                    @foreach($suggestions as $proposal)
                        <div class="card" style="flex:1 1 260px;min-width:240px;margin:0;border:1px solid rgba(0,0,0,.08)">
                            <div class="inline" style="justify-content:space-between;align-items:flex-start">
                                <h3 class="section-title" style="margin:0;font-size:1.05em">{{ $proposal['name'] }}</h3>
                                <span class="badge ready">-{{ (int) ($proposal['savings_percent'] ?? 0) }}%</span>
                            </div>
                            <div class="small muted" style="margin-top:6px">
                                @foreach(($proposal['items'] ?? []) as $item)
                                    {{ $item['quantity'] }}× {{ $item['name'] }}@if(! $loop->last) · @endif
                                @endforeach
                            </div>
                            <div class="small" style="margin-top:10px">
                                <div class="muted">Suma normal: <s>${{ number_format((float) ($proposal['normal_total'] ?? 0), 0, ',', '.') }}</s></div>
                                <div>Precio combo: <strong>${{ number_format((float) ($proposal['price'] ?? 0), 0, ',', '.') }}</strong></div>
                                <div style="color:#3bb273">Descuento / ahorro: ${{ number_format((float) ($proposal['savings'] ?? 0), 0, ',', '.') }} ({{ (int) ($proposal['savings_percent'] ?? 0) }}%)</div>
                            </div>
                            <form method="post" action="{{ route('restaurant.combos.store') }}" style="margin-top:12px">
                                @csrf
                                <input type="hidden" name="name" value="{{ $proposal['name'] }}">
                                <input type="hidden" name="description" value="{{ $proposal['description'] ?? '' }}">
                                <input type="hidden" name="price" value="{{ $proposal['price'] }}">
                                <input type="hidden" name="is_active" value="0">
                                @foreach(($proposal['items'] ?? []) as $index => $item)
                                    <input type="hidden" name="items[{{ $index }}][product_id]" value="{{ $item['product_id'] }}">
                                    <input type="hidden" name="items[{{ $index }}][quantity]" value="{{ $item['quantity'] }}">
                                @endforeach
                                <button class="btn btn-primary" type="submit">Guardar como borrador</button>
                            </form>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </section>
@endif

<dialog class="modal" id="newCombo">
    <form class="form-grid" method="post" action="{{ route('restaurant.combos.store') }}" enctype="multipart/form-data" novalidate data-combo-form>
        @csrf
        <div class="inline" style="justify-content:space-between">
            <h3 style="margin:0">Nuevo combo</h3>
            <button type="button" class="btn btn-ghost" onclick="this.closest('dialog').close()">✕</button>
        </div>
        @include('restaurant.combos._form', ['combo' => null, 'products' => $products])
        <div class="inline" style="margin-top:8px;flex-wrap:wrap">
            <button class="btn btn-secondary" type="submit" name="is_active" value="0">Guardar borrador</button>
            <button class="btn btn-primary" type="submit" name="is_active" value="1">Aprobar y mostrar en carta</button>
        </div>
    </form>
</dialog>

<section style="margin-bottom:20px">
    <div class="inline" style="justify-content:space-between;align-items:center;margin-bottom:8px">
        <h2 class="section-title" style="margin:0">Pendientes de revisión</h2>
        <span class="small muted">{{ $draftCombos->count() }} {{ $draftCombos->count() === 1 ? 'borrador' : 'borradores' }}. Acepta o ajusta antes de publicar.</span>
    </div>
    @forelse($draftCombos as $combo)
        @include('restaurant.combos._card', ['combo' => $combo, 'products' => $products])
    @empty
        <div class="card"><div class="empty">No hay combos pendientes. Los combos nuevos y los generados por IA aparecerán aquí como borradores para que los aceptes o ajustes.</div></div>
    @endforelse
</section>

<section style="margin-bottom:20px">
    <div class="inline" style="justify-content:space-between;align-items:center;margin-bottom:8px">
        <h2 class="section-title" style="margin:0">Combos publicados</h2>
        <span class="small muted">Visibles en la carta, el catálogo y WhatsApp.</span>
    </div>
    @forelse($publishedCombos as $combo)
        @include('restaurant.combos._card', ['combo' => $combo, 'products' => $products])
    @empty
        <div class="card"><div class="empty">Todavía no hay combos publicados. Aprueba un borrador para ofrecerlo en la carta y por WhatsApp.</div></div>
    @endforelse
</section>
@endsection
@push('scripts')
<script>
(() => {
    const money = value => '$' + Math.round(Number(value) || 0).toLocaleString('es-CO', { maximumFractionDigits: 0 });

    const recalc = form => {
        const pricing = form.querySelector('[data-combo-pricing]');
        if (!pricing) return;

        const priceInput = form.querySelector('[data-combo-price]');
        let regular = 0;

        form.querySelectorAll('[data-combo-row]').forEach(row => {
            const select = row.querySelector('[data-combo-select]');
            const qty = row.querySelector('[data-combo-qty]');
            if (!select || !qty) return;
            const option = select.options[select.selectedIndex];
            const price = option ? Number(option.dataset.price || 0) : 0;
            const quantity = Math.max(0, Number(qty.value || 0));
            regular += price * quantity;
        });

        const comboPrice = Math.max(0, Number(priceInput?.value || 0));
        const discount = Math.max(0, regular - comboPrice);
        const percent = regular > 0 ? Math.round(discount / regular * 100) : 0;

        const set = (selector, value) => {
            const el = pricing.querySelector(selector);
            if (el) el.textContent = value;
        };

        set('[data-combo-regular]', money(regular));
        set('[data-combo-discount]', money(discount));
        set('[data-combo-percent]', percent + '%');
        set('[data-combo-savings]', money(discount));
    };

    document.querySelectorAll('[data-combo-suggest]').forEach(form => {
        form.addEventListener('submit', () => {
            const button = form.querySelector('button[type="submit"]');
            if (!button) return;
            button.disabled = true;
            button.textContent = 'Generando…';
        });
    });

    document.querySelectorAll('[data-combo-form]').forEach(form => {
        const list = form.querySelector('[data-combo-items]');
        const button = form.querySelector('[data-combo-add]');
        const template = form.querySelector('template[data-combo-template]');

        if (list && button && template) {
            let next = Number(list.dataset.next || list.querySelectorAll('[data-combo-row]').length || 0);

            button.addEventListener('click', () => {
                const html = template.innerHTML.split('__INDEX__').join(String(next++));
                const wrapper = document.createElement('div');
                wrapper.innerHTML = html.trim();
                list.appendChild(wrapper.firstElementChild);
                recalc(form);
            });

            list.addEventListener('click', event => {
                const remove = event.target.closest('[data-combo-remove]');
                if (!remove) return;
                const rows = list.querySelectorAll('[data-combo-row]');
                if (rows.length <= 1) return;
                remove.closest('[data-combo-row]')?.remove();
                recalc(form);
            });
        }

        form.addEventListener('input', () => recalc(form));
        form.addEventListener('change', () => recalc(form));
        recalc(form);
    });
})();
</script>
@endpush
