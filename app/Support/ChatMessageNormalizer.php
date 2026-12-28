<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Normaliza mensajes informales de WhatsApp y detecta intenciones tolerando
 * errores de ortografía, letras repetidas, tildes y modismos colombianos.
 */
final class ChatMessageNormalizer
{
    private const AFFIRMATIVE = [
        'si', 'sip', 'ok', 'oki', 'okay', 'okey', 'okis', 'dale', 'de una',
        'de una vez', 'lista', 'listo', 'perfecto', 'claro', 'confirmo',
        'confirmado', 'confirmar', 'confirmar pedido', 'confirmar el pedido',
        'confirmar orden', 'hagale', 'asi esta bien', 'esta bien', 'envialo',
        'enviar', 'enviar pedido', 'hacer el pedido', 'hacer mi pedido',
        'hacer pedido', 'sale', 'va', 'sisas', 'de acuerdo', 'asi es',
        'correcto', 'exacto', 'por supuesto', 'obvio', 'vale', 'proceda',
        'proceder', 'hacerlo', 'si senor', 'si senora', 'dale pues',
    ];

    private const NEGATIVE = [
        'no', 'nop', 'nel', 'no gracias', 'no por ahora', 'mejor no',
        'ahora no', 'no confirmo', 'aun no', 'todavia no', 'no quiero',
        'no lo agregues', 'no asi no', 'no lo hagas', 'no envies',
        'no enviar', 'no confirmar', 'no confirmes', 'no todavia', 'no aun',
        'para nada', 'negativo', 'dejalo', 'dejalo asi',
    ];

    private const CANCEL = [
        'cancelar', 'cancela', 'cancelalo', 'cancelar pedido',
        'cancela el pedido', 'cancelar el pedido', 'olvidalo', 'olvidala',
        'olvidar', 'olvida', 'ya no quiero', 'anular', 'anula',
        'anular pedido', 'anula el pedido',
    ];

    private const GREETING = [
        'hola', 'holi', 'buenas', 'buen dia', 'buenos dias', 'buenas tardes',
        'buenas noches', 'saludos', 'hey', 'que tal', 'hola de nuevo',
        'hola buenas', 'hola como estas', 'hola que tal',
        'buenas como estas', 'hola buenas tardes', 'hola buenos dias',
    ];

    private const MENU = [
        'menu', 'carta', 'menu digital', 'carta digital', 'ver menu',
        'ver el menu', 'me pasas el menu', 'me muestra el menu',
        'me muestras el menu', 'que tienen', 'que venden', 'platos',
        'que platos tienen', 'ver la carta', 'me pasas la carta',
    ];

    private const NO_MORE_ITEMS = [
        'no', 'nada', 'nada mas', 'solo eso', 'solo con eso','solo eso gracias',
        'eso es todo', 'eso es todo gracias', 'es todo', 'seria todo',
        'no gracias', 'listo', 'ya', 'asi esta bien', 'esta bien',
        'suficiente', 'con eso', 'con eso basta', 'basta', 'ya con eso',
        'no nada mas', 'no solo eso', 'no eso es todo', 'nada mas gracias',
        'nada mas por ahora', 'por ahora nada mas', 'eso seria todo',
        'eso seria', 'no mas', 'ya no mas',
    ];

    private const UNCERTAIN = [
        'no se', 'nose', 'no estoy seguro', 'no estoy segura', 'tal vez',
        'quizas', 'puede ser', 'mas o menos', 'ni idea', 'no sabria',
        'no sabria decir', 'depende', 'mmm', 'hmm', 'creo que si',
        'creo que no', 'no estoy muy seguro', 'no estoy muy segura',
    ];

    private const ORDER_INTENT = [
        'quiero', 'quisiera', 'queria', 'deseo', 'desearia', 'pedir', 'pido',
        'pedido', 'ordenar', 'orden', 'agregar', 'agrega', 'agregame',
        'anadir', 'anade', 'dame', 'me das', 'me regalas', 'comprar', 'llevo',
        'reservar', 'aparta', 'kiero', 'qiero', 'kisiera', 'me gustaria',
        'me trae', 'me traes', 'traeme', 'traiga',
    ];

    private const POLITE_AFTER_SI = [
        'por', 'favor', 'porfa', 'gracias', 'claro', 'confirmo', 'confirmar',
        'confirmado', 'listo', 'asi', 'esta', 'bien', 'de', 'una', 'senor',
        'senora', 'pues', 'ok', 'oki', 'dale',
    ];

    public static function normalize(string $text): string
    {
        $text = Str::lower(Str::ascii($text));
        $text = preg_replace('/[^a-z0-9\s]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;
        $text = trim($text);

        // "siiii" -> "si", "nooo" -> "no", "holaaa" -> "hola", "okii" -> "oki".
        $text = preg_replace('/([aeiou])\1+/u', '$1', $text) ?? $text;
        // "porfaaa" -> "porfa"; las consonantes dobles legítimas (rr, ll, cc)
        // se conservan, solo se colapsan estiramientos de 3 o más.
        $text = preg_replace('/([bcdfghjklmnpqrstvwxyz])\1{2,}/u', '$1', $text) ?? $text;
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return trim($text);
    }

    public static function isAffirmative(string $text): bool
    {
        $normalized = self::normalize($text);

        if ($normalized === '' || self::isNegative($normalized) || self::isCancel($normalized)) {
            return false;
        }

        if (self::matchesWhole($normalized, self::AFFIRMATIVE)) {
            return true;
        }

        $tokens = explode(' ', $normalized);

        if (in_array($tokens[0] ?? '', ['si', 'dale'], true) && count($tokens) > 1) {
            $rest = array_slice($tokens, 1);

            if (array_diff($rest, self::POLITE_AFTER_SI) === []) {
                return true;
            }
        }

        return false;
    }

    public static function isNegative(string $text): bool
    {
        return self::matchesWhole(self::normalize($text), self::NEGATIVE);
    }

    public static function isCancel(string $text): bool
    {
        return self::matchesWhole(self::normalize($text), self::CANCEL);
    }

    public static function isGreeting(string $text): bool
    {
        return self::matchesWhole(self::normalize($text), self::GREETING);
    }

    public static function isMenuRequest(string $text): bool
    {
        return self::matchesAny(self::normalize($text), self::MENU);
    }

    public static function isNoMoreItems(string $text): bool
    {
        $normalized = self::normalize($text);

        if ($normalized === '') {
            return false;
        }

        return self::matchesWhole($normalized, self::NO_MORE_ITEMS);
    }

    public static function isControlReply(string $text): bool
    {
        return self::isAffirmative($text)
            || self::isNegative($text)
            || self::isNoMoreItems($text);
    }

    public static function isFillerWord(string $text): bool
    {
        $normalized = self::normalize($text);

        if ($normalized === '') {
            return false;
        }

        return self::isGreeting($normalized)
            || self::isAffirmative($normalized)
            || self::isNegative($normalized)
            || self::isMenuRequest($normalized)
            || self::matchesAny($normalized, [
                'gracias', 'pedido', 'domicilio', 'delivery', 'por favor',
                'porfa', 'listo', 'ok', 'okay', 'claro', 'perfecto',
            ]);
    }

    public static function isUncertain(string $text): bool
    {
        return self::matchesWhole(self::normalize($text), self::UNCERTAIN);
    }

    public static function isOrderIntent(string $text): bool
    {
        return self::matchesAny(self::normalize($text), self::ORDER_INTENT);
    }

    /**
     * Coincidencia de la frase completa: evita que palabras cortas como "si",
     * "no" o "ya" disparen intenciones dentro de mensajes largos.
     *
     * @param  array<int, string>  $needles
     */
    public static function matchesWhole(string $haystack, array $needles, int $maxDistance = 1): bool
    {
        $haystack = self::normalize($haystack);

        if ($haystack === '') {
            return false;
        }

        $hayTokens = explode(' ', $haystack);

        foreach ($needles as $needle) {
            $needle = self::normalize((string) $needle);

            if ($needle === '') {
                continue;
            }

            $needleTokens = explode(' ', $needle);

            if (count($needleTokens) !== count($hayTokens)) {
                continue;
            }

            $matches = true;

            foreach ($needleTokens as $index => $expected) {
                if (! self::tokenMatches($hayTokens[$index], $expected, $maxDistance)) {
                    $matches = false;

                    break;
                }
            }

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $needles
     */
    public static function matchesAny(string $haystack, array $needles, int $maxDistance = 1): bool
    {
        $haystack = self::normalize($haystack);

        if ($haystack === '') {
            return false;
        }

        $hayTokens = explode(' ', $haystack);

        foreach ($needles as $needle) {
            $needle = self::normalize((string) $needle);

            if ($needle === '') {
                continue;
            }

            $needleTokens = explode(' ', $needle);
            $needleCount = count($needleTokens);

            if ($needleCount > count($hayTokens)) {
                continue;
            }

            for ($start = 0; $start <= count($hayTokens) - $needleCount; $start++) {
                $matches = true;

                for ($offset = 0; $offset < $needleCount; $offset++) {
                    if (! self::tokenMatches($hayTokens[$start + $offset], $needleTokens[$offset], $maxDistance)) {
                        $matches = false;

                        break;
                    }
                }

                if ($matches) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function tokenMatches(string $token, string $expected, int $maxDistance): bool
    {
        if ($token === $expected) {
            return true;
        }

        $expectedLength = strlen($expected);

        if ($expectedLength < 4) {
            return false;
        }

        if (str_starts_with($token, $expected) && strlen($token) - $expectedLength <= 2) {
            return true;
        }

        $threshold = $expectedLength >= 8 ? max(2, $maxDistance) : $maxDistance;

        return abs(strlen($token) - $expectedLength) <= $threshold
            && levenshtein($token, $expected) <= $threshold;
    }
}
