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

## Operación diaria del restaurante

- Menú del personal: dueño, caja y mesero consultan la carta; el mesero puede enviar una comanda a una mesa activa. La comanda del personal se confirma automáticamente y queda visible en cocina sin un paso adicional de aceptación.
- Pedidos: el tablero y el detalle muestran acciones según el estado y el rol. Un pedido aceptado se presenta como "En preparación" y su siguiente acción es "Marcar listo"; no se repite una acción para volver a marcar "En preparación".
- Cocina (KDS): cocina, meseros, caja y dueño siguen las rondas activas; la cuenta de mesa resume rondas e importes solo para roles con permiso financiero.
- Cierre: dueño y caja consultan el resumen del día, revisan pedidos pendientes y pueden reactivar platos agotados.
- Promociones y combos: son administrados por el dueño y se enlazan desde el menú y desde "Más".

## Preparado para crecer

Las tablas y relaciones separan negocio, restaurante, productos, mesas, pedidos, pagos, suscripciones, visitas y enlaces inteligentes. Esto permite incorporar posteriormente inventario, reservas, domicilios, caja, fidelización, promociones, facturación y módulos para otros tipos de negocio sin reemplazar el núcleo.

## Referencia visual

`docs/diseno-menu-oscuro.png` contiene la referencia aprobada para el menú del consumidor. La interfaz implementada utiliza la misma dirección: fondo oscuro, verde petróleo, acentos dorados, fotografía gastronómica protagonista y componentes alineados.
