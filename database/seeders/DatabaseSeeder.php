<?php

namespace Database\Seeders;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\RestaurantTable;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use App\Models\WhatsappSession;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 0. Catálogo de planes editables desde root
        $this->call(PlanSeeder::class);

        // 1. Usuario Superadmin
        User::updateOrCreate(
            ['email' => 'admin@demo.test'],
            [
                'name' => 'Administrador General',
                'password' => Hash::make('Cambiar123!'),
                'pin_hash' => Hash::make('1234'),
                'role' => 'superadmin',
                'active' => true,
            ]
        );

        // 2. Negocio y Restaurante (con ajustes de WhatsApp y Delivery)
        $business = Business::firstOrCreate(
            ['slug' => 'el-pacifico'],
            [
                'name' => 'El Pacífico',
                'type' => 'restaurant',
                'logo_path' => 'demo/logo.png',
                'google_review_url' => 'https://www.google.com/',
                'active' => true,
            ]
        );

        $restaurant = $business->restaurant()->firstOrCreate(
            [],
            [
                'description' => 'Sabores del Pacífico, preparados para compartir.',
                'phone' => '3000000000',
                'whatsapp' => '573000000000',
                'whatsapp_provider' => 'evolution',
                'whatsapp_config' => json_encode(['instance_name' => 'pacifico_main', 'api_key' => 'demo_key_123']),
                'delivery_paused' => false,
                'base_prep_minutes' => 20,
                'address' => 'Tumaco, Nariño',
                'status' => 'open',
                'cover_path' => 'demo/cover.jpg',
            ]
        );

        User::updateOrCreate(
            ['email' => 'restaurante@demo.test'],
            [
                'business_id' => $business->id,
                'name' => 'Propietario Demo',
                'password' => Hash::make('Demo12345!'),
                'pin_hash' => Hash::make('2468'),
                'role' => 'owner',
                'active' => true,
            ]
        );

        // 3. Zonas de Reparto (Zones)
        $zonesData = [
            ['name' => 'Centro', 'delivery_fee' => 4000.00, 'estimated_minutes' => 25],
            ['name' => 'Norte / Urbanización', 'delivery_fee' => 6000.00, 'estimated_minutes' => 35],
            ['name' => 'Zona Sur', 'delivery_fee' => 5000.00, 'estimated_minutes' => 30],
        ];
        $zones = [];
        foreach ($zonesData as $z) {
            $zones[] = Zone::firstOrCreate(
                ['restaurant_id' => $restaurant->id, 'name' => $z['name']],
                [
                    'delivery_fee' => $z['delivery_fee'],
                    'estimated_minutes' => $z['estimated_minutes'],
                    'active' => true,
                ]
            );
        }

        // 4. Categorías y Productos (con stock y is_sold_out)
        $cats = [];
        foreach (['Mariscos', 'Pescados', 'Bebidas', 'Postres'] as $i => $name) {
            $cats[$name] = $restaurant->categories()->firstOrCreate(
                ['name' => $name],
                ['sort_order' => $i + 1]
            );
        }

        $products = [
            ['Encocado de camarón', 'Mariscos', 28000, 'Camarones en salsa cremosa de coco, hierbas y sabor del Pacífico.', 18, 'demo/encocado.jpg', true, 15],
            ['Ceviche mixto', 'Mariscos', 24000, 'Camarón, pescado y calamar en leche de tigre con ingredientes frescos.', 12, 'demo/ceviche.jpg', true, 20],
            ['Pargo frito', 'Pescados', 32000, 'Pargo entero acompañado de patacones y ensalada.', 22, 'demo/pargo.jpg', true, 10],
            ['Arroz marinero', 'Mariscos', 30000, 'Arroz con mariscos, vegetales y sazón de la casa.', 25, 'demo/arroz.jpg', false, 8],
            ['Limonada natural', 'Bebidas', 8000, 'Refrescante limonada preparada al momento.', 5, 'demo/limonada.jpg', false, null],
            ['Torta de chocolate', 'Postres', 12000, 'Porción de torta de chocolate suave y cremosa.', 8, 'demo/torta.jpg', false, 5],
        ];

        foreach ($products as $i => $x) {
            Product::updateOrCreate(
                ['restaurant_id' => $restaurant->id, 'name' => $x[0]],
                [
                    'category_id' => $cats[$x[1]]->id,
                    'price' => $x[2],
                    'description' => $x[3],
                    'prep_minutes' => $x[4],
                    'image_path' => $x[5],
                    'featured' => $x[6],
                    'available' => true,
                    'is_sold_out' => false,
                    'stock' => $x[7],
                    'sort_order' => $i + 1,
                ]
            );
        }

        // 5. Mesas de Restaurante (con token UUID para QR/NFC) y Smart Links
        for ($i = 1; $i <= 6; $i++) {
            $table = RestaurantTable::firstOrCreate(
                ['restaurant_id' => $restaurant->id, 'name' => 'Mesa ' . $i],
                [
                    'code' => Str::upper(Str::random(10)),
                    'token' => (string) Str::uuid(),
                    'active' => true,
                ]
            );

            $business->smartLinks()->firstOrCreate(
                ['restaurant_table_id' => $table->id, 'type' => 'menu'],
                [
                    'restaurant_id' => $restaurant->id,
                    'code' => Str::lower(Str::random(12)),
                    'active' => true,
                ]
            );
        }

        $business->smartLinks()->firstOrCreate(
            ['type' => 'review'],
            [
                'restaurant_id' => $restaurant->id,
                'code' => Str::lower(Str::random(12)),
                'destination_url' => 'https://www.google.com/',
                'active' => true,
            ]
        );

        // 6. Sesiones de WhatsApp de prueba
        WhatsappSession::firstOrCreate(
            ['restaurant_id' => $restaurant->id, 'phone' => '+573111234567'],
            [
                'state' => 'waiting_zone',
                'cart_data' => json_encode([
                    'items' => [['product_id' => 1, 'quantity' => 2]],
                    'zone_id' => $zones[0]->id ?? null,
                ]),
                'last_message_id' => 'MSG-DEMO-001',
                'last_interaction_at' => now(),
            ]
        );

        // 7. Suscripción
        Subscription::firstOrCreate(
            ['business_id' => $business->id],
            [
                'plan_name' => 'Restaurante Lanzamiento',
                'billing_cycle' => 'quarterly',
                'amount' => 90000,
                'starts_at' => today(),
                'ends_at' => today()->addMonths(3),
                'status' => 'active',
            ]
        );

        // 8. Órdenes históricas con la nueva estructura (order_type, source, tracking_token, etc.)
        $menu = $restaurant->products()->get();
        foreach (range(0, 13) as $daysAgo) {
            foreach (range(1, 3 + ($daysAgo % 3)) as $n) {
                $product = $menu[($daysAgo + $n) % $menu->count()];
                $qty = 1 + (($daysAgo + $n) % 2);
                $time = now()->subDays($daysAgo)->setTime(12 + (($n + $daysAgo) % 8), 10 + ($n * 7) % 45);
                $isDelivery = ($n % 2 == 0);
                $zone = $isDelivery ? $zones[array_rand($zones)] : null;
                $deliveryFee = $zone ? $zone->delivery_fee : 0;
                $subtotal = $product->price * $qty;
                $total = $subtotal + $deliveryFee;

                $order = Order::create([
                    'restaurant_id' => $restaurant->id,
                    'restaurant_table_id' => $isDelivery ? null : $restaurant->tables()->inRandomOrder()->value('id'),
                    'zone_id' => $zone?->id,
                    'order_number' => 'P' . $time->format('ymd') . '-' . strtoupper(Str::random(5)),
                    'tracking_token' => (string) Str::uuid(),
                    'order_type' => $isDelivery ? 'delivery' : 'dine_in',
                    'source' => 'web',
                    'status' => 'completed',
                    'payment_status' => 'paid',
                    'customer_name' => $isDelivery ? 'Cliente Demo ' . $n : null,
                    'customer_phone' => $isDelivery ? '300123456' . $n : null,
                    'customer_address' => $isDelivery ? 'Calle Falsa # 123 - Barrio ' . $zone?->name : null,
                    'subtotal' => $subtotal,
                    'delivery_fee' => $deliveryFee,
                    'total' => $total,
                    'estimated_minutes' => 30,
                    'accepted_at' => $time->copy()->addMinutes(1),
                    'preparing_at' => $time->copy()->addMinutes(2),
                    'ready_at' => $time->copy()->addMinutes(18),
                    'delivered_at' => $time->copy()->addMinutes(25),
                    'paid_at' => $time->copy()->addMinutes(21),
                    'created_at' => $time,
                    'updated_at' => $time->copy()->addMinutes(25),
                ]);

                $order->items()->create([
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'unit_price' => $product->price,
                    'quantity' => $qty,
                    'subtotal' => $subtotal,
                    'notes' => 'Sin ají',
                ]);
            }
        }

        // 9. Negocio de prueba adicional (General / Barbería)
        $general = Business::firstOrCreate(
            ['slug' => 'barberia-demo'],
            [
                'name' => 'Barbería Demo',
                'type' => 'general',
                'google_review_url' => 'https://www.google.com/',
                'active' => true,
            ]
        );
        $general->smartLinks()->firstOrCreate(
            ['type' => 'review'],
            [
                'code' => Str::lower(Str::random(12)),
                'destination_url' => 'https://www.google.com/',
                'active' => true,
            ]
        );
    }
}