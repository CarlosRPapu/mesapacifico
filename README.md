# Phygital Restaurante — Laravel 12 / PHP 8.2.12

MVP listo para desplegar de la plataforma conversada: **NFC/QR → menú oscuro → pedido por mesa → seguimiento → PWA del restaurante → ventas y porcentajes → NFC de reseñas para cualquier negocio**.

## Incluido

- Menú público oscuro, responsive y sin instalación para el consumidor.
- Imágenes alineadas con marcos de relación fija y `object-fit: cover`; se aceptan JPEG, PNG, WebP, GIF, AVIF, HEIC/HEIF, BMP y TIFF. Si el servidor tiene ImageMagick, se normalizan automáticamente a WebP cuando es posible.
- Categorías, productos, disponibilidad/agotado, fotos, precio y tiempo de preparación.
- NFC y QR dinámicos por mesa usando enlaces cortos propios.
- Sesión de mesa con vencimiento de 2 horas; un menú abierto directamente puede consultarse, pero no enviar un pedido sin haber entrado por el NFC/QR de una mesa.
- Carrito y observaciones por producto.
- ETA sugerido por plato, cantidad y carga de pedidos activos; el restaurante puede ajustarlo.
- Seguimiento del cliente: enviado → aceptado → preparación → listo → entregado, con tiempo restante aproximado que se actualiza y termina antes si cocina marca el pedido como listo.
- PWA exclusiva para el restaurante, con acceso por contraseña inicial y PIN de 4 dígitos para la jornada.
- Avisos Web Push con VAPID y sonido/sondeo como respaldo mientras la pantalla de pedidos está abierta.
- Roles: propietario, caja, mesero y cocina.
- Estadísticas con porcentajes: ventas, pedidos, promedio, productos, categorías, horas fuertes, NFC vs QR y tiempos de preparación, con filtros Hoy / Semana / Mes / Fechas.
- Planes mensual / trimestral y prueba de 7 días administrables desde el panel general.
- NFC de reseñas independiente para cualquier tipo de negocio.
- QR SVG generado por el propio servidor.
- Panel de administración general para registrar negocios, pruebas, suscripciones y enlaces de reseñas.

## Requisitos recomendados

- PHP **8.2.12 o superior**. Esta edición usa Laravel 12 para funcionar directamente con tu XAMPP actual.
- MySQL 8 / MariaDB compatible.
- Composer 2.
- Extensiones: mbstring, openssl, fileinfo, PDO MySQL. Recomendado: **Imagick** para convertir HEIC/HEIF/AVIF/TIFF a WebP; GD también es útil.
- HTTPS obligatorio en producción para instalación PWA y Web Push.

## Instalación local / servidor

```bash
cp .env.example .env
composer install
php artisan key:generate
```

Edita `.env` con dominio y MySQL. Luego:

```bash
php artisan migrate --seed
php artisan storage:link
php artisan webpush:vapid
php artisan optimize
```

El comando `webpush:vapid` genera `VAPID_PUBLIC_KEY` y `VAPID_PRIVATE_KEY`. Mantén esas claves sin cambios después de que los dispositivos se suscriban a notificaciones.

## Credenciales demo del seeder

### Administrador general
- Correo: `admin@demo.test`
- Contraseña: `Cambiar123!`

### Restaurante demo
 email: demo.restaurante@example.com
- contraseña: Demo12345!
- PIN: 1234

**Cámbialas antes de producción.**

Rol	Email	Contraseña	PIN
Superadmin	admin@demo.test	Cambiar123!	1234
Owner · El Pacífico	restaurante@demo.test	Demo12345!	2468
Owner · Restaurante Demo	demo.restaurante@example.com	Demo12345!	1234

## Flujo NFC / QR

Cada mesa tiene un `smart_link` único.

- Programa la etiqueta NFC con: `https://tudominio.com/l/CODIGO?via=nfc`
- El QR generado por la aplicación apunta al mismo código con `?via=qr`.
- El sistema registra el canal, identifica la mesa y mantiene ese contexto durante 2 horas.

En **Más → Mesas** puedes probar el enlace NFC y abrir el QR de cada mesa.

## NFC de reseñas

Desde el panel general:

1. Crea un negocio tipo `general` o usa un restaurante existente.
2. Pega su URL oficial para dejar una reseña en Google.
3. Crea el enlace.
4. Programa el NFC con la URL indicada por el panel.
5. Usa el QR SVG si quieres imprimir también un respaldo QR.

No exige que ese negocio use el sistema de restaurante.

## Imágenes y alineación

La interfaz usa marcos visuales constantes. La imagen original puede ser vertical, horizontal o cuadrada; no cambia el tamaño del componente. En pantalla siempre se muestra recortada proporcionalmente, sin deformación.

Para cumplir de forma amplia con HEIC/HEIF/TIFF y formatos que el navegador no puede mostrar directamente, habilita **ImageMagick + codecs HEIC/AVIF/WebP** en el hosting. El servicio `App\Services\ImageService` intenta convertir automáticamente a WebP. Si ImageMagick no está disponible, conserva el original.

## Hostinger / hosting compartido

La carpeta pública del dominio debe apuntar a `public/`. Si el panel no permite cambiar el document root, mueve **solo el contenido de `public/`** a `public_html/` y ajusta en `index.php` las rutas a `vendor/autoload.php` y `bootstrap/app.php` según la ubicación real del proyecto.

Después del despliegue:

```bash
php artisan storage:link
php artisan migrate --force
php artisan optimize
```

Asegúrate de que `storage/` y `bootstrap/cache/` tengan permisos de escritura.

## Producción

En `.env`:

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://tu-dominio.com
SESSION_SECURE_COOKIE=true
```

No dejes datos de demostración en una instalación real. Puedes ejecutar migraciones sin `--seed` y crear el administrador mediante un seeder propio o Tinker.

## Estructura para crecer

El núcleo está separado en negocios, restaurantes, mesas, enlaces inteligentes, productos, pedidos, pagos y suscripciones. Esto permite añadir después inventario, reservas, domicilios, fidelización, caja, facturación o módulos para otros tipos de negocio sin rehacer el modelo principal.
