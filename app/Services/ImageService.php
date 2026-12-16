<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Guarda imágenes de productos en su almacenamiento aislado y las normaliza a
 * una proporción 4:3 uniforme (1200x900) con recorte centrado, sin estirarlas.
 *
 * La normalización usa Imagick o GD cuando están disponibles. Si ninguna
 * extensión de imagen está instalada, se conserva el archivo original (la UI
 * siempre recorta con object-fit: cover para que las miniaturas se vean
 * uniformes). Los presets ya vienen en 1200x900, así que elegirlos siempre deja
 * imágenes uniformes aunque no haya motor de imagen.
 */
class ImageService
{
    public const ACCEPTED_MIMES = 'image/jpeg,image/png,image/webp,image/gif,image/avif,image/heic,image/heif,image/bmp,image/tiff';

    public const TARGET_WIDTH = 1200;

    public const TARGET_HEIGHT = 900;

    public const QUALITY = 84;

    public function store(UploadedFile $file, string $folder): string
    {
        $folder = trim($folder, '/');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
        $name = uniqid('', true).'.'.$ext;
        $path = $file->storeAs($folder, $name, 'public');

        if (! $path) {
            throw new RuntimeException('No fue posible guardar la imagen.');
        }

        return $this->normalize($path, $folder);
    }

    /**
     * Copia un preset local al almacenamiento del restaurante. El archivo
     * original nunca se enlaza: se genera una copia independiente por plato.
     */
    public function storeFromPreset(string $absolutePath, string $folder): string
    {
        if (! is_file($absolutePath)) {
            throw new RuntimeException('La imagen seleccionada no está disponible.');
        }

        $folder = trim($folder, '/');
        $ext = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION) ?: 'jpg');
        $relative = $folder.'/'.uniqid('', true).'.'.$ext;
        $disk = Storage::disk('public');

        if (! $disk->directoryExists($folder)) {
            $disk->makeDirectory($folder);
        }

        $target = $disk->path($relative);

        if (! @copy($absolutePath, $target)) {
            $stream = @fopen($absolutePath, 'rb');

            if ($stream === false) {
                throw new RuntimeException('No fue posible copiar la imagen seleccionada.');
            }

            $disk->put($relative, $stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $this->normalize($relative, $folder);
    }

    private function normalize(string $path, string $folder): string
    {
        if (class_exists(\Imagick::class)) {
            return $this->normalizeWithImagick($path, $folder);
        }

        if (function_exists('imagecreatefromstring')) {
            return $this->normalizeWithGd($path, $folder);
        }

        return $path;
    }

    private function normalizeWithImagick(string $path, string $folder): string
    {
        try {
            $disk = Storage::disk('public');
            $source = $disk->path($path);
            $img = new \Imagick($source);
            $img->setIteratorIndex(0);

            if (method_exists($img, 'autoOrient')) {
                $img->autoOrient();
            }

            $this->cropToTargetRatio($img->getImageWidth(), $img->getImageHeight(), function (int $x, int $y, int $w, int $h) use ($img): void {
                $img->cropImage($w, $h, $x, $y);
                $img->setImagePage(0, 0, 0, 0);
            });

            $img->resizeImage(self::TARGET_WIDTH, self::TARGET_HEIGHT, \Imagick::FILTER_LANCZOS, 1);
            $img->setImageFormat('webp');
            $img->setImageCompressionQuality(self::QUALITY);

            $webp = $folder.'/'.pathinfo($path, PATHINFO_FILENAME).'.webp';
            $img->writeImage($disk->path($webp));
            $img->clear();

            if ($webp !== $path) {
                $disk->delete($path);
            }

            return $webp;
        } catch (\Throwable) {
            // Fallback seguro: se conserva el original; la UI recorta con CSS.
            return $path;
        }
    }

    private function normalizeWithGd(string $path, string $folder): string
    {
        try {
            $disk = Storage::disk('public');
            $source = $disk->path($path);

            if (! is_file($source)) {
                return $path;
            }

            $data = @file_get_contents($source);
            $image = $data !== false ? @imagecreatefromstring($data) : false;

            if ($image === false) {
                return $path;
            }

            $width = imagesx($image);
            $height = imagesy($image);

            $canvas = imagecreatetruecolor(self::TARGET_WIDTH, self::TARGET_HEIGHT);

            if ($canvas === false) {
                imagedestroy($image);

                return $path;
            }

            $this->cropToTargetRatio($width, $height, function (int $x, int $y, int $w, int $h) use ($image, $canvas): void {
                imagecopyresampled($canvas, $image, 0, 0, $x, $y, self::TARGET_WIDTH, self::TARGET_HEIGHT, $w, $h);
            });

            $base = $folder.'/'.pathinfo($path, PATHINFO_FILENAME);

            if (function_exists('imagewebp')) {
                $output = $base.'.webp';
                @imagewebp($canvas, $disk->path($output), self::QUALITY);
            } else {
                $output = $base.'.jpg';
                @imagejpeg($canvas, $disk->path($output), self::QUALITY);
            }

            imagedestroy($canvas);
            imagedestroy($image);

            if ($output !== $path) {
                $disk->delete($path);
            }

            return $output;
        } catch (\Throwable) {
            return $path;
        }
    }

    /**
     * Calcula el recorte central que respeta la proporción objetivo (4:3).
     *
     * @param  callable(int, int, int, int): void  $crop
     */
    private function cropToTargetRatio(int $width, int $height, callable $crop): void
    {
        if ($width <= 0 || $height <= 0) {
            return;
        }

        $targetRatio = self::TARGET_WIDTH / self::TARGET_HEIGHT;
        $ratio = $width / $height;

        if ($ratio > $targetRatio) {
            $cropHeight = $height;
            $cropWidth = (int) round($height * $targetRatio);
            $x = (int) round(($width - $cropWidth) / 2);
            $y = 0;
        } else {
            $cropWidth = $width;
            $cropHeight = (int) round($width / $targetRatio);
            $x = 0;
            $y = (int) round(($height - $cropHeight) / 2);
        }

        $crop($x, $y, max(1, $cropWidth), max(1, $cropHeight));
    }
}
