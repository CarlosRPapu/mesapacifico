<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Evita que navegadores, proxies o cachés de hosting sirvan HTML antiguo
 * después de un despliegue. Los assets versionados y el service worker
 * siguen gestionando su propia caché.
 */
class PreventHtmlResponseCache
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));
        $cacheControl = (string) $response->headers->get('Cache-Control', '');

        // Respeta políticas explícitas de caché corta (p. ej. la carta pública
        // con max-age=30 que usa el service worker); el resto del HTML se
        // sirve siempre revalidado para no quedar atrapado tras un despliegue.
        if (str_contains($contentType, 'text/html') && ! str_contains($cacheControl, 'max-age=')) {
            $response->headers->set('Cache-Control', 'no-cache, no-store, must-revalidate, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', '0');
        }

        return $response;
    }
}
