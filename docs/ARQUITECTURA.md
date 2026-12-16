# Arquitectura funcional

## Producto restaurante

Flujo del consumidor:

`NFC/QR de mesa -> menú público -> carrito -> pedido -> seguimiento en tiempo real`

Flujo del restaurante:

`PWA instalada -> login inicial -> PIN diario -> Inicio / Pedidos / Menú / Ventas / Más`

El consumidor no instala ninguna aplicación. La PWA es exclusiva para el personal del restaurante.

## Módulos incluidos en el MVP

- Negocios y restaurantes multi-tenant mediante `business_id` / `restaurant_id`.
- Menú público oscuro y responsive.
- Categorías y productos con fotos normalizadas visualmente mediante marcos fijos y `object-fit: cover`.
- Disponibilidad / agotado.
- Tiempo de preparación por producto.
- Mesas con enlaces dinámicos NFC y QR.
- Carrito y pedidos.
- ETA sugerido y ajuste manual por el restaurante.
- Seguimiento del pedido.
- PWA del restaurante con PIN.
- Web Push para nuevos pedidos y sondeo de respaldo.
- Roles: propietario, caja, mesero y cocina.
- Estadísticas de ventas con porcentajes.
- Suscripciones mensual / trimestral y prueba de 7 días.
- NFC de reseñas para cualquier negocio, independiente del módulo restaurante.
- Panel general para administrar negocios, suscripciones y enlaces.

## Preparado para crecer

Las tablas y relaciones separan negocio, restaurante, productos, mesas, pedidos, pagos, suscripciones, visitas y enlaces inteligentes. Esto permite incorporar posteriormente inventario, reservas, domicilios, caja, fidelización, promociones, facturación y módulos para otros tipos de negocio sin reemplazar el núcleo.

## Referencia visual

`docs/diseno-menu-oscuro.png` contiene la referencia aprobada para el menú del consumidor. La interfaz implementada utiliza la misma dirección: fondo oscuro, verde petróleo, acentos dorados, fotografía gastronómica protagonista y componentes alineados.
