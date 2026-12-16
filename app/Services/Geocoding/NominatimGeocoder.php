<?php

namespace App\Services\Geocoding;

use App\Models\Restaurant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Geocodifica una referencia textual usando Nominatim (OpenStreetMap),
 * acotando la búsqueda a la ciudad/país del restaurante.
 *
 * Si el restaurante no tiene ciudad ni país configurados no se hace ninguna
 * llamada externa: así se evita enviar referencias ambiguas a un geocoder
 * global y no se bloquea el flujo conversacional.
 */
class NominatimGeocoder
{
    public function geocode(Restaurant $restaurant, string $reference): ?array
    {
        if (! (bool) config('services.geocoding.enabled', true)) {
            return null;
        }

        $reference = trim(preg_replace('/\s+/', ' ', $reference) ?? '');

        if ($reference === '') {
            return null;
        }

        $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];
        $city = $this->configString($config, ['city', 'ciudad', 'municipio', 'municipality', 'locality', 'localidad']);
        $countryName = $this->configString($config, ['country_name', 'country', 'pais', 'país']);
        $countryCode = strtolower((string) $this->configString($config, ['country_code', 'codigo_pais', 'country_iso', 'iso_country', 'pais_codigo']));
        $hasBounds = is_numeric($restaurant->latitude) && is_numeric($restaurant->longitude);

        if ($city === null && $countryName === null && $countryCode === '' && ! $hasBounds) {
            return null;
        }

        $parts = [$reference];

        if ($city !== null && ! $this->containsText($reference, $city)) {
            $parts[] = $city;
        }

        if ($countryName !== null && ! $this->containsText($reference, $countryName)) {
            $parts[] = $countryName;
        }

        $params = [
            'q' => implode(', ', $parts),
            'format' => 'jsonv2',
            'limit' => 1,
            'addressdetails' => 0,
        ];

        if (preg_match('/^[a-z]{2}$/', $countryCode) === 1) {
            $params['countrycodes'] = $countryCode;
        }

        if (is_numeric($restaurant->latitude) && is_numeric($restaurant->longitude)) {
            $latitude = (float) $restaurant->latitude;
            $longitude = (float) $restaurant->longitude;
            $delta = 0.25;

            $params['viewbox'] = sprintf(
                '%.7F,%.7F,%.7F,%.7F',
                $longitude - $delta,
                $latitude + $delta,
                $longitude + $delta,
                $latitude - $delta,
            );
            $params['bounded'] = 1;
        }

        $endpoint = (string) config('services.geocoding.nominatim_url', 'https://nominatim.openstreetmap.org/search');
        $userAgent = (string) config('services.geocoding.user_agent', config('app.name', 'NFC Restaurante').' (WhatsApp delivery autocomplete)');

        try {
            $response = Http::withHeaders([
                'User-Agent' => $userAgent,
                'Accept-Language' => 'es',
            ])
                ->connectTimeout(2)
                ->timeout(4)
                ->acceptJson()
                ->get($endpoint, $params);

            if (! $response->successful()) {
                Log::warning('Nominatim: respuesta no exitosa al geocodificar una referencia.', [
                    'restaurant_id' => $restaurant->id,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $results = $response->json();

            if (! is_array($results) || $results === []) {
                return null;
            }

            $first = $results[0] ?? null;

            if (! is_array($first)) {
                return null;
            }

            return $this->validatedCoordinates($first['lat'] ?? null, $first['lon'] ?? null);
        } catch (\Throwable $e) {
            Log::warning('Nominatim: no se pudo geocodificar la referencia.', [
                'restaurant_id' => $restaurant->id,
                'error' => Str::limit($e->getMessage(), 200),
            ]);

            return null;
        }
    }

    /**
     * Geocodificación inversa silenciosa: convierte un pin GPS en una
     * referencia legible para poder emparejarla con una zona de reparto.
     */
    public function reverse(Restaurant $restaurant, float $latitude, float $longitude): ?string
    {
        if (! (bool) config('services.geocoding.enabled', true)) {
            return null;
        }

        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            return null;
        }

        $endpoint = (string) config('services.geocoding.nominatim_reverse_url', 'https://nominatim.openstreetmap.org/reverse');
        $userAgent = (string) config('services.geocoding.user_agent', config('app.name', 'NFC Restaurante').' (WhatsApp delivery autocomplete)');

        try {
            $response = Http::withHeaders([
                'User-Agent' => $userAgent,
                'Accept-Language' => 'es',
            ])
                ->connectTimeout(2)
                ->timeout(4)
                ->acceptJson()
                ->get($endpoint, [
                    'lat' => $latitude,
                    'lon' => $longitude,
                    'format' => 'jsonv2',
                    'addressdetails' => 1,
                ]);

            if (! $response->successful()) {
                return null;
            }

            $json = $response->json();
            $json = is_array($json) ? $json : [];
            $displayName = $json['display_name'] ?? null;

            if (! is_string($displayName) || trim($displayName) === '') {
                $address = is_array($json['address'] ?? null) ? $json['address'] : [];
                $parts = array_values(array_filter(array_map(
                    static fn ($part): string => is_scalar($part) ? trim((string) $part) : '',
                    $address,
                )));
                $displayName = implode(', ', $parts);
            }

            $displayName = trim((string) $displayName);

            return $displayName === '' ? null : Str::limit($displayName, 240, '');
        } catch (\Throwable $e) {
            Log::warning('Nominatim: no se pudo geocodificar inversamente el pin.', [
                'restaurant_id' => $restaurant->id,
                'error' => Str::limit($e->getMessage(), 200),
            ]);

            return null;
        }
    }

    private function configString(array $config, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $config[$key] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }

    private function containsText(string $haystack, string $needle): bool
    {
        return Str::contains(Str::lower($haystack), Str::lower(trim($needle)));
    }

    /**
     * @return array{latitude: float, longitude: float}|null
     */
    private function validatedCoordinates(mixed $latitude, mixed $longitude): ?array
    {
        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return null;
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;

        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            return null;
        }

        return [
            'latitude' => round($latitude, 7),
            'longitude' => round($longitude, 7),
        ];
    }
}
