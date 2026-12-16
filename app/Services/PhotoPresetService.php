<?php

namespace App\Services;

use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Catálogo local de fotos de referencia ("Foto rápida").
 *
 * Las imágenes viven en public/images/presets/<categoría>/ y actúan como
 * plantillas: al elegir una, se copia al almacenamiento propio del restaurante
 * (nunca se enlaza el archivo original), de modo que cada plato mantiene su
 * propia imagen independiente.
 */
class PhotoPresetService
{
    public const BASE_FOLDER = 'images/presets';

    public const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'avif'];

    public const CATEGORY_FOLDERS = [
        'entradas' => ['entrada', 'entradas', 'aperitivos', 'aperitivo', 'pasabocas', 'antipastos'],
        'platos-fuertes' => ['plato fuerte', 'platos fuertes', 'platos-fuertes', 'principales', 'principal', 'fuertes', 'almuerzos', 'carnes', 'pescados', 'mariscos'],
        'bebidas' => ['bebida', 'bebidas', 'jugos', 'jugo', 'refrescos', 'gaseosas', 'cocteles', 'tragos', 'cafe', 'cafes'],
        'postres' => ['postre', 'postres', 'dulces', 'dulce', 'helados', 'reposteria'],
    ];

    private const STOPWORDS = ['de', 'del', 'la', 'el', 'los', 'las', 'con', 'al', 'a', 'y', 'en', 'tipo', 'para', 'por', 'sin'];

    /**
     * Lista completa de presets disponibles, normalizada para la UI.
     *
     * @return array<int, array{key: string, name: string, category: string, category_label: string, url: string, keywords: array<int, string>}>
     */
    public function all(): array
    {
        $root = public_path(self::BASE_FOLDER);

        if (! is_dir($root)) {
            return [];
        }

        $items = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $extension = strtolower($file->getExtension());

            if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
                continue;
            }

            $absolute = str_replace('\\', '/', $file->getPathname());
            $base = str_replace('\\', '/', $root);
            $relative = ltrim(Str::after($absolute, $base), '/');
            $category = str_replace('\\', '/', dirname($relative));
            $category = $category === '.' ? 'general' : $category;

            $items[] = $this->describe($relative, $category, $extension);
        }

        usort($items, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));

        return $items;
    }

    /**
     * Presets sugeridos para un plato concreto: primero las coincidencias por
     * nombre y luego las de su categoría. Siempre devuelve opciones para poder
     * elegir en un clic.
     *
     * @return array<int, array{key: string, name: string, category: string, category_label: string, url: string, keywords: array<int, string>, score: float}>
     */
    public function suggestions(string $name = '', string $category = '', int $limit = 8): array
    {
        $presets = $this->all();
        $folder = $this->categoryFolder($category);
        $nameTokens = $this->tokens($name);
        $categoryTokens = $this->tokens($category);
        $normalizedName = $this->normalize($name);

        foreach ($presets as &$preset) {
            $score = 0.0;
            $keywordLookup = $preset['keywords'];

            foreach ($nameTokens as $token) {
                if (in_array($token, $keywordLookup, true)) {
                    $score += 4;
                    continue;
                }

                foreach ($keywordLookup as $keyword) {
                    if (strlen($token) >= 4 && strlen($keyword) >= 4 && str_starts_with($keyword, $token)) {
                        $score += 1.5;
                        break;
                    }
                }
            }

            foreach ($categoryTokens as $token) {
                if (in_array($token, $keywordLookup, true)) {
                    $score += 1;
                }
            }

            if ($normalizedName !== '' && $preset['keywords'] !== []) {
                $joined = implode(' ', $preset['keywords']);

                if (str_contains($joined, $normalizedName) || str_contains($normalizedName, $joined)) {
                    $score += 3;
                }
            }

            if ($preset['category'] === $folder) {
                $score += 3;
            }

            if ($preset['category'] === 'general') {
                $score += 0.5;
            }

            $preset['score'] = round($score, 2);
        }
        unset($preset);

        usort($presets, static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return strcmp($a['name'], $b['name']);
            }

            return $b['score'] <=> $a['score'];
        });

        return array_slice($presets, 0, max(1, min(48, $limit)));
    }

    /**
     * Resuelve una clave de preset ("bebidas/limonada-natural.jpg") a una ruta
     * absoluta verificada. Devuelve null si la clave sale de la carpeta de
     * presets o el archivo no existe.
     */
    public function resolve(string $key): ?string
    {
        $key = str_replace('\\', '/', trim($key));

        if ($key === '' || str_contains($key, '..')) {
            return null;
        }

        $root = realpath(public_path(self::BASE_FOLDER));
        $candidate = public_path(self::BASE_FOLDER.'/'.$key);

        if ($root === false || ! is_file($candidate)) {
            return null;
        }

        $real = realpath($candidate);

        if ($real === false || ! str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
            return null;
        }

        $extension = strtolower(pathinfo($real, PATHINFO_EXTENSION));

        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return null;
        }

        return $real;
    }

    public function categoryFolder(?string $category): string
    {
        $normalized = trim($this->normalize((string) $category));

        if ($normalized === '') {
            return 'general';
        }

        foreach (self::CATEGORY_FOLDERS as $folder => $aliases) {
            if (in_array($normalized, $aliases, true)) {
                return $folder;
            }
        }

        foreach (self::CATEGORY_FOLDERS as $folder => $aliases) {
            foreach ($aliases as $alias) {
                if (str_contains($normalized, $alias)) {
                    return $folder;
                }
            }
        }

        return 'general';
    }

    /**
     * @return array{key: string, name: string, category: string, category_label: string, url: string, keywords: array<int, string>}
     */
    private function describe(string $relative, string $category, string $extension): array
    {
        $filename = basename($relative, '.'.$extension);
        $name = Str::of($filename)->replace(['-', '_'], ' ')->squish()->title()->toString();
        $keywords = $this->tokens($filename.' '.$category);

        return [
            'key' => $relative,
            'name' => $name,
            'category' => $category,
            'category_label' => Str::of($category)->replace(['-', '_'], ' ')->title()->toString(),
            'url' => asset(self::BASE_FOLDER.'/'.$relative),
            'keywords' => $keywords,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $value): array
    {
        $value = $this->normalize($value);
        $parts = preg_split('/[^a-z0-9]+/', $value) ?: [];

        $tokens = [];

        foreach ($parts as $part) {
            if (strlen($part) < 3 || in_array($part, self::STOPWORDS, true)) {
                continue;
            }

            $tokens[] = $part;
        }

        return array_values(array_unique($tokens));
    }

    private function normalize(string $value): string
    {
        return strtolower(Str::ascii(trim($value)));
    }
}
