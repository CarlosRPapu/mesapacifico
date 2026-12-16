<?php

namespace App\Support;

use Illuminate\Support\Facades\URL;

/**
 * Fuerza la generación de URLs para el cliente sobre la URL pública de la
 * aplicación (APP_URL), independientemente del host de la petición interna.
 *
 * El webhook de Evolution API puede llegar desde Docker con
 * "host.docker.internal"; ese host solo sirve dentro de la red interna y
 * nunca debe enviarse al cliente.
 */
final class PublicUrl
{
    public static function forceAppUrl(): void
    {
        $appUrl = trim((string) config('app.url'));

        if ($appUrl === '') {
            return;
        }

        URL::forceRootUrl($appUrl);

        $scheme = parse_url($appUrl, PHP_URL_SCHEME);

        if (is_string($scheme) && $scheme !== '') {
            URL::forceScheme($scheme);
        }
    }

    /**
     * @param  \DateTimeInterface|\DateInterval|int  $expiration
     */
    public static function temporarySignedRoute(string $name, mixed $expiration, array $parameters = []): string
    {
        self::forceAppUrl();

        return URL::temporarySignedRoute($name, $expiration, $parameters);
    }

    /**
     * Enlace corto y limpio para el mini mapa de ubicación ("/u/{codigo}").
     * Oculta la URL firmada larga con query string del chat de WhatsApp.
     */
    public static function shortLocationUrl(int $restaurantId, string $recipient, int $expiresAt): ?string
    {
        try {
            self::forceAppUrl();

            $payload = self::base64UrlEncode((string) json_encode([
                'r' => $restaurantId,
                'u' => $recipient,
                'e' => $expiresAt,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            $code = $payload.'.'.self::shortMac($payload);

            return url('/u/'.$code);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Resuelve y valida un código corto de ubicación.
     *
     * @return array{restaurant_id: int, recipient: string}|null
     */
    public static function parseLocationShortCode(string $code): ?array
    {
        try {
            $parts = explode('.', trim($code));

            if (count($parts) !== 2) {
                return null;
            }

            [$payload, $mac] = $parts;

            if (! hash_equals(self::shortMac($payload), $mac)) {
                return null;
            }

            $json = base64_decode(strtr($payload, '-_', '+/'), true);

            if ($json === false) {
                return null;
            }

            $data = json_decode($json, true);

            if (! is_array($data)) {
                return null;
            }

            $expiresAt = (int) ($data['e'] ?? 0);

            if ($expiresAt < time()) {
                return null;
            }

            $restaurantId = (int) ($data['r'] ?? 0);
            $recipient = trim((string) ($data['u'] ?? ''));

            if ($restaurantId <= 0 || $recipient === '') {
                return null;
            }

            return [
                'restaurant_id' => $restaurantId,
                'recipient' => $recipient,
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function shortMac(string $payload): string
    {
        $key = trim((string) config('app.key'));

        if ($key === '') {
            $key = (string) config('app.name', 'app');
        }

        $binary = hash_hmac('sha256', $payload, $key, true);

        return self::base64UrlEncode(substr($binary, 0, 15));
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
