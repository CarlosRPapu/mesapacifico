@extends('layouts.app')
@section('title','Importar carta')
@section('content')
<div class="topbar">
    <div>
        <div class="eyebrow">Contenido</div>
        <h1 class="page-title">Importar carta desde texto</h1>
        <div class="small muted">Pega el texto de tu carta. Detectamos los platos automáticamente y te dejamos revisarlos y ajustarlos antes de guardarlos.</div>
    </div>
    <div class="inline">
        <a class="btn btn-secondary" href="{{ route('restaurant.products') }}">Volver al menú</a>
    </div>
</div>

<div class="card" style="margin-bottom:16px">
    <form method="post" action="{{ route('restaurant.products.import.preview') }}" class="form-grid" novalidate>
        @csrf
        <label>
            <span class="label">Texto de la carta</span>
            <textarea class="textarea @error('menu_text') is-invalid @enderror" name="menu_text" rows="10" required placeholder="Entradas&#10;Empanada de carne $5.000&#10;Patacones - 8.000&#10;&#10;Bebidas&#10;Limonada natural: 6.000">{{ $menuText }}</textarea>
        </label>
        @error('menu_text')
            <div class="small" style="color:#ff9aa0">{{ $message }}</div>
        @enderror
        <div class="small muted">
            Acepta líneas como "Arroz marinero $28.000", "Encocado de camarón - 25000" o "Limonada natural: 6.000".
            Escribe encabezados (ej. "Entradas", "Bebidas") para agrupar los platos por categoría.
        </div>
        <div>
            <button class="btn btn-primary" type="submit">Analizar texto</button>
        </div>
    </form>
</div>

@if(count($rows) > 0)
    <section>
        <div class="inline" style="justify-content:space-between;align-items:center;margin-bottom:8px">
            <h2 class="section-title" style="margin:0">Platos detectados ({{ count($rows) }})</h2>
            <label class="small inline" style="gap:6px">
                <input type="checkbox" data-import-toggle-all checked> Seleccionar todos
            </label>
        </div>
        <form method="post" action="{{ route('restaurant.products.import.store') }}" enctype="multipart/form-data">
            @csrf
            <div class="card">
                <div class="table-scroll">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th style="width:52px">Incluir</th>
                                <th style="width:104px">Foto</th>
                                <th style="min-width:150px">Categoría</th>
                                <th style="min-width:190px">Nombre</th>
                                <th style="min-width:230px">Descripción</th>
                                <th style="min-width:130px">Precio</th>
                                <th style="width:70px">Prep.</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($rows as $index => $row)
                                <tr>
                                    <td>
                                        <input type="checkbox" name="items[{{ $index }}][selected]" value="1" data-import-row @checked($row['selected'])>
                                        <input type="hidden" name="items[{{ $index }}][prep_minutes]" value="{{ $row['prep_minutes'] }}">
                                    </td>
                                    <td>
                                        <div class="photo-cell">
                                            <div class="media-frame photo-thumb" id="import-thumb-{{ $index }}">
                                                <img alt="Foto de {{ $row['name'] }}" hidden>
                                            </div>
                                            <button type="button" class="btn btn-secondary btn-sm"
                                                data-photo-open="import-photo-{{ $index }}"
                                                data-thumb="#import-thumb-{{ $index }}">Elegir foto</button>
                                        </div>
                                    </td>
                                    <td><input class="input" name="items[{{ $index }}][category]" value="{{ $row['category'] }}" placeholder="Sin categoría"></td>
                                    <td><input class="input" name="items[{{ $index }}][name]" value="{{ $row['name'] }}"></td>
                                    <td><input class="input" name="items[{{ $index }}][description]" value="{{ $row['description'] }}" placeholder="Opcional"></td>
                                    <td><input class="input" type="number" min="0" step="0.01" name="items[{{ $index }}][price]" value="{{ $row['price'] }}"></td>
                                    <td class="small muted">{{ $row['prep_minutes'] }} min</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @foreach($rows as $index => $row)
                    @include('restaurant.products._photo-dialog', [
                        'dialogId' => 'import-photo-'.$index,
                        'fileInputName' => 'items['.$index.'][image]',
                        'presetInputName' => 'items['.$index.'][image_preset]',
                        'dishName' => $row['name'],
                        'dishCategory' => $row['category'],
                        'currentImageUrl' => null,
                        'standalone' => false,
                        'title' => 'Foto de '.$row['name'],
                    ])
                @endforeach
                <div class="inline" style="margin-top:14px;justify-content:space-between">
                    <span class="small muted">Solo se guardarán los platos con la casilla marcada. Las categorías nuevas se crean automáticamente.</span>
                    <button class="btn btn-primary" type="submit">Importar seleccionados</button>
                </div>
            </div>
        </form>
    </section>
@endif
@endsection
@push('scripts')
<script src="{{ asset('js/quick-photo.js') }}?v={{ @filemtime(public_path('js/quick-photo.js')) ?: '1' }}"></script>
<script>
(() => {
    const toggle = document.querySelector('[data-import-toggle-all]');
    const rows = document.querySelectorAll('[data-import-row]');

    if (toggle && rows.length) {
        toggle.addEventListener('change', () => {
            rows.forEach(row => { row.checked = toggle.checked; });
        });
    }
})();
</script>
@endpush
