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

## Actualizaciones y caché (sin purgar a mano)

- Los CSS y JS se cargan con ?v=<hash sha256 del contenido> (@assetv). Si cambia el archivo, cambia la URL aunque el hosting conserve la fecha de modificación.
- El service worker (public/sw.js) usa **red primero** para HTML público, landing, solicitud de planes, catálogo, CSS, JS y fotos de /storage/; las páginas privadas (/app, /admin, /login, /pin) nunca se cachean. Al desplegar una versión nueva de sw.js, skipWaiting() + clients.claim() activan el nuevo worker y ctivate borra las cachés anteriores (mesapacifico-*).
- pwa.js registra el worker con updateViaCache: 'none' y vuelve a buscar actualizaciones al cargar, al volver a la pestaña (isibilitychange) y al recuperar conexión.
- Las respuestas HTML se envían con Cache-Control: no-cache, no-store, must-revalidate para que navegadores y cachés de página no sirvan una vista antigua tras el despliegue.
- public/.htaccess marca sw.js y manifest.webmanifest como 
o-cache. Si en Hostinger usas public_html, aplica ese bloque <FilesMatch> una sola vez en el .htaccess de public_html (el resto del despliegue no necesita purgas manuales).
- deploy.sh ya ejecuta php artisan optimize:clear y luego php artisan optimize después de actualizar código y assets, por lo que config, rutas y vistas compiladas se regeneran automáticamente. Si subes por FTP/Git sin deploy.sh, ejecuta una vez tras subir: php artisan migrate --force && php artisan optimize:clear && php artisan optimize.
- No hace falta limpiar la caché de Hostinger/LiteSpeed para que los dispositivos reciban la nueva versión; si tienes una CDN externa con caché de página HTML activada, esa capa debe respetar los encabezados 
o-store o desactivarse para el dominio de la app.
## Correo, recuperación de contraseña y cambio de cuenta

- Configura el correo saliente real en `.env` (por ejemplo SMTP de Hostinger):
  `MAIL_MAILER=smtp`, `MAIL_HOST=smtp.hostinger.com`, `MAIL_PORT=465`, `MAIL_SCHEME=smtps`, `MAIL_USERNAME=tu-correo@tudominio.com`, `MAIL_PASSWORD=...` y `MAIL_FROM_ADDRESS=tu-correo@tudominio.com`.
- Cada usuario (superadmin, dueño, cajero, mesero, cocina, domiciliario) puede entrar a `/cuenta` para cambiar su correo y contraseña con confirmación de la contraseña actual.
- Si olvida la contraseña, desde `/login` → “¿Olvidaste tu contraseña?” se envía un enlace de recuperación al correo de la cuenta (vence en 60 minutos). En desarrollo con `MAIL_MAILER=log` el enlace queda en `storage/logs/mail.log`.