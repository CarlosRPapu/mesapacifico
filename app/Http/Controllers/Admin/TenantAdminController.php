<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Restaurant;
use App\Models\TenantEvent;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Services\WhatsApp\EvolutionInstanceService;
use App\Services\WhatsAppNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Carbon;

class TenantAdminController extends Controller
{
    public function store(Request $request, TenantProvisioningService $provisioner)
    {
        $data = $request->validate([
            'restaurant_name' => ['required', 'string', 'max:150'],
            'owner_name' => ['required', 'string', 'max:120'],
            'owner_email' => ['required', 'email', 'unique:users,email'],
            'owner_password' => ['required', 'string', 'min:8'],
            'owner_phone' => ['nullable', 'string', 'max:30'],
            'plan_slug' => ['required', 'string', 'exists:plans,slug'],
            'cycle' => ['required', 'in:pilot,monthly,quarterly,semiannual'],
            'pin' => ['nullable', 'digits:4'],
            'google_review_url' => ['nullable', 'url', 'max:500'],
        ], [
            'restaurant_name.required' => 'El nombre del restaurante es obligatorio. Escríbelo para continuar.',
            'restaurant_name.max' => 'El nombre del restaurante es demasiado largo. Máximo 150 caracteres; acórtalo.',
            'owner_name.required' => 'El nombre del dueño es obligatorio. Escríbelo para continuar.',
            'owner_name.max' => 'El nombre del dueño es demasiado largo. Máximo 120 caracteres; acórtalo.',
            'owner_email.required' => 'El correo del dueño es obligatorio. Escríbelo para continuar.',
            'owner_email.email' => 'El correo del dueño no tiene un formato válido. Escribe algo como nombre@dominio.com.',
            'owner_email.unique' => 'Ese correo del dueño ya está registrado. Usa uno distinto.',
            'owner_password.required' => 'La contraseña inicial es obligatoria. Defínela para continuar.',
            'owner_password.min' => 'La contraseña debe tener al menos 8 caracteres. Añade caracteres hasta llegar a 8.',
            'owner_phone.max' => 'El teléfono es demasiado largo. Máximo 30 caracteres; acórtalo.',
            'plan_slug.required' => 'Debes elegir un plan. Selecciona uno de la lista para continuar.',
            'plan_slug.exists' => 'El plan seleccionado no está disponible. Vuelve a elegir uno de la lista.',
            'cycle.required' => 'Debes elegir un ciclo de facturación. Selecciona uno de la lista.',
            'cycle.in' => 'El ciclo seleccionado no es válido. Elige una de las opciones de la lista.',
            'pin.digits' => 'El PIN debe ser exactamente 4 dígitos numéricos. Escribe solo números, 4 en total.',
            'google_review_url.url' => 'El enlace de reseñas no es una URL válida. Debe empezar con https:// (ej. https://g.page/r/...).',
            'google_review_url.max' => 'El enlace de reseñas es demasiado largo. Máximo 500 caracteres; usa un enlace más corto.',
        ], [
            'restaurant_name' => 'nombre del restaurante',
            'owner_name' => 'nombre del dueño',
            'owner_email' => 'correo del dueño',
            'owner_password' => 'contraseña inicial',
            'owner_phone' => 'teléfono del dueño',
            'plan_slug' => 'plan',
            'cycle' => 'ciclo de facturación',
            'pin' => 'PIN del dueño',
            'google_review_url' => 'enlace de reseñas de Google',
        ]);

        $result = $provisioner->provision($data);

        $message = 'Restaurante creado. Dueño: '.$result['owner']->email.' · PIN: '.$result['pin'];
        $message .= ' · Vence: '.$result['restaurant']->expires_at?->format('d/m/Y');

        $redirect = redirect()
            ->route('admin.tenants.index')
            ->with('ok', $message)
            ->with('owner_pin', $result['pin'])
            ->with('business_url', $result['restaurant']->business?->publicUrl())
            ->with('business_name', $result['restaurant']->business?->name);

        if ($result['evolution'] !== null) {
            if (($result['evolution']['qr'] ?? null) !== null) {
                $redirect->with('whatsapp_qr', $result['evolution']['qr']);
            } elseif (($result['evolution']['ok'] ?? false) === false) {
                $redirect->withErrors(['whatsapp' => 'Instancia creada con aviso: '.($result['evolution']['error'] ?? 'sin detalle')]);
            }
        }

        return $redirect;
    }

    public function renew(Request $request, Restaurant $restaurant, TenantProvisioningService $provisioner)
    {
        $data = $request->validate([
            'cycle' => ['required', 'in:monthly,quarterly,semiannual'],
        ], [
            'cycle.required' => 'Debes elegir un ciclo de facturación. Selecciona uno de la lista.',
            'cycle.in' => 'El ciclo seleccionado no es válido. Elige mensual, trimestral o semestral.',
        ], [
            'cycle' => 'ciclo de facturación',
        ]);

        $result = $provisioner->renew($restaurant, $data['cycle']);

        return back()->with(
            'ok',
            'Suscripción renovada +'.$result['days'].' días. Vence: '.$result['expires_at']->format('d/m/Y')
            .' · Valor: '.number_format($result['amount'], 0, ',', '.').' COP.'
        );
    }

    public function updatePlan(Request $request, Restaurant $restaurant)
    {
        $data = $request->validate([
            'plan_slug' => ['required', 'string', 'exists:plans,slug'],
            'billing_cycle' => ['required', 'in:pilot,monthly,quarterly,semiannual'],
            'expires_at' => ['nullable', 'date'],
        ], [
            'plan_slug.required' => 'Debes elegir un plan. Selecciona uno de la lista para continuar.',
            'plan_slug.exists' => 'El plan seleccionado no está disponible. Vuelve a elegir uno de la lista.',
            'billing_cycle.required' => 'Debes elegir un ciclo de facturación. Selecciona uno de la lista.',
            'billing_cycle.in' => 'El ciclo seleccionado no es válido. Elige una de las opciones de la lista.',
            'expires_at.date' => 'La fecha de vencimiento no es válida. Elige una fecha del calendario.',
        ], [
            'plan_slug' => 'plan',
            'billing_cycle' => 'ciclo de facturación',
            'expires_at' => 'fecha de vencimiento',
        ]);

        $plan = Plan::query()->where('slug', $data['plan_slug'])->where('active', true)->first();

        if (! $plan instanceof Plan) {
            return back()->withErrors(['plan_slug' => 'El plan seleccionado no está disponible.']);
        }

        $newExpiresAt = ! empty($data['expires_at'])
            ? Carbon::parse($data['expires_at'])->startOfDay()
            : null;

        $updates = [
            'plan_id' => $plan->id,
            'billing_cycle' => $data['billing_cycle'],
            'expires_at' => $newExpiresAt,
            'trial_ends_at' => ($data['billing_cycle'] === 'pilot' || $plan->slug === Plan::SLUG_PILOT)
                ? ($newExpiresAt !== null
                    ? $newExpiresAt->copy()->endOfDay()
                    : today()->addDays((int) config('mesa_pacifico_plans.piloto.trial_days', 15))->endOfDay())
                : null,
        ];

        // Si el bloqueo venía del vencimiento del plan, extenderlo con una
        // fecha futura (o sin vencimiento) reactiva el servicio. Una suspensión
        // manual sin vencimiento vencido se mantiene como bloqueo explícito.
        if ($restaurant->service_status === 'suspended' && $restaurant->isExpired()) {
            $stillExpired = $newExpiresAt !== null
                && $newExpiresAt->copy()->endOfDay()
                    ->addDays(max(0, (int) $restaurant->grace_days))
                    ->lt(now());

            if (! $stillExpired) {
                $updates['service_status'] = 'active';
            }
        }

        $restaurant->update($updates);

        if ($restaurant->business !== null) {
            TenantEvent::record(
                $restaurant->business,
                'plan_changed',
                'Plan cambiado a '.$plan->name.' ('.$data['billing_cycle'].')'
                .($restaurant->expires_at ? ' con vencimiento '.$restaurant->expires_at->format('d/m/Y').'.' : '.'),
                ['plan' => $plan->slug, 'cycle' => $data['billing_cycle'], 'expires_at' => $restaurant->expires_at?->toDateString()],
            );
        }

        return back()->with('ok', 'Plan y vencimiento actualizados. El cambio aplica de inmediato.');
    }

    public function suspend(Restaurant $restaurant, TenantProvisioningService $provisioner)
    {
        $provisioner->suspend($restaurant);

        return back()->with('ok', 'Restaurante suspendido.');
    }

    public function activate(Restaurant $restaurant, TenantProvisioningService $provisioner)
    {
        $provisioner->activate($restaurant);

        return back()->with('ok', 'Restaurante activado.');
    }

    public function whatsappQr(Restaurant $restaurant, EvolutionInstanceService $evolution)
    {
        if (! $restaurant->whatsappBotEnabled()) {
            return back()->withErrors(['whatsapp' => 'El plan actual no incluye el bot de WhatsApp.']);
        }

        $result = $evolution->connect($restaurant);

        $redirect = back();

        if (($result['qr'] ?? null) !== null) {
            return $redirect
                ->with('whatsapp_qr', $result['qr'])
                ->with('ok', 'Escanea el QR para vincular WhatsApp.');
        }

        return $redirect->withErrors(['whatsapp' => $result['error'] ?? 'No se pudo obtener el QR.']);
    }

    public function whatsappReconnect(Restaurant $restaurant, EvolutionInstanceService $evolution)
    {
        if (! $restaurant->whatsappBotEnabled()) {
            return back()->withErrors(['whatsapp' => 'El plan actual no incluye el bot de WhatsApp.']);
        }

        $result = $evolution->reconnect($restaurant);

        if (($result['connected'] ?? false) === true) {
            return back()
                ->with('ok', 'WhatsApp conectado.')
                ->with('whatsapp_state', $result['state']);
        }

        if (($result['qr'] ?? null) !== null) {
            return back()
                ->with('whatsapp_qr', $result['qr'])
                ->with('whatsapp_state', $result['state'])
                ->with('ok', 'WhatsApp desconectado. Escanea el QR para reconectar.');
        }

        return back()
            ->with('whatsapp_state', $result['state'] ?? 'disconnected')
            ->withErrors(['whatsapp' => $result['error'] ?? 'No se pudo reconectar.']);
    }

    public function whatsappTest(Request $request, Restaurant $restaurant, WhatsAppNotificationService $whatsapp)
    {
        $data = $request->validate(['to' => ['nullable', 'string', 'max:40']], [
            'to.max' => 'El número de WhatsApp es demasiado largo. Máximo 40 caracteres; acórtalo.',
        ], [
            'to' => 'número de WhatsApp',
        ]);
        $to = trim((string) ($data['to'] ?? '')) ?: trim((string) ($restaurant->whatsapp ?: $restaurant->phone));

        if ($to === '') {
            return back()->withErrors(['whatsapp' => 'Configura un número de WhatsApp para la prueba.']);
        }

        $message = 'Prueba de conexión de '.($restaurant->business?->name ?? 'tu restaurante')
            .'. Si recibes este mensaje, las notificaciones automáticas están funcionando.';

        $result = $whatsapp->send($restaurant, $to, $message, [
            'event' => 'connection_test',
            'restaurant_id' => $restaurant->id,
        ]);

        $success = (bool) ($result['success'] ?? false);

        if ($success) {
            if ($restaurant->business !== null) {
                TenantEvent::record(
                    $restaurant->business,
                    'whatsapp_test',
                    'Mensaje de prueba enviado a '.$to.' con '.($result['driver'] ?? 'whatsapp').'.',
                    ['to' => $to, 'driver' => $result['driver'] ?? null],
                );
            }

            if (($result['requires_manual_action'] ?? false) === true) {
                return back()->withErrors(['whatsapp' => 'Ese proveedor requiere abrir un enlace manual. Configura Evolution API para el envío automático.']);
            }

            return back()->with('ok', 'Mensaje de prueba enviado con '.($result['driver'] ?? 'whatsapp').'.');
        }

        $error = (string) ($result['error'] ?? 'error desconocido');

        if ($restaurant->business !== null) {
            TenantEvent::record(
                $restaurant->business,
                'error',
                'La prueba de WhatsApp falló: '.$error,
                ['to' => $to, 'error' => $error],
            );
        }

        return back()->withErrors(['whatsapp' => 'No se pudo enviar: '.$error]);
    }

    public function whatsappWebhook(Restaurant $restaurant, EvolutionInstanceService $evolution)
    {
        $result = $evolution->configureWebhook($restaurant);

        if (($result['ok'] ?? false) === true) {
            if ($restaurant->business !== null) {
                TenantEvent::record(
                    $restaurant->business,
                    'webhook_resync',
                    'Webhook resincronizado en '.$result['url'].'.',
                    ['url' => $result['url'], 'instance' => $result['instance']],
                );
            }

            return back()->with('ok', 'Webhook resincronizado: '.$result['url']);
        }

        $error = (string) ($result['error'] ?? 'error desconocido');

        if ($restaurant->business !== null) {
            TenantEvent::record(
                $restaurant->business,
                'error',
                'No se pudo resincronizar el webhook: '.$error,
                ['instance' => $result['instance'] ?? null, 'error' => $error],
            );
        }

        return back()->withErrors(['whatsapp' => 'No se pudo resincronizar el webhook: '.$error]);
    }

    public function impersonate(Request $request, Restaurant $restaurant)
    {
        $owner = $restaurant->business?->users()
            ->where('role', User::ROLE_OWNER)
            ->where('active', true)
            ->first();

        abort_unless($owner, 422, 'El restaurante no tiene un dueño activo.');

        $root = $request->user();

        $request->session()->put('impersonator_id', $root->id);
        $request->session()->put('impersonator_name', $root->name);
        $request->session()->put('impersonator_restaurant_id', $restaurant->id);

        Auth::login($owner);

        $request->session()->put('pin_verified', true);
        $request->session()->put('pin_verified_at', now()->timestamp);

        if ($restaurant->business !== null) {
            TenantEvent::record(
                $restaurant->business,
                'impersonation',
                'El root ingresó como '.$owner->name.'.',
                ['owner_id' => $owner->id],
                $root,
            );
        }

        return redirect()
            ->route('restaurant.dashboard')
            ->with('ok', 'Ahora administras '.($restaurant->business?->name ?? 'el restaurante').'.');
    }

    public function leaveImpersonation(Request $request)
    {
        $rootId = (int) $request->session()->get('impersonator_id', 0);
        $root = $rootId > 0 ? User::query()->find($rootId) : null;

        abort_unless($root && $root->role === User::ROLE_SUPERADMIN && $root->active, 403);

        Auth::login($root);

        $request->session()->forget([
            'impersonator_id',
            'impersonator_name',
            'impersonator_restaurant_id',
            'pin_verified',
            'pin_verified_at',
        ]);

        return redirect()
            ->route('admin.tenants.index')
            ->with('ok', 'Sesión root restaurada.');
    }
}
