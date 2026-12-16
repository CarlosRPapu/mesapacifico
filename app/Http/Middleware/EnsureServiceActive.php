<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bloquea el panel cuando el plan del restaurante está vencido o suspendido.
 *
 * Las navegaciones GET se redirigen a una página controlada de renovación;
 * las acciones que modifican datos (POST/PUT/PATCH/DELETE) o las peticiones
 * JSON devuelven 403 para impedir cambios en cuentas sin servicio activo.
 */
class EnsureServiceActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $restaurant = $request->user()?->business?->restaurant;

        if ($restaurant !== null && $restaurant->isPanelLocked()) {
            if ($request->expectsJson()) {
                abort(403, 'El servicio está vencido o suspendido.');
            }

            if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
                return redirect()->route('restaurant.expired');
            }

            abort(403, 'El servicio está vencido o suspendido.');
        }

        return $next($request);
    }
}
