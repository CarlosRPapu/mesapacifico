<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Valida nombres de cliente de WhatsApp y descarta frases de confirmación,
 * estado o ubicación que nunca deben guardarse como nombre del pedido.
 */
class CustomerName
{
    private const PLACEHOLDERS = [
        'usuario', 'cliente', 'contacto', 'whatsapp', 'negocio', 'restaurante',
        'sin nombre', 'sinnombre', 'desconocido', 'unknown', 'anonimo', 'anónimo',
        'admin', 'administrador', 'soporte',
    ];

    private const REJECTED_EXACT = [
        'si', 'sí', 'no', 'ok', 'okay', 'okey', 'dale', 'de una', 'listo', 'ya listo',
        'perfecto', 'claro', 'gracias', 'vale', 'confirmo', 'confirmado', 'confirmada',
        'confirmar', 'hecho', 'hecha', 'ya esta', 'ya está', 'ya quedo', 'ya quedó',
        'ya fue', 'ya la marque', 'ya la marqué', 'ya lo marque', 'ya lo marqué',
        'ya marque', 'ya marqué', 'marcado', 'marcada', 'mi ubicacion', 'mi ubicación',
        'ubicacion', 'ubicación', 'estoy aqui', 'estoy aquí', 'aqui estoy', 'aquí estoy',
        'en camino', 'voy en camino', 'ya voy', 'llegue', 'ya llegue', 'ya llegué',
        'en el local', 'estoy en el local', 'estoy en la mesa', 'estoy afuera',
        'menu', 'carta', 'pedido', 'pedidos', 'estado', 'seguimiento', 'tracking',
        'delivery', 'domicilio', 'reset', 'reiniciar', 'cancelar', 'confirmar',
        'agregar', 'zonas', 'zona', 'productos',
    ];

    private const REJECTED_CONTAINS = [
        'ya la marque', 'ya la marqué', 'ya lo marque', 'ya lo marqué', 'ya marque',
        'ya marqué', 'ya quedo', 'ya quedó', 'mi ubicacion', 'mi ubicación',
        'comparto mi ubicacion', 'comparto ubicacion', 'estoy aqui', 'estoy aquí',
        'aqui estoy', 'aquí estoy', 'en camino', 'ya llegue', 'ya llegué',
    ];

    public static function isValid(mixed $value): bool
    {
        if (! is_scalar($value)) {
            return false;
        }

        $name = trim(preg_replace('/\s+/', ' ', (string) $value) ?? '');

        if ($name === '' || preg_match('/^\d+$/', $name) === 1) {
            return false;
        }

        if (preg_match('/\pL/u', $name) !== 1) {
            return false;
        }

        $normalized = self::normalize($name);

        if ($normalized === '' || preg_match('/\d/', $normalized) === 1) {
            return false;
        }

        if (in_array($normalized, self::PLACEHOLDERS, true) || self::isRejectedPhrase($name)) {
            return false;
        }

        $words = preg_split('/\s+/', $normalized) ?: [];

        return count($words) >= 1 && count($words) <= 5;
    }

    public static function isRejectedPhrase(string $name): bool
    {
        $normalized = self::normalize($name);

        if ($normalized === '') {
            return false;
        }

        if (in_array($normalized, self::REJECTED_EXACT, true)) {
            return true;
        }

        foreach (self::REJECTED_CONTAINS as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return preg_match('/\b(?:ubicacion|marcad[oa]|aqu[ií] estoy|en camino|llegu[eé])\b/u', $normalized) === 1;
    }

    public static function normalize(string $value): string
    {
        $value = Str::lower(Str::ascii($value));
        $value = preg_replace('/[¿?¡!.,;:"]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }
}
