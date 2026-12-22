<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PlanRequest;
use App\Models\Subscription;
use App\Models\TenantEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminController extends Controller
{
    public function dashboard()
    {
        $stats = [
            'businesses' => Business::count(),
            'restaurants' => Business::where('type', 'restaurant')->count(),
            'active_subscriptions' => Subscription::where('status', 'active')->whereDate('ends_at', '>=', today())->count(),
            'revenue' => Payment::whereBetween('paid_at', [now()->startOfMonth(), now()])->sum('amount'),
            'orders' => Order::whereDate('created_at', today())->count(),
            'plan_requests_pending' => PlanRequest::query()->where('status', PlanRequest::STATUS_PENDING)->count(),
        ];

        $recent = Business::query()->latest()->take(5)->get();

        return view('admin.dashboard', compact('stats', 'recent'));
    }

    public function storeBusiness(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', 'in:restaurant,general'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'pin' => ['required', 'digits:4'],
            'google_review_url' => ['nullable', 'url', 'max:500'],
        ], [
            'name.required' => 'El nombre del negocio es obligatorio. Escríbelo para continuar.',
            'name.max' => 'El nombre del negocio es demasiado largo. Máximo 150 caracteres; acórtalo.',
            'type.required' => 'Debes indicar el tipo de negocio. Elige una opción.',
            'type.in' => 'El tipo de negocio no es válido. Elige "Restaurante" o "Negocio general".',
            'email.required' => 'El correo del propietario es obligatorio. Escríbelo para continuar.',
            'email.email' => 'El correo no tiene un formato válido. Escribe algo como nombre@dominio.com.',
            'email.unique' => 'Ese correo ya está registrado. Usa uno distinto.',
            'password.required' => 'La contraseña inicial es obligatoria. Defínela para continuar.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres. Añade caracteres hasta llegar a 8.',
            'pin.required' => 'El PIN es obligatorio. Escribe tus 4 dígitos para continuar.',
            'pin.digits' => 'El PIN debe ser exactamente 4 dígitos numéricos. Escribe solo números, 4 en total.',
            'google_review_url.url' => 'El enlace de reseñas no es una URL válida. Debe empezar con https:// (ej. https://g.page/r/...).',
            'google_review_url.max' => 'El enlace de reseñas es demasiado largo. Máximo 500 caracteres; usa un enlace más corto.',
        ], [
            'name' => 'nombre del negocio',
            'type' => 'tipo de negocio',
            'email' => 'correo del propietario',
            'password' => 'contraseña inicial',
            'pin' => 'PIN',
            'google_review_url' => 'enlace de reseñas de Google',
        ]);

        $reviewUrl = trim((string) ($data['google_review_url'] ?? ''));

        $business = Business::create([
            'name' => $data['name'],
            'slug' => Business::uniqueSlug($data['name']),
            'type' => $data['type'],
            'google_review_url' => $reviewUrl !== '' ? $reviewUrl : null,
        ]);

        $restaurant = null;

        if ($data['type'] === 'restaurant') {
            $restaurant = $business->restaurant()->create(['description' => '', 'status' => 'open']);
        }

        if ($reviewUrl !== '') {
            $business->smartLinks()->create([
                'restaurant_id' => $restaurant?->id,
                'type' => 'review',
                'code' => Str::lower(Str::random(12)),
                'destination_url' => $reviewUrl,
                'active' => true,
            ]);
        }

        User::create([
            'business_id' => $business->id,
            'name' => 'Administrador',
            'email' => $data['email'],
            'password' => $data['password'],
            'pin_hash' => Hash::make($data['pin']),
            'role' => 'owner',
        ]);

        TenantEvent::record(
            $business,
            'created',
            'Negocio creado ('.$data['type'].').',
            ['type' => $data['type']],
        );

        return redirect()
            ->route('admin.tenants.index')
            ->with('ok', 'Negocio creado.')
            ->with('business_name', $business->name)
            ->with('business_url', $business->publicUrl());
    }
}
