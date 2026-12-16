<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\Promotion;
use App\Models\Restaurant;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PromotionController extends Controller
{
    public function index(Request $request)
    {
        $restaurant = $this->restaurant($request);

        return view('restaurant.promotions.index', [
            'r' => $restaurant,
            'promotions' => $restaurant->promotions()->with(['category', 'product'])->latest()->get(),
            'categories' => $restaurant->categories()->orderBy('sort_order')->get(),
            'products' => $restaurant->products()->orderBy('name')->get(),
            'pendingCombos' => $restaurant->combos()->where('is_active', false)->count(),
        ]);
    }

    public function store(Request $request)
    {
        $restaurant = $this->restaurant($request);
        $data = $this->validatedData($request, $restaurant, true);

        $restaurant->promotions()->create($data);

        return back()->with('ok', 'Promoción creada.');
    }

    public function update(Request $request, Promotion $promotion)
    {
        $restaurant = $this->restaurant($request);
        $this->ensureOwnership($promotion, $restaurant);

        $promotion->update($this->validatedData($request, $restaurant, false, $promotion));

        return back()->with('ok', 'Promoción actualizada.');
    }

    public function toggle(Request $request, Promotion $promotion)
    {
        $restaurant = $this->restaurant($request);
        $this->ensureOwnership($promotion, $restaurant);

        $promotion->update(['active' => ! (bool) $promotion->active]);

        return back()->with('ok', $promotion->active ? 'Promoción activada.' : 'Promoción desactivada.');
    }

    public function destroy(Request $request, Promotion $promotion)
    {
        $restaurant = $this->restaurant($request);
        $this->ensureOwnership($promotion, $restaurant);

        $promotion->delete();

        return back()->with('ok', 'Promoción eliminada.');
    }

    private function restaurant(Request $request): Restaurant
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant, 404);

        return $restaurant;
    }

    private function ensureOwnership(Promotion $promotion, Restaurant $restaurant): void
    {
        abort_unless((int) $promotion->restaurant_id === (int) $restaurant->id, 403);
    }

    private function validatedData(
        Request $request,
        Restaurant $restaurant,
        bool $creating,
        ?Promotion $promotion = null,
    ): array {
        $percentage = $request->input('discount_type') === Promotion::TYPE_PERCENTAGE;

        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'discount_type' => ['required', 'in:percentage,fixed'],
            'discount_value' => ['required', 'numeric', 'min:0.01', $percentage ? 'max:100' : 'max:999999999'],
            'scope' => ['required', 'in:all,category,product'],
            'category_id' => ['nullable', 'integer'],
            'product_id' => ['nullable', 'integer'],
            'min_quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'days_of_week' => ['nullable', 'array'],
            'days_of_week.*' => ['integer', 'between:1,7'],
            'starts_time' => ['nullable', 'date_format:H:i'],
            'ends_time' => ['nullable', 'date_format:H:i'],
            'active' => ['nullable', 'boolean'],
        ];

        $messages = [
            'name.required' => 'El nombre de la promoción es obligatorio.',
            'name.max' => 'El nombre de la promoción es demasiado largo. Máximo 120 caracteres.',
            'discount_type.required' => 'Selecciona el tipo de descuento.',
            'discount_type.in' => 'El tipo de descuento no es válido.',
            'discount_value.required' => 'Indica el valor del descuento.',
            'discount_value.numeric' => 'El valor del descuento debe ser un número.',
            'discount_value.min' => 'El descuento debe ser mayor a cero.',
            'discount_value.max' => $percentage
                ? 'El porcentaje de descuento no puede ser mayor a 100.'
                : 'El descuento es demasiado alto.',
            'scope.required' => 'Selecciona a qué aplica la promoción.',
            'scope.in' => 'El alcance de la promoción no es válido.',
            'min_quantity.required' => 'Indica la cantidad mínima para aplicar la promoción.',
            'min_quantity.integer' => 'La cantidad mínima debe ser un número entero.',
            'min_quantity.min' => 'La cantidad mínima debe ser al menos 1.',
            'min_quantity.max' => 'La cantidad mínima es demasiado alta.',
            'starts_on.date' => 'La fecha de inicio no es válida.',
            'ends_on.date' => 'La fecha de fin no es válida.',
            'ends_on.after_or_equal' => 'La fecha de fin debe ser igual o posterior a la fecha de inicio.',
            'days_of_week.array' => 'Los días de vigencia no son válidos.',
            'days_of_week.*.integer' => 'Los días de vigencia no son válidos.',
            'days_of_week.*.between' => 'Los días de vigencia no son válidos.',
            'starts_time.date_format' => 'La hora de inicio no es válida.',
            'ends_time.date_format' => 'La hora de fin no es válida.',
            'active.boolean' => 'El estado de la promoción no es válido.',
        ];

        $data = $request->validate($rules, $messages, [
            'name' => 'nombre',
            'discount_type' => 'tipo de descuento',
            'discount_value' => 'valor del descuento',
            'scope' => 'alcance',
            'category_id' => 'categoría',
            'product_id' => 'producto',
            'min_quantity' => 'cantidad mínima',
            'starts_on' => 'fecha de inicio',
            'ends_on' => 'fecha de fin',
            'days_of_week' => 'días de vigencia',
            'starts_time' => 'hora de inicio',
            'ends_time' => 'hora de fin',
            'active' => 'estado',
        ]);

        $scope = (string) $data['scope'];
        $categoryId = $scope === Promotion::SCOPE_CATEGORY ? (int) ($data['category_id'] ?? 0) : null;
        $productId = $scope === Promotion::SCOPE_PRODUCT ? (int) ($data['product_id'] ?? 0) : null;

        if ($scope === Promotion::SCOPE_CATEGORY) {
            $exists = $restaurant->categories()->whereKey($categoryId)->exists();

            if (! $exists) {
                throw ValidationException::withMessages([
                    'category_id' => 'La categoría seleccionada no pertenece a este restaurante.',
                ]);
            }
        }

        if ($scope === Promotion::SCOPE_PRODUCT) {
            $exists = $restaurant->products()->whereKey($productId)->exists();

            if (! $exists) {
                throw ValidationException::withMessages([
                    'product_id' => 'El producto seleccionado no pertenece a este restaurante.',
                ]);
            }
        }

        $days = $data['days_of_week'] ?? null;
        $days = is_array($days) && $days !== []
            ? array_values(array_unique(array_map('intval', $days)))
            : null;

        return [
            'name' => trim((string) $data['name']),
            'discount_type' => (string) $data['discount_type'],
            'discount_value' => (float) $data['discount_value'],
            'scope' => $scope,
            'category_id' => $categoryId,
            'product_id' => $productId,
            'min_quantity' => max(1, (int) $data['min_quantity']),
            'starts_on' => ($data['starts_on'] ?? null) ?: null,
            'ends_on' => ($data['ends_on'] ?? null) ?: null,
            'days_of_week' => $days,
            'starts_time' => ($data['starts_time'] ?? null) ?: null,
            'ends_time' => ($data['ends_time'] ?? null) ?: null,
            'active' => $request->has('active')
                ? $request->boolean('active')
                : ($creating ? true : (bool) $promotion?->active),
        ];
    }
}
