@extends('layouts.app')
@section('title','Menú')
@section('content')
@php($canEdit=auth()->user()->canManageMenu())
@php($canManageStock=auth()->user()->canManageStock())
@php($canViewMoney=auth()->user()->canViewFinance())
@php($submitted=old('form_id'))
@php($hasFilters=$selectedCategoryId !== null || $search !== '')
<header class="topbar menu-topbar">
    <div class="menu-topbar-heading">
        <div class="eyebrow">Contenido</div>
        <h1 class="page-title">Menú</h1>
        <div class="small muted">{{ $canManageStock ? 'Edita productos y marca agotados.' : 'Consulta la carta y envía comandas a cocina.' }}</div>
    </div>
    @if($canManageStock || $canEdit)
        <div class="menu-actions">
            @if($canEdit || $canManageStock)
                <details class="menu-more">
                    <summary class="btn btn-secondary">Más acciones</summary>
                    <div class="menu-more-panel">
                        @if($canEdit)
                            <a class="btn btn-secondary" href="{{ route('restaurant.products.import') }}">Importar desde texto</a>
                            <a class="btn btn-secondary" href="{{ route('restaurant.promotions') }}">Promociones</a>
                        @endif
                        @if($canManageStock)
                            <form method="post" action="{{ route('restaurant.products.reactivate') }}" onsubmit="return confirm('¿Reactivar todos los platos agotados y limpiar el stock del día?');">
                                @csrf @method('PATCH')
                                <button class="btn btn-secondary" title="Reactiva los platos agotados y deja su stock sin control">Reactivar agotados</button>
                            </form>
                        @endif
                    </div>
                </details>
            @endif
            @if($canEdit)
                <button class="btn btn-primary" type="button" onclick="document.getElementById('newProduct').showModal()">+ Nuevo</button>
            @endif
        </div>
    @endif
</header>
@if($canEdit)
<div class="menu-category-bar">
    <form method="post" action="{{ route('restaurant.categories.store') }}" class="menu-cat-form" novalidate>
        @csrf
        <input type="hidden" name="form_id" value="category">
        @php($a=$submitted==='category')
        <div class="menu-cat-group">
            <input class="input @if($a && $errors->has('name')) is-invalid @endif" name="name" value="{{ $a ? old('name') : '' }}" placeholder="Nueva categoría" required @if($a && $errors->has('name')) aria-describedby="name-error-category" @endif>
            <button class="btn btn-secondary">Crear categoría</button>
        </div>
        @includeWhen($a && $errors->has('name'), 'partials.field-error', ['field' => 'name', 'id' => 'name-error-category'])
    </form>
</div>
@endif
<nav class="tabs menu-categories" aria-label="Categorías de la carta">
    <a class="tab {{ $selectedCategoryId===null?'active':'' }}" href="{{ route('restaurant.products', array_filter(['q'=>$search])) }}"@if($selectedCategoryId===null) aria-current="page"@endif>Todas</a>
    @foreach($categories as $category)
        <a class="tab {{ (int)$selectedCategoryId===(int)$category->id?'active':'' }}" href="{{ route('restaurant.products', array_filter(['categoria'=>$category->id,'q'=>$search])) }}"@if((int)$selectedCategoryId===(int)$category->id) aria-current="page"@endif>{{ $category->name }}</a>
    @endforeach
</nav>
<form class="menu-filter-bar" method="get" action="{{ route('restaurant.products') }}" role="search">
    @if($selectedCategoryId !== null)
        <input type="hidden" name="categoria" value="{{ $selectedCategoryId }}">
    @endif
    <label class="menu-search-field">
        <span class="sr-only">Buscar en la carta</span>
        <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Buscar en la carta..." maxlength="100" autocomplete="off">
    </label>
    <button class="btn btn-secondary" type="submit">Buscar</button>
    @if($hasFilters)
        <a class="btn btn-ghost" href="{{ route('restaurant.products') }}">Limpiar búsqueda</a>
    @endif
</form>
@if($hasFilters)
    <div class="menu-filter-summary" role="status">
        <span><strong>{{ $visibleProductCount }}</strong> {{ $visibleProductCount === 1 ? 'plato' : 'platos' }} en la carta</span>
        @if($selectedCategoryId !== null && $selectedCategory)
            <span class="badge">{{ $selectedCategory->name }}</span>
        @endif
        @if($search !== '')
            <span class="small muted">Búsqueda: “{{ $search }}”</span>
        @endif
    </div>
@endif
@foreach($visibleCategories as $group)
@php($category=$group['category'])
@php($categoryProducts=$group['products'])
<div class="card" style="margin-bottom:12px">
    <div class="inline" style="justify-content:space-between">
        <h2 class="section-title">{{ $category->name }}</h2><span class="small muted">{{ $categoryProducts->count() }} {{ $categoryProducts->count() === 1 ? 'producto' : 'productos' }}</span>
    </div>
    @forelse($categoryProducts as $product)
    @php($pid='edit-'.$product->id)
    @php($a=$submitted===$pid)
    @php($rowImage=$product->image_path ? asset('storage/'.$product->image_path) : null)
    <div class="product-row" data-product-id="{{ $product->id }}" data-product-name="{{ $product->name }}" data-product-price="{{ $product->price }}" data-product-available="{{ $product->is_available && ! $product->is_sold_out ? '1' : '0' }}">
        <div class="media-frame" id="thumb-{{ $product->id }}">@if($rowImage)<img src="{{ $rowImage }}" alt="{{ $product->name }}">@endif</div>
        <div class="product-info">
            <div class="product-name">{{ $product->name }}</div>
            <div class="price">${{ number_format($product->price,0,',','.') }}</div>
            <div class="small muted">{{ $product->prep_minutes }} min aprox.@if($product->stock !== null) · Stock: {{ $product->stock }}@else · Stock sin control @endif</div>
        </div>
        <div class="product-row-actions">
        @if($canManageStock || $canEdit)
        <div style="display:grid;gap:7px">
            @if($canManageStock)
            <form method="post" action="{{ route('restaurant.products.availability',$product) }}">@csrf @method('PATCH')<button class="switch {{ $product->is_available?'':'off' }}">{{ $product->is_available?'Disponible':'Agotado' }}</button></form>
            <form method="post" action="{{ route('restaurant.products.stock',$product) }}" class="inline" style="gap:4px">@csrf @method('PATCH')<input class="input" type="number" name="stock" min="0" value="{{ $product->stock }}" placeholder="Unidades" style="width:96px"><button class="btn btn-secondary">Fijar</button></form>
            @endif
            @if($canEdit)
            <button class="btn btn-secondary" type="button" data-photo-open="photo-{{ $product->id }}" data-thumb="#thumb-{{ $product->id }}">Foto rápida</button>
            <button class="btn btn-secondary" type="button" onclick="document.getElementById('edit-{{ $product->id }}').showModal()">Editar</button>
            @endif
        </div>
        @else
        <span class="badge {{ $product->is_available?'ready':'cancelled' }}">{{ $product->is_available?'Disponible':'Agotado' }}</span>
        @endif
        @if($canCreateComanda)
        <div class="product-comanda-action">
            @if($product->is_available && ! $product->is_sold_out)
                <button class="btn btn-primary btn-sm" type="button" data-comanda-add="{{ $product->id }}" aria-label="Agregar {{ $product->name }} a la comanda">Agregar a comanda</button>
                <div class="comanda-stepper" data-comanda-stepper="{{ $product->id }}" hidden>
                    <button class="btn btn-secondary btn-sm" type="button" data-comanda-row-dec="{{ $product->id }}" aria-label="Quitar uno de {{ $product->name }}">−</button>
                    <strong data-comanda-row-qty="{{ $product->id }}">0</strong>
                    <button class="btn btn-secondary btn-sm" type="button" data-comanda-row-inc="{{ $product->id }}" aria-label="Agregar uno de {{ $product->name }}">+</button>
                </div>
            @else
                <span class="small muted">No disponible para comanda</span>
            @endif
        </div>
        @endif
        </div>
    </div>
    @if($canEdit)
    <dialog class="modal" id="edit-{{ $product->id }}" data-form-id="{{ $pid }}">
        <form class="form-grid" method="post" enctype="multipart/form-data" action="{{ route('restaurant.products.update',$product) }}" novalidate>@csrf @method('PUT')<input type="hidden" name="form_id" value="{{ $pid }}"><div class="inline" style="justify-content:space-between">
                <h3 style="margin:0">Editar producto</h3><button type="button" class="btn btn-ghost" onclick="this.closest('dialog').close()">✕</button>
            </div>
            <label><span class="label">Nombre</span><input class="input @if($a && $errors->has('name')) is-invalid @endif" name="name" value="{{ $a ? old('name',$product->name) : $product->name }}" required @if($a && $errors->has('name')) aria-describedby="name-error-{{ $product->id }}" @endif>@includeWhen($a,'partials.field-error',['field'=>'name','id'=>'name-error-'.$product->id])</label>
            <label><span class="label">Descripción</span><textarea class="textarea @if($a && $errors->has('description')) is-invalid @endif" name="description"@if($a && $errors->has('description')) aria-describedby="description-error-{{ $product->id }}" @endif>{{ $a ? old('description',$product->description) : $product->description }}</textarea>@includeWhen($a,'partials.field-error',['field'=>'description','id'=>'description-error-'.$product->id])</label>
            <div class="grid" style="grid-template-columns:1fr 1fr">
                <label><span class="label">Precio</span><input class="input @if($a && $errors->has('price')) is-invalid @endif" type="number" name="price" value="{{ $a ? old('price',$product->price) : $product->price }}" required @if($a && $errors->has('price')) aria-describedby="price-error-{{ $product->id }}" @endif>@includeWhen($a,'partials.field-error',['field'=>'price','id'=>'price-error-'.$product->id])</label>
                <label><span class="label">Tiempo aprox. (min)</span><input class="input @if($a && $errors->has('prep_minutes')) is-invalid @endif" type="number" name="prep_minutes" value="{{ $a ? old('prep_minutes',$product->prep_minutes) : $product->prep_minutes }}" required @if($a && $errors->has('prep_minutes')) aria-describedby="prep_minutes-error-{{ $product->id }}" @endif>@includeWhen($a,'partials.field-error',['field'=>'prep_minutes','id'=>'prep_minutes-error-'.$product->id])</label>
            </div>
            <div class="grid" style="grid-template-columns:1fr 1fr">
                <label><span class="label">Cantidad disponible (stock)</span><input class="input @if($a && $errors->has('stock')) is-invalid @endif" type="number" name="stock" min="0" placeholder="Sin control" value="{{ $a ? old('stock',$product->stock) : $product->stock }}" @if($a && $errors->has('stock')) aria-describedby="stock-error-{{ $product->id }}" @endif>@includeWhen($a,'partials.field-error',['field'=>'stock','id'=>'stock-error-'.$product->id])</label>
                <label><span class="label">Estado</span><select class="select @if($a && $errors->has('available')) is-invalid @endif" name="available"@if($a && $errors->has('available')) aria-describedby="available-error-{{ $product->id }}" @endif><option value="1" @selected(($a ? old('available',$product->available ? '1' : '0') : ($product->available ? '1' : '0')) === '1')>Disponible</option><option value="0" @selected(($a ? old('available',$product->available ? '1' : '0') : ($product->available ? '1' : '0')) === '0')>Agotado</option></select>@includeWhen($a,'partials.field-error',['field'=>'available','id'=>'available-error-'.$product->id])</label>
            </div>
            <label><span class="label">Categoría</span><select class="select @if($a && $errors->has('category_id')) is-invalid @endif" name="category_id"@if($a && $errors->has('category_id')) aria-describedby="category_id-error-{{ $product->id }}" @endif>@foreach($categories as $c)<option value="{{ $c->id }}" @selected(($a?old('category_id',$product->category_id):$product->category_id)===$c->id)>{{ $c->name }}</option>@endforeach</select>@includeWhen($a,'partials.field-error',['field'=>'category_id','id'=>'category_id-error-'.$product->id])</label>
            <div class="photo-field">
                <span class="label">Foto del plato</span>
                <div class="inline" style="align-items:flex-start">
                    <div class="photo-preview" id="edit-preview-{{ $product->id }}">
                        <img @if($rowImage) src="{{ $rowImage }}" @endif alt="{{ $product->name }}" @if(! $rowImage) hidden @endif data-photo-preview-img>
                    </div>
                    <button type="button" class="btn btn-secondary" data-photo-open="edit-photo-{{ $product->id }}" data-thumb="#thumb-{{ $product->id }}">Elegir foto</button>
                </div>
                @if($a && $errors->has('image'))<div class="small" style="color:#ff9aa0">{{ $errors->first('image') }}</div>@endif
                @if($a && $errors->has('image_preset'))<div class="small" style="color:#ff9aa0">{{ $errors->first('image_preset') }}</div>@endif
            </div>
            <button class="btn btn-primary">Guardar cambios</button>
            @include('restaurant.products._photo-dialog', [
                'dialogId' => 'edit-photo-'.$product->id,
                'fileInputName' => 'image',
                'presetInputName' => 'image_preset',
                'dishName' => $product->name,
                'dishCategory' => $category->name,
                'currentImageUrl' => $rowImage,
                'standalone' => false,
                'title' => 'Foto de '.$product->name,
            ])
        </form>
    </dialog>
    @include('restaurant.products._photo-dialog', [
        'dialogId' => 'photo-'.$product->id,
        'fileInputName' => 'image',
        'presetInputName' => 'image_preset',
        'dishName' => $product->name,
        'dishCategory' => $category->name,
        'currentImageUrl' => $rowImage,
        'standalone' => true,
        'action' => route('restaurant.products.photo', $product),
        'method' => 'PATCH',
        'title' => 'Foto de '.$product->name,
    ])
    @endif
    @empty <div class="empty">No hay productos en esta categoría.</div>@endforelse
</div>
@endforeach
@if($visibleCategories->isEmpty())
<div class="card">
    <div class="empty">
        <strong>{{ $hasFilters ? 'No encontramos platos con esos filtros.' : 'Aún no hay platos en la carta.' }}</strong>
        @if($hasFilters)
            <div style="margin-top:10px"><a class="btn btn-secondary" href="{{ route('restaurant.products') }}">Ver toda la carta</a></div>
        @endif
    </div>
</div>
@endif
@if($canEdit)
@php($a=$submitted==='newProduct')
<dialog class="modal" id="newProduct" data-form-id="newProduct">
    <form class="form-grid" method="post" enctype="multipart/form-data" action="{{ route('restaurant.products.store') }}" novalidate>@csrf<input type="hidden" name="form_id" value="newProduct"><div class="inline" style="justify-content:space-between">
            <h3 style="margin:0">Nuevo producto</h3><button type="button" class="btn btn-ghost" onclick="newProduct.close()">✕</button>
        </div>
        <label><span class="label">Nombre</span><input class="input @if($a && $errors->has('name')) is-invalid @endif" name="name" value="{{ $a ? old('name') : '' }}" required @if($a && $errors->has('name')) aria-describedby="name-error-new" @endif>@includeWhen($a,'partials.field-error',['field'=>'name','id'=>'name-error-new'])</label>
        <label><span class="label">Descripción</span><textarea class="textarea @if($a && $errors->has('description')) is-invalid @endif" name="description"@if($a && $errors->has('description')) aria-describedby="description-error-new" @endif>{{ $a ? old('description') : '' }}</textarea>@includeWhen($a,'partials.field-error',['field'=>'description','id'=>'description-error-new'])</label>
        <div class="grid" style="grid-template-columns:1fr 1fr">
            <label><span class="label">Precio</span><input class="input @if($a && $errors->has('price')) is-invalid @endif" type="number" name="price" value="{{ $a ? old('price') : '' }}" min="0" required @if($a && $errors->has('price')) aria-describedby="price-error-new" @endif>@includeWhen($a,'partials.field-error',['field'=>'price','id'=>'price-error-new'])</label>
            <label><span class="label">Tiempo aprox. (min)</span><input class="input @if($a && $errors->has('prep_minutes')) is-invalid @endif" type="number" name="prep_minutes" value="{{ $a ? old('prep_minutes','15') : '15' }}" min="1" required @if($a && $errors->has('prep_minutes')) aria-describedby="prep_minutes-error-new" @endif>@includeWhen($a,'partials.field-error',['field'=>'prep_minutes','id'=>'prep_minutes-error-new'])</label>
        </div>
        <div class="grid" style="grid-template-columns:1fr 1fr">
            <label><span class="label">Cantidad disponible (stock)</span><input class="input @if($a && $errors->has('stock')) is-invalid @endif" type="number" name="stock" min="0" placeholder="Sin control" value="{{ $a ? old('stock') : '' }}" @if($a && $errors->has('stock')) aria-describedby="stock-error-new" @endif>@includeWhen($a,'partials.field-error',['field'=>'stock','id'=>'stock-error-new'])</label>
            <label><span class="label">Estado</span><select class="select @if($a && $errors->has('available')) is-invalid @endif" name="available"@if($a && $errors->has('available')) aria-describedby="available-error-new" @endif><option value="1" @selected(($a ? old('available','1') : '1') === '1')>Disponible</option><option value="0" @selected(($a ? old('available','1') : '1') === '0')>Agotado</option></select>@includeWhen($a,'partials.field-error',['field'=>'available','id'=>'available-error-new'])</label>
        </div>
        <label><span class="label">Categoría</span><select class="select @if($a && $errors->has('category_id')) is-invalid @endif" name="category_id"@if($a && $errors->has('category_id')) aria-describedby="category_id-error-new" @endif><option value="">Sin categoría</option>@foreach($categories as $c)<option value="{{ $c->id }}" @selected($a ? old('category_id')===$c->id : false)>{{ $c->name }}</option>@endforeach</select>@includeWhen($a,'partials.field-error',['field'=>'category_id','id'=>'category_id-error-new'])</label>
        <div class="photo-field">
            <span class="label">Foto del plato</span>
            <div class="inline" style="align-items:flex-start">
                <div class="photo-preview" id="new-preview"><img alt="Foto del plato" hidden data-photo-preview-img></div>
                <button type="button" class="btn btn-secondary" data-photo-open="new-photo" data-thumb="#new-preview">Elegir foto</button>
            </div>
            @if($a && $errors->has('image'))<div class="small" style="color:#ff9aa0">{{ $errors->first('image') }}</div>@endif
            @if($a && $errors->has('image_preset'))<div class="small" style="color:#ff9aa0">{{ $errors->first('image_preset') }}</div>@endif
        </div>
        <button class="btn btn-primary">Crear producto</button>
        @include('restaurant.products._photo-dialog', [
            'dialogId' => 'new-photo',
            'fileInputName' => 'image',
            'presetInputName' => 'image_preset',
            'dishName' => $a ? (string) old('name') : '',
            'dishCategory' => '',
            'currentImageUrl' => null,
            'standalone' => false,
            'title' => 'Foto del nuevo plato',
        ])
    </form>
</dialog>
@endif
@if($canCreateComanda)
<section class="comanda-bar" data-comanda-bar hidden aria-live="polite">
    <div class="comanda-bar-summary">
        <strong data-comanda-count>0 platos</strong>
        <span class="small muted" data-comanda-total @if(! $canViewMoney) hidden @endif></span>
    </div>
    <div class="comanda-bar-controls">
        <label class="comanda-bar-table">
            <span class="sr-only">Mesa de la comanda</span>
            <select class="select" data-comanda-bar-table aria-label="Mesa de la comanda">
                <option value="">Elegir mesa</option>
                @foreach($tables as $table)
                    <option value="{{ $table->id }}">{{ $table->name }}@if($table->code) · {{ $table->code }}@endif</option>
                @endforeach
            </select>
        </label>
        <div class="inline comanda-bar-actions">
            <button class="btn btn-ghost btn-sm" type="button" data-comanda-clear>Vaciar</button>
            <button class="btn btn-secondary" type="button" data-comanda-open>Revisar</button>
            <button class="btn btn-primary" type="button" data-comanda-bar-submit>Enviar comanda</button>
        </div>
    </div>
</section>
<dialog class="modal comanda-dialog" id="comandaDialog" data-comanda-dialog data-comanda-url="{{ route('restaurant.comanda.store') }}" data-can-view-money="{{ $canViewMoney ? '1' : '0' }}" aria-labelledby="comanda-title">
    <form class="form-grid" data-comanda-form novalidate>
        <div class="inline" style="justify-content:space-between">
            <div>
                <div class="eyebrow">Staff</div>
                <h2 class="section-title" id="comanda-title" style="margin:0">Nueva comanda</h2>
            </div>
            <button class="btn btn-ghost" type="button" data-comanda-close aria-label="Cerrar comanda">×</button>
        </div>
        <label>
            <span class="label">Mesa</span>
            <select class="select" name="restaurant_table_id" data-comanda-table required>
                <option value="">Selecciona una mesa</option>
                @foreach($tables as $table)
                    <option value="{{ $table->id }}">{{ $table->name }}@if($table->code) · {{ $table->code }}@endif</option>
                @endforeach
            </select>
        </label>
        <label>
            <span class="label">Alias de quien pide (opcional)</span>
            <input class="input" name="diner_alias" maxlength="80" placeholder="Ej. Juan, Mesa 12">
        </label>
        <div>
            <span class="label">Platos</span>
            <div class="comanda-lines" data-comanda-lines></div>
            <p class="small muted" data-comanda-empty>Agrega platos desde la carta.</p>
        </div>
        <label>
            <span class="label">Nota general (opcional)</span>
            <textarea class="textarea" name="notes" maxlength="500" rows="2" placeholder="Ej. Sin cebolla, entregar juntos"></textarea>
        </label>
        <div class="errors" data-comanda-error role="alert" hidden></div>
        <div class="inline" style="justify-content:space-between">
            <span class="small muted" data-comanda-summary></span>
            <div class="inline">
                <button class="btn btn-secondary" type="button" data-comanda-clear>Vaciar</button>
                <button class="btn btn-primary" type="submit" data-comanda-submit>Enviar comanda</button>
            </div>
        </div>
        <input type="hidden" name="idempotency_key" value="">
    </form>
</dialog>
@endif
@endsection
@push('scripts')
<script src="{{ asset('js/quick-photo.js') }}?v={{ @filemtime(public_path('js/quick-photo.js')) ?: '1' }}"></script>
@if($canCreateComanda)
<script src="{{ asset('js/menu-comanda.js') }}?v={{ @filemtime(public_path('js/menu-comanda.js')) ?: '1' }}"></script>
@endif
@if($canEdit && $submitted)
<script>
(() => {
    const submitted = @json($submitted);
    const dialog = document.querySelector('dialog[data-form-id="'+CSS.escape(submitted)+'"]');
    if (dialog && typeof dialog.showModal === 'function') dialog.showModal();
})();
</script>
@endif
@endpush
