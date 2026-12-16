<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Plan;
use App\Models\TenantEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class BusinessAdminController extends Controller
{
    public function index()
    {
        $businesses = Business::query()
            ->with(['restaurant.plan', 'smartLinks' => fn ($query) => $query->where('type', 'review')])
            ->latest()
            ->get();

        foreach ($businesses as $business) {
            $business->setAttribute('today_orders_count', $business->restaurant
                ? $business->restaurant->orders()->whereDate('created_at', today())->count()
                : 0);
            $business->setAttribute('owner', $business->users()->where('role', User::ROLE_OWNER)->first());
            $business->setAttribute('recent_events', $business->events()->latest()->take(10)->get());
        }

        $plans = Plan::query()->where('active', true)->orderBy('sort_order')->get();

        return view('admin.businesses.index', compact('businesses', 'plans'));
    }

    public function create()
    {
        $plans = Plan::query()->where('active', true)->orderBy('sort_order')->get();

        return view('admin.businesses.create', compact('plans'));
    }

    public function update(Request $request, Business $business)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'google_review_url' => ['nullable', 'url', 'max:500'],
            'phone' => ['nullable', 'string', 'max:30'],
            'whatsapp' => ['nullable', 'string', 'max:30'],
        ], [
            'name.required' => 'El nombre del negocio es obligatorio. Escríbelo para continuar.',
            'name.max' => 'El nombre del negocio es demasiado largo. Máximo 150 caracteres; acórtalo.',
            'google_review_url.url' => 'El enlace de reseñas no es una URL válida. Debe empezar con https:// (ej. https://g.page/r/...).',
            'google_review_url.max' => 'El enlace de reseñas es demasiado largo. Máximo 500 caracteres; usa un enlace más corto.',
            'phone.max' => 'El teléfono es demasiado largo. Máximo 30 caracteres; acórtalo.',
            'whatsapp.max' => 'El WhatsApp es demasiado largo. Máximo 30 caracteres; acórtalo.',
        ], [
            'name' => 'nombre del negocio',
            'google_review_url' => 'enlace de reseñas de Google',
            'phone' => 'teléfono',
            'whatsapp' => 'WhatsApp',
        ]);

        $reviewUrl = trim((string) ($data['google_review_url'] ?? ''));

        $business->update([
            'name' => $data['name'],
            'google_review_url' => $reviewUrl !== '' ? $reviewUrl : null,
        ]);

        if ($business->restaurant !== null) {
            $business->restaurant->update([
                'phone' => $data['phone'] ?? $business->restaurant->phone,
                'whatsapp' => $data['whatsapp'] ?? $business->restaurant->whatsapp,
            ]);
        }

        $this->syncReviewLink($business, $reviewUrl);

        return back()->with('ok', 'Datos del negocio actualizados.');
    }

    public function updateReview(Request $request, Business $business)
    {
        $data = $request->validate([
            'google_review_url' => ['nullable', 'url', 'max:500'],
        ], [
            'google_review_url.url' => 'El enlace de reseñas no es una URL válida. Debe empezar con https:// (ej. https://g.page/r/...).',
            'google_review_url.max' => 'El enlace de reseñas es demasiado largo. Máximo 500 caracteres; usa un enlace más corto.',
        ], [
            'google_review_url' => 'enlace de reseñas de Google',
        ]);

        $url = trim((string) ($data['google_review_url'] ?? ''));

        $business->update(['google_review_url' => $url !== '' ? $url : null]);
        $this->syncReviewLink($business, $url);

        return back()->with(
            'ok',
            $url !== '' ? 'Enlace de reseñas actualizado.' : 'Enlace de reseñas eliminado.'
        );
    }

    public function resetOwner(Request $request, Business $business)
    {
        $owner = $business->users()->where('role', User::ROLE_OWNER)->first();

        abort_unless($owner instanceof User, 404, 'El negocio no tiene propietario.');

        $data = $request->validate([
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($owner->id)],
            'password' => ['nullable', 'string', 'min:8'],
            'pin' => ['nullable', 'digits:4'],
        ], [
            'email.required' => 'El correo del propietario es obligatorio. Escríbelo para continuar.',
            'email.email' => 'El correo no tiene un formato válido. Escribe algo como nombre@dominio.com.',
            'email.unique' => 'Ese correo ya está registrado en otra cuenta. Usa uno distinto.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres. Añade caracteres hasta llegar a 8.',
            'pin.digits' => 'El PIN debe ser exactamente 4 dígitos numéricos. Escribe solo números, 4 en total.',
        ], [
            'email' => 'correo del propietario',
            'password' => 'nueva contraseña',
            'pin' => 'PIN temporal',
        ]);

        $owner->update(['email' => $data['email']]);

        if (! empty($data['password'])) {
            $owner->update(['password' => $data['password']]);
        }

        if (! empty($data['pin'])) {
            $owner->update(['pin_hash' => Hash::make($data['pin'])]);
        }

        TenantEvent::record(
            $business,
            'owner_access_reset',
            'Acceso del propietario restablecido'.(! empty($data['pin']) ? ' (PIN temporal asignado)' : '').'.',
            ['owner_id' => $owner->id, 'email' => $owner->email],
        );

        return back()->with('ok', 'Acceso del propietario actualizado.');
    }

    public function destroy(Request $request, Business $business)
    {
        $request->validate([
            'confirm' => ['required', 'in:ELIMINAR'],
        ], [
            'confirm.required' => 'Escribe ELIMINAR para confirmar la eliminación.',
            'confirm.in' => 'La confirmación es incorrecta. Escribe ELIMINAR.',
        ], [
            'confirm' => 'confirmación',
        ]);

        DB::transaction(function () use ($business): void {
            $business->users()->delete();
            $business->delete();
        });

        return redirect()
            ->route('admin.tenants.index')
            ->with('ok', 'Negocio eliminado permanentemente.');
    }

    private function syncReviewLink(Business $business, string $url): void
    {
        if ($url === '') {
            $business->smartLinks()->where('type', 'review')->update(['active' => false]);

            return;
        }

        $link = $business->smartLinks()->where('type', 'review')->first();

        if ($link) {
            $link->update(['destination_url' => $url, 'active' => true]);

            return;
        }

        $business->smartLinks()->create([
            'restaurant_id' => $business->restaurant?->id,
            'type' => 'review',
            'code' => Str::lower(Str::random(12)),
            'destination_url' => $url,
            'active' => true,
        ]);
    }
}
