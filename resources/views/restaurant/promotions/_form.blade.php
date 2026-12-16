@php($prefix=$prefix ?? 'new')
@php($selectedDays=old('days_of_week',$promotion?->days_of_week ?? []))
@php($selectedDays=is_array($selectedDays)?array_map('intval',$selectedDays):[])
@php($scope=old('scope',$promotion?->scope ?? 'all'))
@php($discountType=old('discount_type',$promotion?->discount_type ?? 'percentage'))
@php($isActive=old('active',$promotion?->active ?? true))
<div class="form-grid">
    <label><span class="label">Nombre o etiqueta visible</span><input class="input" name="name" maxlength="120" value="{{ old('name',$promotion?->name) }}" placeholder="Ej. 2x1 en pargo" required></label>
    <div class="grid" style="grid-template-columns:1fr 1fr">
        <label><span class="label">Tipo de descuento</span><select class="select" name="discount_type" data-promo-type><option value="percentage" @selected($discountType==='percentage')>Porcentaje</option><option value="fixed" @selected($discountType==='fixed')>Valor fijo</option></select></label>
        <label><span class="label">Valor</span><input class="input" type="number" name="discount_value" min="0.01" step="0.01" value="{{ old('discount_value',$promotion?->discount_value) }}" required></label>
    </div>
    <div class="grid" style="grid-template-columns:1fr 1fr">
        <label><span class="label">Alcance</span><select class="select" name="scope" data-promo-scope><option value="all" @selected($scope==='all')>Todo el menú</option><option value="category" @selected($scope==='category')>Una categoría</option><option value="product" @selected($scope==='product')>Un producto</option></select></label>
        <label><span class="label">Cantidad mínima</span><input class="input" type="number" name="min_quantity" min="1" max="99" value="{{ old('min_quantity',$promotion?->min_quantity ?? 1) }}" required></label>
    </div>
    <label data-promo-category><span class="label">Categoría</span><select class="select" name="category_id"><option value="">Selecciona una categoría</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected((string)old('category_id',$promotion?->category_id)===(string)$category->id)>{{ $category->name }}</option>@endforeach</select></label>
    <label data-promo-product><span class="label">Producto</span><select class="select" name="product_id"><option value="">Selecciona un producto</option>@foreach($products as $product)<option value="{{ $product->id }}" @selected((string)old('product_id',$promotion?->product_id)===(string)$product->id)>{{ $product->name }}</option>@endforeach</select></label>
    <div class="grid" style="grid-template-columns:1fr 1fr">
        <label><span class="label">Desde (opcional)</span><input class="input" type="date" name="starts_on" value="{{ old('starts_on',$promotion?->starts_on?->format('Y-m-d')) }}"></label>
        <label><span class="label">Hasta (opcional)</span><input class="input" type="date" name="ends_on" value="{{ old('ends_on',$promotion?->ends_on?->format('Y-m-d')) }}"></label>
    </div>
    <div>
        <span class="label">Días de vigencia</span>
        <div class="inline" style="flex-wrap:wrap;gap:8px">
            @foreach([1=>'Lun',2=>'Mar',3=>'Mié',4=>'Jue',5=>'Vie',6=>'Sáb',7=>'Dom'] as $day=>$label)
                <label class="small"><input type="checkbox" name="days_of_week[]" value="{{ $day }}" @checked(in_array($day,$selectedDays,true))> {{ $label }}</label>
            @endforeach
        </div>
        <small class="muted">Sin días seleccionados: todos los días.</small>
    </div>
    <div class="grid" style="grid-template-columns:1fr 1fr">
        <label><span class="label">Hora desde (opcional)</span><input class="input" type="time" name="starts_time" value="{{ old('starts_time',$promotion?->starts_time ? substr($promotion->starts_time,0,5) : '') }}"></label>
        <label><span class="label">Hora hasta (opcional)</span><input class="input" type="time" name="ends_time" value="{{ old('ends_time',$promotion?->ends_time ? substr($promotion->ends_time,0,5) : '') }}"></label>
    </div>
    <label><span class="label">Estado</span><span class="inline" style="gap:8px"><input type="hidden" name="active" value="0"><input type="checkbox" name="active" value="1" @checked((bool)$isActive)> Activa</span></label>
</div>
