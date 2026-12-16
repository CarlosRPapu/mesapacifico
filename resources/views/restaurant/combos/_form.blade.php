@php($items = $combo?->items ?? collect())
@php($prefix = $combo ? 'combo-'.$combo->id : 'new')
<div class="field-block">
    <label for="{{ $prefix }}-name">Nombre del combo</label>
    <input id="{{ $prefix }}-name" name="name" type="text" maxlength="120" required value="{{ old('name', $combo?->name) }}" placeholder="Ej. Combo familiar">
</div>
<div class="field-block">
    <label for="{{ $prefix }}-price">Precio final del combo (COP)</label>
    <input id="{{ $prefix }}-price" name="price" type="number" min="0" step="0.01" required value="{{ old('price', $combo?->price) }}" placeholder="Ej. 45000" data-combo-price>
    <div class="small muted">Ajusta el precio final. El descuento y el ahorro se recalculan automáticamente.</div>
</div>
<div class="field-block" data-combo-pricing style="padding:10px;border:1px dashed rgba(0,0,0,.15);border-radius:8px">
    <div class="small">Suma regular de los productos: <strong data-combo-regular>$0</strong></div>
    <div class="small">Descuento aplicado: <strong data-combo-discount>$0</strong> (<span data-combo-percent>0%</span>)</div>
    <div class="small" style="color:#3bb273">Ahorro del cliente: <strong data-combo-savings>$0</strong></div>
</div>
<div class="field-block">
    <label for="{{ $prefix }}-description">Descripción</label>
    <textarea id="{{ $prefix }}-description" name="description" maxlength="1000" placeholder="Describe el combo">{{ old('description', $combo?->description) }}</textarea>
</div>
<div class="field-block">
    <label for="{{ $prefix }}-image">Imagen (opcional)</label>
    <input id="{{ $prefix }}-image" name="image" type="file" accept="image/*">
</div>
<div class="inline">
    <div class="field-block">
        <label for="{{ $prefix }}-starts">Vigencia desde (opcional)</label>
        <input id="{{ $prefix }}-starts" name="starts_on" type="date" value="{{ old('starts_on', $combo?->starts_on?->format('Y-m-d')) }}">
    </div>
    <div class="field-block">
        <label for="{{ $prefix }}-ends">Vigencia hasta (opcional)</label>
        <input id="{{ $prefix }}-ends" name="ends_on" type="date" value="{{ old('ends_on', $combo?->ends_on?->format('Y-m-d')) }}">
    </div>
</div>

<fieldset class="field-block">
    <legend>Productos del combo</legend>
    <div data-combo-items data-next="{{ max(1, $items->count()) }}">
        @forelse($items as $index => $item)
            <div class="inline" data-combo-row style="margin-bottom:8px;align-items:flex-end">
                <div class="field-block" style="flex:2">
                    <label>Producto</label>
                    <select name="items[{{ $index }}][product_id]" required data-combo-select>
                        <option value="">Selecciona un producto</option>
                        @foreach($products as $product)
                            <option value="{{ $product->id }}" data-price="{{ (float) $product->price }}" @selected((int) old("items.$index.product_id", $item->product_id) === (int) $product->id)>
                                {{ $product->name }}{{ $product->isOrderable() ? '' : ' (no disponible)' }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="field-block" style="flex:1">
                    <label>Cantidad</label>
                    <input name="items[{{ $index }}][quantity]" type="number" min="1" max="20" value="{{ old("items.$index.quantity", $item->quantity) }}" required data-combo-qty>
                </div>
                <button class="btn btn-ghost" type="button" data-combo-remove>Quitar</button>
            </div>
        @empty
            <div class="inline" data-combo-row style="margin-bottom:8px;align-items:flex-end">
                <div class="field-block" style="flex:2">
                    <label>Producto</label>
                    <select name="items[0][product_id]" required data-combo-select>
                        <option value="">Selecciona un producto</option>
                        @foreach($products as $product)
                            <option value="{{ $product->id }}" data-price="{{ (float) $product->price }}">{{ $product->name }}{{ $product->isOrderable() ? '' : ' (no disponible)' }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field-block" style="flex:1">
                    <label>Cantidad</label>
                    <input name="items[0][quantity]" type="number" min="1" max="20" value="1" required data-combo-qty>
                </div>
                <button class="btn btn-ghost" type="button" data-combo-remove>Quitar</button>
            </div>
        @endforelse
    </div>
    <button class="btn btn-secondary" type="button" data-combo-add>+ Agregar producto</button>
    <template data-combo-template>
        <div class="inline" data-combo-row style="margin-bottom:8px;align-items:flex-end">
            <div class="field-block" style="flex:2">
                <label>Producto</label>
                <select name="items[__INDEX__][product_id]" required data-combo-select>
                    <option value="">Selecciona un producto</option>
                    @foreach($products as $product)
                        <option value="{{ $product->id }}" data-price="{{ (float) $product->price }}">{{ $product->name }}{{ $product->isOrderable() ? '' : ' (no disponible)' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field-block" style="flex:1">
                <label>Cantidad</label>
                <input name="items[__INDEX__][quantity]" type="number" min="1" max="20" value="1" required data-combo-qty>
            </div>
            <button class="btn btn-ghost" type="button" data-combo-remove>Quitar</button>
        </div>
    </template>
</fieldset>
