<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\PaymentValidator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentValidatorController extends Controller
{
    public function store(Request $request)
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant, 404);
        abort_unless($request->user()->canManageSettings(), 403);

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'phone' => [
                'required',
                'string',
                'max:40',
                Rule::unique('payment_validators', 'phone')->where(
                    fn ($query) => $query->where('restaurant_id', $restaurant->id)
                ),
            ],
            'active' => ['nullable', 'boolean'],
        ], [
            'name.max' => 'El nombre del encargado es demasiado largo. Máximo 120 caracteres; acórtalo.',
            'phone.required' => 'El número de WhatsApp es obligatorio. Escríbelo para continuar.',
            'phone.max' => 'El número de WhatsApp es demasiado largo. Máximo 40 caracteres; acórtalo.',
            'phone.unique' => 'Ese número ya está registrado como encargado. Usa uno distinto.',
        ], [
            'name' => 'nombre del encargado',
            'phone' => 'número de WhatsApp',
        ]);

        $restaurant->paymentValidators()->create([
            'name' => trim((string) ($data['name'] ?? '')) ?: null,
            'phone' => trim((string) $data['phone']),
            'active' => array_key_exists('active', $data) ? (bool) $data['active'] : true,
        ]);

        return back()->with('ok', 'Número encargado agregado.');
    }

    public function update(Request $request, PaymentValidator $validator)
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant && (int) $validator->restaurant_id === (int) $restaurant->id, 404);
        abort_unless($request->user()->canManageSettings(), 403);

        $data = $request->validate([
            'active' => ['required', 'boolean'],
            'name' => ['nullable', 'string', 'max:120'],
        ], [
            'active.required' => 'No se pudo identificar el estado del encargado. Inténtalo nuevamente.',
            'active.boolean' => 'El estado del encargado no es válido. Inténtalo nuevamente.',
            'name.max' => 'El nombre del encargado es demasiado largo. Máximo 120 caracteres; acórtalo.',
        ], [
            'active' => 'estado',
            'name' => 'nombre del encargado',
        ]);

        $updates = ['active' => (bool) $data['active']];

        if (array_key_exists('name', $data)) {
            $updates['name'] = trim((string) $data['name']) ?: null;
        }

        $validator->update($updates);

        return back()->with('ok', 'Número encargado actualizado.');
    }

    public function destroy(Request $request, PaymentValidator $validator)
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant && (int) $validator->restaurant_id === (int) $restaurant->id, 404);
        abort_unless($request->user()->canManageSettings(), 403);

        $validator->delete();

        return back()->with('ok', 'Número encargado eliminado.');
    }
}
