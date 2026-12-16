# Edición compatible con PHP 8.2.12

Esta edición conserva las funciones del MVP original, pero cambia la base a **Laravel 12** para que puedas instalarla con tu PHP actual **8.2.12**.

admin@demo.test
Cambiar123!

Restaurante

restaurante@demo.test
Demo12345!

PIN:

2468

## Cambios de compatibilidad

- `php`: `^8.2`
- `laravel/framework`: `^12.0`
- `laravel/tinker`: `^2.10.1`
- `laravel/pint`: `^1.24`
- `phpunit/phpunit`: `^11.5.50`
- Composer simula la plataforma `PHP 8.2.12` para evitar que una actualización seleccione dependencias que exijan PHP 8.3+.
- Web Push y generación QR se mantienen.

## Primera instalación

En CMD, dentro del proyecto:

```bat
php -v
composer install
copy .env.example .env
php artisan key:generate
```

Configura MySQL en `.env` y luego:

```bat
php artisan migrate --seed
php artisan storage:link
php artisan webpush:vapid
php artisan serve
```

Si `php -v` muestra `PHP 8.2.12`, esta edición es la correcta.

## Importante

No ejecutes `composer create-project`: el proyecto ya está creado. `composer install` descargará `vendor/` y las dependencias definidas en `composer.json`.
