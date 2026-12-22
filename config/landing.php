<?php

return [
    // Planes que se muestran en la landing (el orden define las columnas).
    // Si la base de datos tiene el plan activo, se usan sus precios y features;
    // si no existe o la tabla está vacía, se usa la copia de respaldo de abajo.
    'featured_plans' => ['normal', 'ia', 'full'],

    'popular_plan' => 'ia',

    'trial_days' => 15,

    // Copia comercial de los planes. Precios, límites y capacidades
    // autoritativas viven en config/mesa_pacifico_plans.php.
    'plans' => [
        'piloto' => [
            'tagline' => 'Prueba la operación completa durante 15 días, con IA y alertas activas.',
            'badge' => null,
            'cta' => 'Probar 15 días gratis',
            'features' => [
                'Prueba gratis por 15 días',
                'Bot de WhatsApp con IA',
                'Hasta 3 usuarios',
                'Menú web/QR y domicilios',
                '1 sede y 1 instancia de WhatsApp',
                'Alertas de comprobantes de pago',
            ],
            'discounts' => [
                'monthly' => 0,
                'quarterly' => 0,
                'semiannual' => 0,
            ],
        ],
        'normal' => [
            'tagline' => 'Para digitalizar tu carta, recibir pedidos web y despachar comandas.',
            'badge' => null,
            'cta' => 'Elegir Plan Normal',
            'features' => [
                'Menú web/QR y domicilios web',
                'Hasta 2 usuarios',
                '1 sede',
                'Sin bot de WhatsApp con IA',
                'Sin alertas automáticas de comprobantes',
            ],
            'discounts' => [
                'monthly' => 0,
                'quarterly' => 10,
                'semiannual' => 20,
            ],
        ],
        'ia' => [
            'tagline' => 'Carta, cocina y WhatsApp con IA para equipos que quieren responder rápido.',
            'badge' => 'Más popular',
            'cta' => 'Elegir Plan IA',
            'features' => [
                'Todo el Plan Normal',
                'Asistente de WhatsApp con IA (Evolution API)',
                '1 instancia de WhatsApp',
                'Recepción de comprobantes y alertas automáticas',
                'Hasta 5 usuarios',
            ],
            'discounts' => [
                'monthly' => 0,
                'quarterly' => 10,
                'semiannual' => 20,
            ],
        ],
        'full' => [
            'tagline' => 'Para operaciones con varias sedes, instancias y usuarios ilimitados.',
            'badge' => null,
            'cta' => 'Elegir Plan Full',
            'features' => [
                'Todo el Plan IA',
                'Múltiples sedes/instancias',
                'Usuarios ilimitados',
            ],
            'discounts' => [
                'monthly' => 0,
                'quarterly' => 10,
                'semiannual' => 20,
            ],
        ],
    ],

    'features' => [
        [
            'icon' => 'qr',
            'title' => 'Menú QR y NFC por mesa',
            'description' => 'Cada mesa abre tu carta al instante con un enlace inteligente, sin descargar apps ni pedir datos al cliente.',
        ],
        [
            'icon' => 'rounds',
            'title' => 'Pedidos y rondas por mesa',
            'description' => 'Los clientes piden desde su móvil y cada ronda llega ordenada a cocina, con seguimiento de estado en tiempo real.',
        ],
        [
            'icon' => 'kds',
            'title' => 'KDS de cocina incluido',
            'description' => 'Comandas claras en pantalla, con tiempos, confirmación de rondas y opción de imprimir cuando lo necesites.',
        ],
        [
            'icon' => 'delivery',
            'title' => 'Domicilios con zonas',
            'description' => 'Define zonas y tarifas, recibe la ubicación del cliente y sigue el pedido desde la cocina hasta la entrega.',
        ],
        [
            'icon' => 'whatsapp',
            'title' => 'WhatsApp con IA',
            'description' => 'Tu asistente responde dudas, toma pedidos y recibe comprobantes sin que tengas que vigilar el chat todo el día.',
        ],
        [
            'icon' => 'menu',
            'title' => 'Carta, combos y promociones',
            'description' => 'Organiza categorías, arma combos, marca agotados del día y publica promociones desde un solo panel.',
        ],
    ],

    'steps' => [
        [
            'title' => 'Carga tu carta',
            'description' => 'Sube tus platos, precios y categorías. Puedes importar tu menú desde texto o empezar desde cero en minutos.',
        ],
        [
            'title' => 'Publica tus mesas',
            'description' => 'Genera enlaces QR y NFC para cada mesa, domicilios y reseñas. Tus clientes escanean o acercan el móvil y listo.',
        ],
        [
            'title' => 'Opera desde el panel',
            'description' => 'Recibe rondas en el KDS, imprime tickets si lo prefieres y controla pedidos, ventas y cierres en tiempo real.',
        ],
    ],

    'faqs' => [
        [
            'question' => '¿Necesito una impresora especial para las comandas?',
            'answer' => 'No. Puedes operar solo con la pantalla KDS o imprimir el ticket desde el navegador en formato de 58 mm, 80 mm o A4 según tu impresora. No dependemos de hardware propietario ni de una marca específica.',
        ],
        [
            'question' => '¿Cómo funcionan el QR y el NFC en las mesas?',
            'answer' => 'Cada mesa tiene un enlace inteligente. El cliente escanea el QR o acerca su móvil a la tarjeta NFC y abre tu carta al instante, sin instalar aplicaciones. Si reorganizas las mesas, reasignas el enlace sin perder el historial.',
        ],
        [
            'question' => '¿Los mensajes de WhatsApp y las notificaciones están incluidos?',
            'answer' => 'El asistente de WhatsApp con IA está incluido en los planes IA y Full. En todos los planes tienes KDS, tablero de pedidos y notificaciones del panel. El Plan Normal cubre menú web/QR, domicilios web y comandas, sin bot de WhatsApp.',
        ],
        [
            'question' => '¿Cobran comisión por cada pedido?',
            'answer' => 'No. Pagas solo la tarifa fija de tu plan según el ciclo que elijas (mensual, trimestral o semestral). Tus ventas, domicilios y propinas son tuyos: 0% de comisión por pedido.',
        ],
        [
            'question' => '¿Puedo cambiar de plan o de ciclo cuando quiera?',
            'answer' => 'Sí. Puedes pasar de mensual a trimestral o semestral para aprovechar el descuento, o subir de plan cuando tu operación lo necesite. El cambio aplica en tu siguiente renovación y conservas tu carta, mesas e historial.',
        ],
        [
            'question' => '¿Puedo probar antes de pagar?',
            'answer' => 'Sí. El Plan Piloto te da 15 días de prueba con bot de WhatsApp con IA, hasta 5 usuarios, menú web/QR y domicilios. Al terminar decides si continúas con el plan que mejor se ajuste a tu restaurante.',
        ],
    ],
];
