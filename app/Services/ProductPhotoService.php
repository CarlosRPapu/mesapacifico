<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Resuelve la foto de un plato a partir de dos fuentes posibles: una subida
 * directa (image) o un preset elegido con "Foto rápida" (image_preset).
 *
 * Siempre deja el archivo en la carpeta propia del restaurante, por lo que
 * cada plato conserva su propia copia independiente.
 */
class ProductPhotoService
{
    public function __construct(
        private readonly ImageService $images,
        private readonly PhotoPresetService $presets,
    ) {
    }

    public function store(?UploadedFile $file, ?string $presetKey, int $restaurantId): ?string
    {
        $folder = 'products/'.$restaurantId;

        if ($file instanceof UploadedFile) {
            return $this->images->store($file, $folder);
        }

        $key = trim((string) $presetKey);

        if ($key === '') {
            return null;
        }

        $absolute = $this->presets->resolve($key);

        if ($absolute === null) {
            throw ValidationException::withMessages([
                'image_preset' => 'La foto elegida ya no está disponible. Elige otra o sube una imagen propia.',
            ]);
        }

        return $this->images->storeFromPreset($absolute, $folder);
    }

    /**
     * Elimina una imagen previa solo si pertenece a la carpeta de productos.
     */
    public function delete(?string $path): void
    {
        if ($path === null || $path === '' || ! str_starts_with($path, 'products/')) {
            return;
        }

        Storage::disk('public')->delete($path);
    }
}
