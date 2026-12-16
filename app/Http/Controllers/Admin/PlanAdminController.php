<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use Illuminate\Http\Request;

class PlanAdminController extends Controller
{
    public function index()
    {
        $plans = Plan::query()->orderBy('sort_order')->orderBy('id')->get();

        return view('admin.plans.index', compact('plans'));
    }

    public function update(Request $request, Plan $plan)
    {
        $data = $request->validate([
            'monthly_price' => ['required', 'numeric', 'min:0'],
            'quarterly_discount' => ['required', 'integer', 'between:0,100'],
            'semiannual_discount' => ['required', 'integer', 'between:0,100'],
            'max_users' => ['nullable', 'integer', 'min:1'],
            'whatsapp_bot_enabled' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
        ], [
            'monthly_price.required' => 'El precio mensual es obligatorio. Escríbelo para continuar.',
            'monthly_price.numeric' => 'El precio mensual debe ser un número. Escribe solo cifras, sin símbolos.',
            'monthly_price.min' => 'El precio mensual no puede ser negativo. Escribe un valor de 0 en adelante.',
            'quarterly_discount.required' => 'El descuento trimestral es obligatorio. Escríbelo para continuar.',
            'quarterly_discount.integer' => 'El descuento trimestral debe ser un número entero. Escribe solo cifras.',
            'quarterly_discount.between' => 'El descuento trimestral debe estar entre 0 y 100. Ajusta el porcentaje.',
            'semiannual_discount.required' => 'El descuento semestral es obligatorio. Escríbelo para continuar.',
            'semiannual_discount.integer' => 'El descuento semestral debe ser un número entero. Escribe solo cifras.',
            'semiannual_discount.between' => 'El descuento semestral debe estar entre 0 y 100. Ajusta el porcentaje.',
            'max_users.integer' => 'El máximo de usuarios debe ser un número entero. Escribe solo cifras.',
            'max_users.min' => 'El máximo de usuarios debe ser al menos 1. Escribe 1 o más, o déjalo vacío para ilimitado.',
        ], [
            'monthly_price' => 'precio mensual',
            'quarterly_discount' => 'descuento trimestral',
            'semiannual_discount' => 'descuento semestral',
            'max_users' => 'máximo de usuarios',
        ]);

        $data['whatsapp_bot_enabled'] = $request->boolean('whatsapp_bot_enabled');
        $data['active'] = $request->boolean('active');

        $plan->update($data);

        return back()->with('ok', 'Plan '.$plan->name.' actualizado.');
    }
}
