@extends('layouts.app')
@section('title','Promociones')
@section('content')
<div class="topbar">
    <div>
        <div class="eyebrow">Contenido</div>
        <h1 class="page-title">Promociones</h1>
        <div class="small muted">Crea descuentos por porcentaje o valor fijo para todo el menú, una categoría o un producto.</div>
    </div>
    <div class="inline">
        <a class="btn btn-secondary" href="{{ route('restaurant.products') }}">Volver al menú</a>
        <button class="btn btn-primary" type="button" onclick="document.getElementById('newPromotion').showModal()">+ Nueva promoción</button>
    </div>
</div>

@if(($pendingCombos ?? 0) > 0)
<div class="card" style="margin-bottom:12px;border-left:4px solid #f0ad4e">
    <div class="inline" style="justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
        <div>
            <strong>{{ $pendingCombos }} {{ $pendingCombos === 1 ? 'combo pendiente' : 'combos pendientes' }} de revisión</strong>
            <div class="small muted">Los combos generados por IA están como borrador. Revísalos y apruébalos antes de publicarlos.</div>
        </div>
        <a class="btn btn-primary" href="{{ route('restaurant.combos') }}">Revisar combos</a>
    </div>
</div>
@endif

<dialog class="modal" id="newPromotion">
    <form class="form-grid" method="post" action="{{ route('restaurant.promotions.store') }}" novalidate>
        @csrf
        <input type="hidden" name="form_id" value="new">
        <div class="inline" style="justify-content:space-between">
            <h3 style="margin:0">Nueva promoción</h3>
            <button type="button" class="btn btn-ghost" onclick="this.closest('dialog').close()">✕</button>
        </div>
        @include('restaurant.promotions._form', ['promotion' => null, 'prefix' => 'new', 'categories' => $categories, 'products' => $products])
        <button class="btn btn-primary">Crear promoción</button>
    </form>
</dialog>

@forelse($promotions as $promotion)
    @php($editId='promotion-'.$promotion->id)
    <div class="card" style="margin-bottom:12px">
        <div class="inline" style="justify-content:space-between;align-items:flex-start">
            <div>
                <h2 class="section-title" style="margin:0">{{ $promotion->name }}</h2>
                <div class="small muted" style="margin-top:4px">
                    {{ $promotion->discountLabel() }} · {{ $promotion->scopeLabel() }} · desde {{ $promotion->min_quantity }} {{ $promotion->min_quantity === 1 ? 'unidad' : 'unidades' }}
                    @if($promotion->scheduleLabel()) · {{ $promotion->scheduleLabel() }} @endif
                </div>
            </div>
            <span class="badge {{ $promotion->active ? 'ready' : 'cancelled' }}">{{ $promotion->active ? 'Activa' : 'Inactiva' }}</span>
        </div>
        <div class="inline" style="margin-top:12px">
            <button class="btn btn-secondary" type="button" onclick="document.getElementById('{{ $editId }}').showModal()">Editar</button>
            <form method="post" action="{{ route('restaurant.promotions.toggle', $promotion) }}">@csrf @method('PATCH')<button class="btn btn-secondary">{{ $promotion->active ? 'Desactivar' : 'Activar' }}</button></form>
            <form method="post" action="{{ route('restaurant.promotions.destroy', $promotion) }}" onsubmit="return confirm('¿Eliminar esta promoción? Los pedidos anteriores conservan su descuento guardado.');">@csrf @method('DELETE')<button class="btn btn-ghost" style="color:#ef6b6b">Eliminar</button></form>
        </div>
        <dialog class="modal" id="{{ $editId }}">
            <form class="form-grid" method="post" action="{{ route('restaurant.promotions.update', $promotion) }}" novalidate>
                @csrf
                @method('PUT')
                <input type="hidden" name="form_id" value="{{ $editId }}">
                <div class="inline" style="justify-content:space-between">
                    <h3 style="margin:0">Editar promoción</h3>
                    <button type="button" class="btn btn-ghost" onclick="this.closest('dialog').close()">✕</button>
                </div>
                @include('restaurant.promotions._form', ['promotion' => $promotion, 'prefix' => $editId, 'categories' => $categories, 'products' => $products])
                <button class="btn btn-primary">Guardar cambios</button>
            </form>
        </dialog>
    </div>
@empty
    <div class="card"><div class="empty">Todavía no hay promociones. Crea la primera para mostrarla en la carta y aplicarla automáticamente al cobrar.</div></div>
@endforelse
@endsection
@push('scripts')
<script>
(() => {
    const sync = (root) => {
        const scope = root.querySelector('[data-promo-scope]')?.value || 'all';
        root.querySelectorAll('[data-promo-category]').forEach(el => el.hidden = scope !== 'category');
        root.querySelectorAll('[data-promo-product]').forEach(el => el.hidden = scope !== 'product');
    };
    document.querySelectorAll('dialog.modal').forEach(dialog => {
        const root = dialog.querySelector('form');
        if (!root) return;
        sync(root);
        root.querySelector('[data-promo-scope]')?.addEventListener('change', () => sync(root));
    });

    const submitted = @json(old('form_id'));
    if (submitted) {
        const dialog = submitted === 'new'
            ? document.getElementById('newPromotion')
            : document.getElementById(submitted);
        dialog?.showModal();
    }
})();
</script>
@endpush
