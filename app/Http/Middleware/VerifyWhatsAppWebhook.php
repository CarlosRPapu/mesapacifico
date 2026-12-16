<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verificación opcional de firma de los webhooks de WhatsApp/Evolution.
 *
 * Si `services.whatsapp.webhook_secret` está configurado, se exige el header
 * `X-Webhook-Signature` con el HMAC SHA-256 del cuerpo crudo de la petición.
 * Si no hay secreto configurado se deja pasar para no romper integraciones
 * existentes; se recomienda configurarlo en producción.
 */
class VerifyWhatsAppWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.whatsapp.webhook_secret', '');

        if ($secret === '') {
            return $next($request);
        }

        $signature = (string) $request->header('X-Webhook-Signature', '');
        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        abort_unless($signature !== '' && hash_equals($expected, $signature), 401);

        return $next($request);
    }
}
