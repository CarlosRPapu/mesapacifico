<?php

namespace App\Services\AI;

use App\Models\Order;
use App\Models\Restaurant;
use App\Models\WhatsAppIdentity;
use App\Support\CustomerName;
use Illuminate\Support\Facades\Log;

/**
 * Resuelve y persiste la identidad de un contacto de WhatsApp.
 *
 * Evolution API puede enviar JIDs reales (@s.whatsapp.net), un `senderPn`
 * numérico o un identificador interno (@lid). Este servicio normaliza el
 * teléfono, reutiliza el que ya se guardó para ese JID en pedidos anteriores y
 * mantiene un registro duradero para no volver a pedir el número.
 */
class WhatsAppIdentityResolver
{
    /**
     * @return array{keys: array<int, string>, phone: ?string, push_name: ?string, name: ?string}
     */
    public function resolve(Restaurant $restaurant, string $recipient, array $incoming = []): array
    {
        $keys = $this->identityKeys($recipient, $incoming);
        $incomingPhone = $this->normalizePhone($incoming['resolved_phone'] ?? null)
            ?? $this->phoneFromJid($recipient)
            ?? $this->phoneFromJid($incoming['recipient_jid'] ?? null);
        $pushName = $this->cleanName($incoming['push_name'] ?? null);

        $identity = null;
        $phone = $incomingPhone;

        try {
            $identity = $this->findIdentity($restaurant->id, $keys)
                ?? ($incomingPhone !== null ? $this->findByPhone($restaurant->id, $incomingPhone) : null);

            $phone ??= $this->normalizePhone($identity?->phone);

            if ($phone === null) {
                $phone = $this->phoneFromPreviousOrders($restaurant->id, $keys);
            }
        } catch (\Throwable $e) {
            // La identidad es una mejora, nunca debe impedir que el bot
            // responda. Si la tabla aún no existe o la BD falla, seguimos con
            // el teléfono que trajo el propio payload.
            Log::warning('WhatsAppIdentityResolver: no se pudo consultar la identidad; se continúa con el payload.', [
                'restaurant_id' => $restaurant->id,
                'error' => $e->getMessage(),
            ]);
        }

        $name = $this->cleanName($identity?->customer_name);
        $pushName = $pushName ?? $this->cleanName($identity?->push_name);

        if ($phone !== null || $pushName !== null || $name !== null) {
            $this->remember($restaurant, $keys, $phone, $pushName, $name);
        }

        return [
            'keys' => $keys,
            'phone' => $phone,
            'push_name' => $pushName,
            'name' => $name,
        ];
    }

    /**
     * @param  array<int, string>  $keys
     */
    public function remember(
        Restaurant $restaurant,
        array $keys,
        ?string $phone = null,
        ?string $pushName = null,
        ?string $customerName = null,
    ): void {
        $phone = $this->normalizePhone($phone);
        $pushName = $this->cleanName($pushName);
        $customerName = $this->cleanName($customerName);

        try {
            foreach (array_unique($keys) as $key) {
                $key = $this->normalizeJidKey($key);

                if ($key === null) {
                    continue;
                }

                $identity = WhatsAppIdentity::query()->firstOrNew([
                    'restaurant_id' => $restaurant->id,
                    'jid' => $key,
                ]);

                if ($phone !== null) {
                    $identity->phone = $phone;
                }

                if ($pushName !== null) {
                    $identity->push_name = $pushName;
                }

                if ($customerName !== null) {
                    $identity->customer_name = $customerName;
                }

                $identity->save();
            }
        } catch (\Throwable $e) {
            Log::warning('WhatsAppIdentityResolver: no se pudo guardar la identidad del contacto.', [
                'restaurant_id' => $restaurant->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Normaliza un teléfono real. Un JID @lid nunca es un teléfono y se rechaza.
     */
    public function normalizePhone(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = strtolower(trim((string) $value));

        if ($value === '' || str_ends_with($value, '@lid')) {
            return null;
        }

        if (str_contains($value, '@') && preg_match('/^\d+@(?:s\.whatsapp\.net|c\.us)$/', $value) !== 1) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    /**
     * @return array<int, string>
     */
    private function identityKeys(string $recipient, array $incoming): array
    {
        $keys = [];

        foreach ([$recipient, $incoming['recipient_jid'] ?? null] as $candidate) {
            $key = $this->normalizeJidKey($candidate);

            if ($key === null) {
                continue;
            }

            $keys[] = $key;

            if (preg_match('/^\d+$/', $key) === 1) {
                $keys[] = $key.'@s.whatsapp.net';
            }
        }

        return array_values(array_unique($keys));
    }

    private function normalizeJidKey(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = strtolower(trim((string) $value));

        if ($value === '') {
            return null;
        }

        $value = preg_replace('/:\d+@/', '@', $value) ?? $value;

        if (preg_match('/^\d+@(?:lid|s\.whatsapp\.net|c\.us)$/', $value) === 1) {
            return $value;
        }

        if (str_contains($value, '@')) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    private function phoneFromJid(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = strtolower(trim((string) $value));

        if ($value === '' || str_ends_with($value, '@lid')) {
            return null;
        }

        if (preg_match('/^\d+@(?:s\.whatsapp\.net|c\.us)$/', $value) === 1) {
            $digits = preg_replace('/\D+/', '', explode('@', $value)[0]) ?? '';

            return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
        }

        if (str_contains($value, '@')) {
            return null;
        }

        return $this->normalizePhone($value);
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function findIdentity(int $restaurantId, array $keys): ?WhatsAppIdentity
    {
        if ($keys === []) {
            return null;
        }

        return WhatsAppIdentity::query()
            ->where('restaurant_id', $restaurantId)
            ->whereIn('jid', $keys)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();
    }

    private function findByPhone(int $restaurantId, string $phone): ?WhatsAppIdentity
    {
        return WhatsAppIdentity::query()
            ->where('restaurant_id', $restaurantId)
            ->where('phone', $phone)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function phoneFromPreviousOrders(int $restaurantId, array $keys): ?string
    {
        if ($keys === []) {
            return null;
        }

        $candidates = Order::query()
            ->where('restaurant_id', $restaurantId)
            ->whereIn('customer_phone', $keys)
            ->orderByDesc('id')
            ->limit(20)
            ->pluck('customer_phone');

        foreach ($candidates as $candidate) {
            $phone = $this->normalizePhone($candidate);

            if ($phone !== null) {
                return $phone;
            }
        }

        return null;
    }

    private function cleanName(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $name = trim(preg_replace('/\s+/', ' ', (string) $value) ?? '');

        if ($name === '' || preg_match('/^\d+$/', $name) === 1) {
            return null;
        }

        // Un nombre debe tener letras reales: descarta emojis, símbolos,
        // números con separadores y placeholders de perfil.
        if (preg_match('/\pL/u', $name) !== 1) {
            return null;
        }

        if (! CustomerName::isValid($name)) {
            return null;
        }

        return mb_substr($name, 0, 120);
    }
}
