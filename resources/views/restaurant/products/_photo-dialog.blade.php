@php
    $standalone = $standalone ?? false;
    $method = $method ?? 'PATCH';
    $title = $title ?? 'Foto rápida';
    $dishName = $dishName ?? '';
    $dishCategory = $dishCategory ?? '';
    $fileInputName = $fileInputName ?? 'image';
    $presetInputName = $presetInputName ?? 'image_preset';
    $currentImageUrl = $currentImageUrl ?? null;
    $action = $action ?? null;
@endphp
<dialog class="modal photo-dialog" id="{{ $dialogId }}" data-photo-dialog
    data-suggest-url="{{ route('restaurant.products.photos') }}"
    data-dish-name="{{ $dishName }}"
    data-dish-category="{{ $dishCategory }}"
    @if($standalone) data-auto-submit="1" @endif>
    @if($standalone)
        <form method="post" action="{{ $action }}" enctype="multipart/form-data" data-photo-form>
            @csrf
            @method($method)
    @endif
        <div class="inline" style="justify-content:space-between;align-items:flex-start;gap:10px">
            <div>
                <div class="eyebrow">Foto rápida</div>
                <h3 style="margin:2px 0 0">{{ $title }}</h3>
            </div>
            <button type="button" class="btn btn-ghost" data-photo-close aria-label="Cerrar">✕</button>
        </div>

        <p class="small muted" style="margin:8px 0">
            Te mostramos primero fotos parecidas a
            <strong>{{ $dishName !== '' ? $dishName : 'este plato' }}</strong>.
            Elige una en 1 clic o sube la tuya.
        </p>

        <div class="photo-preview" data-photo-preview @if(! $currentImageUrl) hidden @endif>
            <img @if($currentImageUrl) src="{{ $currentImageUrl }}" @endif alt="Foto actual" data-photo-preview-img>
        </div>

        <input type="hidden" name="{{ $presetInputName }}" value="" data-photo-preset>

        <div class="photo-grid" data-photo-grid aria-live="polite">
            <div class="small muted">Cargando fotos sugeridas…</div>
        </div>

        <div class="photo-upload">
            <label class="btn btn-secondary" style="cursor:pointer">
                <span>Subir foto propia</span>
                <input type="file" name="{{ $fileInputName }}" accept="image/*,.heic,.heif,.avif,.tiff,.bmp" data-photo-file hidden>
            </label>
            <span class="small muted" data-photo-filename></span>
        </div>
        <div class="small muted" style="margin-top:6px">
            Formatos: JPG, PNG, WEBP, GIF, AVIF, HEIC/HEIF, BMP o TIFF · máximo 15 MB.
            La foto se ajusta a 4:3 para que todas se vean iguales.
        </div>

        <div class="photo-actions">
            <button type="button" class="btn btn-ghost" data-photo-clear>Quitar selección</button>
            @if($standalone)
                <button type="submit" class="btn btn-primary">Guardar foto</button>
            @endif
        </div>
    @if($standalone)
        </form>
    @endif
</dialog>
