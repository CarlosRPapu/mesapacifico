<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\Restaurant;
use App\Services\AI\MenuImportService;
use App\Services\ImageService;
use App\Services\ProductPhotoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Importador de carta desde texto. Solo el dueño puede usarlo (la protección
 * por rol vive en las rutas). El flujo es siempre "vista previa -> revisión ->
 * importar": nunca se guarda nada sin que el dueño lo confirme.
 */
class MenuImportController extends Controller
{
    public function create(Request $request): View
    {
        $restaurant = $this->restaurant($request);

        return view('restaurant.menu.import', [
            'r' => $restaurant,
            'rows' => $this->previewRows(),
            'menuText' => (string) old('menu_text', session('menu_import_text', '')),
            'categories' => $restaurant->categories()->get(['id', 'name']),
        ]);
    }

    public function preview(Request $request, MenuImportService $service): RedirectResponse
    {
        $this->restaurant($request);

        $data = $request->validate([
            'menu_text' => ['required', 'string', 'max:'.MenuImportService::MAX_TEXT_LENGTH],
        ], [
            'menu_text.required' => 'Pega el texto de la carta para analizarlo. El campo no puede quedar vacío.',
            'menu_text.string' => 'El texto de la carta no es válido. Vuelve a intentarlo.',
            'menu_text.max' => 'El texto es demasiado largo. Pega como máximo 20.000 caracteres.',
        ], [
            'menu_text' => 'texto de la carta',
        ]);

        $items = $service->parse($data['menu_text']);

        $rows = array_map(static fn (array $item): array => [
            'selected' => true,
            'category' => (string) ($item['category'] ?? ''),
            'name' => (string) ($item['name'] ?? ''),
            'description' => (string) ($item['description'] ?? ''),
            'price' => $item['price'] ?? 0,
            'prep_minutes' => (int) ($item['prep_minutes'] ?? MenuImportService::DEFAULT_PREP_MINUTES),
        ], $items);

        $redirect = redirect()
            ->route('restaurant.products.import')
            ->with('menu_import_rows', $rows)
            ->with('menu_import_text', $data['menu_text']);

        if ($rows === []) {
            return $redirect->withErrors([
                'menu_text' => 'No pudimos detectar platos con precio en el texto. Revisa el formato e inténtalo de nuevo.',
            ]);
        }

        $count = count($rows);

        return $redirect->with(
            'ok',
            'Detectamos '.$count.' '.($count === 1 ? 'plato' : 'platos').'. Revisa, ajusta y selecciona antes de importar.'
        );
    }

    public function store(Request $request, MenuImportService $service, ProductPhotoService $photos): RedirectResponse
    {
        $restaurant = $this->restaurant($request);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.MenuImportService::MAX_ITEMS],
            'items.*.selected' => ['nullable'],
            'items.*.category' => ['nullable', 'string', 'max:80'],
            'items.*.name' => ['nullable', 'string', 'max:150'],
            'items.*.description' => ['nullable', 'string', 'max:1000'],
            'items.*.price' => ['nullable'],
            'items.*.prep_minutes' => ['nullable', 'integer', 'min:1', 'max:240'],
            'items.*.image' => ['nullable', 'file', 'max:15360', 'mimetypes:'.ImageService::ACCEPTED_MIMES],
            'items.*.image_preset' => ['nullable', 'string', 'max:200'],
        ], [
            'items.required' => 'No hay platos para importar. Analiza el texto de la carta primero.',
            'items.array' => 'Los platos a importar no son válidos. Vuelve a analizar el texto.',
            'items.min' => 'No hay platos para importar. Analiza el texto de la carta primero.',
            'items.max' => 'Selecciona menos platos para importar. Máximo 300.',
            'items.*.category.max' => 'El nombre de la categoría es demasiado largo. Máximo 80 caracteres.',
            'items.*.name.max' => 'El nombre del plato es demasiado largo. Máximo 150 caracteres.',
            'items.*.description.max' => 'La descripción es demasiado larga. Máximo 1000 caracteres.',
            'items.*.prep_minutes.integer' => 'El tiempo de preparación debe ser un número entero de minutos.',
            'items.*.prep_minutes.min' => 'El tiempo de preparación debe ser al menos 1 minuto.',
            'items.*.prep_minutes.max' => 'El tiempo de preparación es demasiado alto. Máximo 240 minutos.',
            'items.*.image.file' => 'La imagen del plato debe ser un archivo válido. Vuelve a seleccionarla.',
            'items.*.image.max' => 'La imagen del plato es demasiado grande. Usa una de máximo 15 MB.',
            'items.*.image.mimetypes' => 'El formato de imagen no es compatible. Usa JPG, PNG, WEBP, GIF, AVIF, HEIC/HEIF, BMP o TIFF.',
        ], [
            'items' => 'platos a importar',
            'items.*.category' => 'categoría',
            'items.*.name' => 'nombre del plato',
            'items.*.description' => 'descripción',
            'items.*.price' => 'precio',
            'items.*.prep_minutes' => 'tiempo de preparación',
            'items.*.image' => 'imagen del plato',
            'items.*.image_preset' => 'foto elegida',
        ]);

        // Se conservan los índices originales para poder localizar el archivo
        // subido de cada fila (items[ÍNDICE][image]) al crear el producto.
        $rows = collect($data['items'])
            ->filter(static fn (array $row): bool => ! empty($row['selected']));

        if ($rows->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'Selecciona al menos un plato para importar.',
            ]);
        }

        [$created, $createdCategories] = DB::transaction(function () use ($restaurant, $rows, $service, $photos, $request): array {
            $categoryMap = [];

            foreach ($restaurant->categories()->get() as $existing) {
                $categoryMap[$this->categoryKey($existing->name)] = $existing;
            }

            $categorySort = (int) ($restaurant->categories()->max('sort_order') ?? 0);
            $productSort = (int) ($restaurant->products()->max('sort_order') ?? 0);

            $created = 0;
            $createdCategories = 0;

            foreach ($rows as $index => $row) {
                $name = trim((string) ($row['name'] ?? ''));

                if ($name === '') {
                    throw ValidationException::withMessages([
                        "items.$index.name" => 'El nombre del plato no puede estar vacío.',
                    ]);
                }

                $price = $service->toPrice($row['price'] ?? null);

                if ($price === null) {
                    throw ValidationException::withMessages([
                        "items.$index.price" => 'El precio de "'.$name.'" no es válido. Usa un número igual o mayor a 0.',
                    ]);
                }

                $category = null;
                $categoryName = trim((string) ($row['category'] ?? ''));

                if ($categoryName !== '') {
                    $key = $this->categoryKey($categoryName);

                    if (! isset($categoryMap[$key])) {
                        $category = $restaurant->categories()->create([
                            'name' => Str::limit($categoryName, 80, ''),
                            'sort_order' => ++$categorySort,
                            'active' => true,
                        ]);
                        $categoryMap[$key] = $category;
                        $createdCategories++;
                    } else {
                        $category = $categoryMap[$key];
                    }
                }

                $description = trim((string) ($row['description'] ?? ''));

                // Foto elegida con "Foto rápida" (preset) o subida propia de la
                // fila. Siempre se copia al almacenamiento del restaurante.
                $imagePath = $photos->store(
                    $request->file("items.$index.image"),
                    $row['image_preset'] ?? null,
                    (int) $restaurant->id
                );

                $restaurant->products()->create([
                    'category_id' => $category?->id,
                    'name' => Str::limit($name, 150, ''),
                    'description' => $description !== '' ? Str::limit($description, 1000, '') : null,
                    'price' => $price,
                    'image_path' => $imagePath,
                    'prep_minutes' => max(1, min(240, (int) ($row['prep_minutes'] ?? MenuImportService::DEFAULT_PREP_MINUTES))),
                    'available' => true,
                    'is_available' => true,
                    'is_sold_out' => false,
                    'stock' => null,
                    'featured' => false,
                    'sort_order' => ++$productSort,
                ]);

                $created++;
            }

            return [$created, $createdCategories];
        });

        $message = 'Se importaron '.$created.' '.($created === 1 ? 'plato' : 'platos');

        if ($createdCategories > 0) {
            $message .= ' y se crearon '.$createdCategories.' '.($createdCategories === 1 ? 'categoría' : 'categorías');
        }

        return redirect()
            ->route('restaurant.products')
            ->with('ok', $message.'.');
    }

    private function restaurant(Request $request): Restaurant
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant, 404);

        return $restaurant;
    }

    /**
     * @return array<int, array{selected: bool, category: string, name: string, description: string, price: mixed, prep_minutes: int}>
     */
    private function previewRows(): array
    {
        $rows = old('items', session('menu_import_rows', []));

        if (! is_array($rows)) {
            return [];
        }

        return array_values(array_map(static function ($row): array {
            $row = is_array($row) ? $row : [];

            return [
                'selected' => array_key_exists('selected', $row) ? filter_var($row['selected'], FILTER_VALIDATE_BOOLEAN) : true,
                'category' => (string) ($row['category'] ?? ''),
                'name' => (string) ($row['name'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'price' => $row['price'] ?? '',
                'prep_minutes' => (int) ($row['prep_minutes'] ?? MenuImportService::DEFAULT_PREP_MINUTES),
            ];
        }, $rows));
    }

    private function categoryKey(string $name): string
    {
        return Str::lower(Str::ascii(trim($name)));
    }
}
