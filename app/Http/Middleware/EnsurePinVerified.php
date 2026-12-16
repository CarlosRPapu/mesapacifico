<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePinVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $verified = (bool) $request->session()->get('pin_verified');
        $lastSeen = (int) $request->session()->get('pin_verified_at', 0);
        $idleMinutes = max(30, (int) config('auth.pin_idle_minutes', 720));
        $expired = $lastSeen === 0 || (now()->timestamp - $lastSeen) > ($idleMinutes * 60);

        if (!$verified || $expired) {
            $request->session()->forget(['pin_verified', 'pin_verified_at']);

            if ($request->isMethod('GET') && !$request->routeIs('pin.*')) {
                $request->session()->put('url.intended', $request->fullUrl());
            }

            return redirect()->route('pin.show');
        }

        // Sesión deslizante: el PIN vuelve a pedirse por inactividad, no por usar la app.
        $request->session()->put('pin_verified_at', now()->timestamp);

        return $next($request);
    }
}
