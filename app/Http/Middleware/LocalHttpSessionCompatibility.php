<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LocalHttpSessionCompatibility
{
    public function handle(Request $request, Closure $next): Response
    {
        // En desarrollo local normalmente se usa http://127.0.0.1 o http://localhost.
        // Una cookie marcada como "Secure" no vuelve al servidor por HTTP y provoca
        // que Laravel parezca cerrar sesión en cada navegación.
        if (!$request->isSecure() && in_array($request->getHost(), ['127.0.0.1', 'localhost', '::1'], true)) {
            config(['session.secure' => false]);
        }

        return $next($request);
    }
}
