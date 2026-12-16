<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Restaurant;
use App\Services\ImageService;
use App\Services\PhotoPresetService;
use App\Services\ProductPhotoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * "Foto rápida": catálogo de presets y asignación inmediata de fotos a un
 * producto. Solo el dueño administra la carta, por eso las rutas usan role:owner.
 */
class MenuPhotoController extends Controller
{
    public function presets(Request $request, PhotoPresetService $presets): JsonResponse
    {
        $this->restaurant($request);

        $name = trim((string) $request->query('name', ''));
        $category = trim((string) $request->query('category', ''));
        $limit = (int) $request->query('limit', 8);

        $items = array_map(static fn (array $preset): array => [
            'key' => $preset['key'],
            'name' => $preset['name'],
            'category' => $preset['category'],
            'category_label' => $preset['category_label'],
            'url' => $preset['url'],
            'score' => $preset['score'] ?? 0,
        ], $presets->suggestions($name, $category, $limit));

        return response()->json([
            'data' => $items,
            'meta' => [
                'total' => count($items),
                'category' => $presets->categoryFolder($category),
            ],
        ]);
    }

    public function update(Request $request, Product $product, ProductPhotoService $photos): RedirectResponse
    {
        $restaurant = $this->restaurant($request);

        abort_unless((int) $product->restaurant_id === (int) $restaurant->id, 403);

        $data = $request->validate([
            'image' => ['nullable', 'file', 'max:15360', 'mimetypes:'.ImageService::ACCEPTED_MIMES],
            'image_preset' => ['nullable', 'string', 'max:200'],
        ], [
            'image.file' => 'La imagen debe ser un archivo válido. Selecciona un archivo de imagen.',
            'image.max' => 'La imagen es demasiado grande. Usa una de máximo 15 MB.',
            'image.mimetypes' => 'El formato de imagen no es compatible. Usa JPG, PNG, WEBP, GIF, AVIF, HEIC/HEIF, BMP o TIFF.',
        ], [
            'image' => 'imagen',
            'image_preset' => 'foto elegida',
        ]);

        $path = $photos->store($request->file('image'), $data['image_preset'] ?? null, (int) $restaurant->id);

        if ($path === null) {
            throw ValidationException::withMessages([
                'image' => 'Elige una foto de la galería o sube una imagen propia.',
            ]);
        }

        $previous = $product->image_path;
        $product->update(['image_path' => $path]);

        if ($previous !== $path) {
            $photos->delete($previous);
        }

        return back()->with('ok', 'Foto del plato actualizada.');
    }

    private function restaurant(Request $request): Restaurant
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant, 404);

        return $restaurant;
    }
}
