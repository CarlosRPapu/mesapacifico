# Despliegue en Hostinger

## Requisitos

- PHP 8.2.12 o superior. Esta edición está fijada a compatibilidad con PHP 8.2.12 y Laravel 12.
- MySQL 8 o MariaDB compatible.
- Composer 2.
- HTTPS.
- Extensiones PHP habituales de Laravel: mbstring, openssl, fileinfo y PDO MySQL.
- Recomendado: ImageMagick/Imagick con soporte HEIC/HEIF/AVIF/WebP/TIFF para convertir formatos de imagen no nativos del navegador a WebP.

## 1. Preparar el proyecto

```bash
cp .env.example .env
composer install --no-dev --optimize-autoloader
php artisan key:generate
```

Configura en `.env` el dominio, base de datos y correo.

## 2. Base de datos

```bash
php artisan migrate --force
```

Para cargar el restaurante de demostración y revisar el diseño:

```bash
php artisan db:seed --force
```

No ejecutes el seeder de demostración en la instalación final si ya vas a cargar clientes reales.

## 3. Archivos públicos

```bash
php artisan storage:link
```

El document root del dominio debe apuntar a la carpeta `public/`.

Si el hosting obliga a usar `public_html`, coloca allí el contenido de `public/` y ajusta las dos rutas de `public/index.php` para que apunten a `vendor/autoload.php` y `bootstrap/app.php` en la ubicación real del proyecto.

## 4. Notificaciones de pedidos

```bash
php artisan webpush:vapid
```

Copia las claves generadas a `VAPID_PUBLIC_KEY` y `VAPID_PRIVATE_KEY`. No las cambies después de que los dispositivos se hayan suscrito.

La PWA y Web Push requieren HTTPS en producción.

## 5. Optimización

```bash
php artisan optimize
```

Asegura permisos de escritura para `storage/` y `bootstrap/cache/`.

## 6. Producción

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://tu-dominio.com
SESSION_SECURE_COOKIE=true
```

Cambia inmediatamente las credenciales de demostración si ejecutaste `db:seed`.
