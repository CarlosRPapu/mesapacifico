<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\Combo;
use App\Models\Product;
use App\Models\Restaurant;
use App\Services\AI\ComboAiSuggestionService;
use App\Services\ImageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ComboController extends Controller
{
    public function index(Request $request)
    {
        $restaurant = $this->restaurant($request);

        return view('restaurant.combos.index', [
            'r' => $restaurant,
            'combos' => $restaurant->combos()->with(['items.product', 'restaurant'])->get(),
            'products' => $restaurant->products()->orderBy('name')->get(),
        ]);
    }

    public function suggest(Request $request, ComboAiSuggestionService $suggestions)
    {
        $restaurant = $this->restaurant($request);
        $proposals = $suggestions->suggest($restaurant);

        return back()->with('combo_suggestions', $proposals);
    }

    public function store(Request $request, ImageService $images)
    {
        $restaurant = $this->restaurant($request);
        $data = $this->validatedData($request, $restaurant);

        $combo = DB::transaction(function () use ($data, $restaurant, $request, $images): Combo {
            $attributes = $data['combo'];

            if ($request->hasFile('image')) {
                $attributes['image_path'] = $images->store($request->file('image'), 'combos/'.$restaurant->id);
            }

            $combo = $restaurant->combos()->create($attributes);
            $this->syncItems($combo, $data['items']);

            return $combo;
        });

        return back()->with('ok', $combo->is_active
            ? 'Combo '.$combo->name.' publicado en la carta.'
            : 'Combo '.$combo->name.' guardado como borrador. Actívalo para mostrarlo en la carta.');
    }

    public function update(Request $request, Combo $combo, ImageService $images)
    {
        $restaurant = $this->restaurant($request);
        $this->ensureOwnership($combo, $restaurant);
        $data = $this->validatedData($request, $restaurant, $combo);

        DB::transaction(function () use ($data, $combo, $request, $images): void {
            $attributes = $data['combo'];

            if ($request->hasFile('image')) {
                $attributes['image_path'] = $images->store($request->file('image'), 'combos/'.$combo->restaurant_id);
            }

            $combo->update($attributes);
            $this->syncItems($combo, $data['items']);
        });

        return back()->with('ok', $combo->fresh()->is_active
            ? 'Combo actualizado y publicado en la carta.'
            : 'Combo actualizado y guardado como borrador.');
    }

    public function toggle(Request $request, Combo $combo)
    {
        $restaurant = $this->restaurant($request);
        $this->ensureOwnership($combo, $restaurant);

        $combo->update(['is_active' => ! (bool) $combo->is_active]);

        return back()->with('ok', $combo->is_active
            ? 'Combo aprobado y visible en la carta.'
            : 'Combo oculto de la carta (guardado como borrador).');
    }

    public function destroy(Request $request, Combo $combo)
    {
        $restaurant = $this->restaurant($request);
        $this->ensureOwnership($combo, $restaurant);

        $combo->delete();

        return back()->with('ok', 'Combo eliminado.');
    }

    private function restaurant(Request $request): Restaurant
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant, 404);

        return $restaurant;
    }

    private function ensureOwnership(Combo $combo, Restaurant $restaurant): void
    {
        abort_unless((int) $combo->restaurant_id === (int) $restaurant->id, 403);
    }

    /**
     * @return array{combo: array<string, mixed>, items: array<int, array{product_id: int, quantity: int}>}
     */
    private function validatedData(Request $request, Restaurant $restaurant, ?Combo $combo = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price' => ['required', 'numeric', 'min:0'],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'is_active' => ['nullable', 'boolean'],
            'image' => ['nullable', 'file', 'max:15360', 'mimetypes:'.ImageService::ACCEPTED_MIMES],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
        ], [
            'name.required' => 'El nombre del combo es obligatorio. Escríbelo para continuar.',
            'name.max' => 'El nombre del combo es demasiado largo. Máximo 120 caracteres.',
            'description.max' => 'La descripción es demasiado larga. Máximo 1000 caracteres.',
            'price.required' => 'El precio del combo es obligatorio.',
            'price.numeric' => 'El precio del combo debe ser un número. Escribe solo cifras (ej. 25000).',
            'price.min' => 'El precio del combo no puede ser negativo.',
            'starts_on.date' => 'La fecha de inicio del combo no es válida.',
            'ends_on.date' => 'La fecha de fin del combo no es válida.',
            'ends_on.after_or_equal' => 'La fecha de fin debe ser igual o posterior a la fecha de inicio.',
            'is_active.boolean' => 'El estado del combo no es válido.',
            'image.file' => 'La imagen del combo debe ser un archivo válido.',
            'image.max' => 'La imagen del combo es demasiado grande. Usa una de máximo 15 MB.',
            'image.mimetypes' => 'El formato de imagen no es compatible. Usa JPG, PNG, WEBP, GIF, AVIF, HEIC/HEIF, BMP o TIFF.',
            'items.required' => 'Agrega al menos un producto al combo.',
            'items.array' => 'Los productos del combo no son válidos.',
            'items.min' => 'Agrega al menos un producto al combo.',
            'items.*.product_id.required' => 'Selecciona un producto para cada línea del combo.',
            'items.*.product_id.integer' => 'Uno de los productos del combo no es válido.',
            'items.*.product_id.distinct' => 'No puedes repetir el mismo producto en el combo.',
            'items.*.quantity.required' => 'Indica la cantidad de cada producto.',
            'items.*.quantity.integer' => 'La cantidad debe ser un número entero.',
            'items.*.quantity.min' => 'La cantidad mínima por producto es 1.',
            'items.*.quantity.max' => 'La cantidad máxima por producto es 20.',
        ], [
            'name' => 'nombre',
            'description' => 'descripción',
            'price' => 'precio',
            'starts_on' => 'fecha de inicio',
            'ends_on' => 'fecha de fin',
            'is_active' => 'estado',
            'image' => 'imagen',
            'items' => 'productos del combo',
        ]);

        $productIds = collect($data['items'])
            ->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $products = Product::query()
            ->where('restaurant_id', $restaurant->id)
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        if ($products->count() !== $productIds->count()) {
            throw ValidationException::withMessages([
                'items' => 'Uno de los productos seleccionados no pertenece a este restaurante.',
            ]);
        }

        foreach ($products as $product) {
            if (! $product->isOrderable()) {
                throw ValidationException::withMessages([
                    'items' => "El producto '{$product->name}' no está disponible. Actívalo antes de agregarlo al combo.",
                ]);
            }
        }

        $items = [];

        foreach ($data['items'] as $row) {
            $items[] = [
                'product_id' => (int) $row['product_id'],
                'quantity' => max(1, (int) $row['quantity']),
            ];
        }

        return [
            'combo' => [
                'name' => trim((string) $data['name']),
                'description' => isset($data['description']) && trim((string) $data['description']) !== ''
                    ? trim((string) $data['description'])
                    : null,
                'price' => (float) $data['price'],
                'starts_on' => ($data['starts_on'] ?? null) ?: null,
                'ends_on' => ($data['ends_on'] ?? null) ?: null,
                'is_active' => $request->has('is_active')
                    ? $request->boolean('is_active')
                    : (bool) ($combo?->is_active ?? false),
            ],
            'items' => $items,
        ];
    }

    /**
     * @param  array<int, array{product_id: int, quantity: int}>  $items
     */
    private function syncItems(Combo $combo, array $items): void
    {
        $combo->items()->delete();

        foreach ($items as $item) {
            $combo->items()->create([
                'product_id' => (int) $item['product_id'],
                'quantity' => max(1, (int) $item['quantity']),
            ]);
        }
    }
}
