<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\Zone;
use Illuminate\Http\Request;

class ZoneController extends Controller
{
    public function store(Request $request)
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant, 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'delivery_fee' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'estimated_minutes' => ['nullable', 'integer', 'min:0', 'max:300'],
            'active' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'El nombre de la zona es obligatorio. Escríbelo para continuar.',
            'name.max' => 'El nombre de la zona es demasiado largo. Máximo 80 caracteres; acórtalo.',
            'delivery_fee.required' => 'La tarifa de envío es obligatoria. Escríbela para continuar.',
            'delivery_fee.numeric' => 'La tarifa de envío debe ser un número. Escribe solo cifras, sin símbolos.',
            'delivery_fee.min' => 'La tarifa de envío no puede ser negativa. Escribe 0 o más.',
            'delivery_fee.max' => 'La tarifa de envío es demasiado alta. Escribe un valor menor.',
            'estimated_minutes.integer' => 'El tiempo estimado debe ser un número entero de minutos. Escribe solo cifras.',
            'estimated_minutes.min' => 'El tiempo estimado no puede ser negativo. Escribe 0 o más.',
            'estimated_minutes.max' => 'El tiempo estimado es demasiado alto. Máximo 300 minutos; redúcelo.',
        ], [
            'name' => 'nombre de la zona',
            'delivery_fee' => 'tarifa de envío',
            'estimated_minutes' => 'tiempo estimado',
        ]);

        $restaurant->zones()->create([
            'name' => trim((string) $data['name']),
            'delivery_fee' => (float) $data['delivery_fee'],
            'estimated_minutes' => (int) ($data['estimated_minutes'] ?? 30),
            'active' => array_key_exists('active', $data) ? (bool) $data['active'] : true,
        ]);

        return back()->with('ok', 'Zona de entrega creada.');
    }

    public function update(Request $request, Zone $zone)
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant && (int) $zone->restaurant_id === (int) $restaurant->id, 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'delivery_fee' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'estimated_minutes' => ['nullable', 'integer', 'min:0', 'max:300'],
            'active' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'El nombre de la zona es obligatorio. Escríbelo para continuar.',
            'name.max' => 'El nombre de la zona es demasiado largo. Máximo 80 caracteres; acórtalo.',
            'delivery_fee.required' => 'La tarifa de envío es obligatoria. Escríbela para continuar.',
            'delivery_fee.numeric' => 'La tarifa de envío debe ser un número. Escribe solo cifras, sin símbolos.',
            'delivery_fee.min' => 'La tarifa de envío no puede ser negativa. Escribe 0 o más.',
            'delivery_fee.max' => 'La tarifa de envío es demasiado alta. Escribe un valor menor.',
            'estimated_minutes.integer' => 'El tiempo estimado debe ser un número entero de minutos. Escribe solo cifras.',
            'estimated_minutes.min' => 'El tiempo estimado no puede ser negativo. Escribe 0 o más.',
            'estimated_minutes.max' => 'El tiempo estimado es demasiado alto. Máximo 300 minutos; redúcelo.',
        ], [
            'name' => 'nombre de la zona',
            'delivery_fee' => 'tarifa de envío',
            'estimated_minutes' => 'tiempo estimado',
        ]);

        $zone->update([
            'name' => trim((string) $data['name']),
            'delivery_fee' => (float) $data['delivery_fee'],
            'estimated_minutes' => (int) ($data['estimated_minutes'] ?? $zone->estimated_minutes),
            'active' => array_key_exists('active', $data) ? (bool) $data['active'] : $zone->active,
        ]);

        return back()->with('ok', 'Zona de entrega actualizada.');
    }

    public function destroy(Request $request, Zone $zone)
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant && (int) $zone->restaurant_id === (int) $restaurant->id, 404);

        $zone->delete();

        return back()->with('ok', 'Zona de entrega eliminada.');
    }
}
