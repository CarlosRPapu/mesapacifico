<?php

namespace App\Support;

class AssetVersion
{
    public static function url(string $path): string
    {
        $relative = ltrim($path, '/');
        $url = asset($relative);
        $fullPath = public_path($relative);

        if (! is_file($fullPath)) {
            return $url;
        }

        // Hash del contenido: cambia siempre que cambia el archivo, aunque el
        // despliegue conserve la fecha de modificación original (FTP/zip).
        $hash = @hash_file('sha256', $fullPath);

        if (is_string($hash) && $hash !== '') {
            return $url.'?v='.substr($hash, 0, 12);
        }

        $mtime = @filemtime($fullPath);

        return $mtime !== false ? $url.'?v='.$mtime : $url;
    }
}
