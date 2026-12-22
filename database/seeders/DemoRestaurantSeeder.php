<?php

namespace Database\Seeders;

use App\Models\Business;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoRestaurantSeeder extends Seeder
{
    public const DEMO_EMAIL = 'demo.restaurante@example.com';

    public const DEMO_PASSWORD = 'Demo12345!';

    public const DEMO_PIN = '1234';

    public const BUSINESS_SLUG = 'restaurante-demo';

    public function run(): void
    {
        $business = Business::updateOrCreate(
            ['slug' => self::BUSINESS_SLUG],
            [
                'name' => 'Restaurante Demo',
                'type' => 'restaurant',
                'logo_path' => 'demo/restaurante-demo-logo.png',
                'google_review_url' => 'https://www.google.com/',
                'active' => true,
            ]
        );

        $restaurant = Restaurant::updateOrCreate(
            ['business_id' => $business->id],
            [
                'description' => 'Restaurante demo multi-comercio para probar la página.',
                'phone' => '3001234567',
                'whatsapp' => '573001234567',
                'whatsapp_provider' => 'evolution',
                'whatsapp_config' => [
                    'instance_name' => 'restaurante_demo',
                    'api_key' => 'demo_key_'.$business->id,
                ],
                'delivery_paused' => false,
                'base_prep_minutes' => 15,
                'address' => 'Calle Demo 123',
                'maps_url' => 'https://www.google.com/maps/search/?api=1&query=Calle+Demo+123',
                'instagram' => 'https://instagram.com/restaurantedemo',
                'status' => 'open',
                'cover_path' => 'demo/restaurante-demo-cover.jpg',
            ]
        );

        User::updateOrCreate(
            ['email' => self::DEMO_EMAIL],
            [
                'business_id' => $business->id,
                'name' => 'Propietario Demo',
                'password' => Hash::make(self::DEMO_PASSWORD),
                'pin_hash' => Hash::make(self::DEMO_PIN),
                'role' => 'owner',
                'active' => true,
            ]
        );

        Subscription::firstOrCreate(
            ['business_id' => $business->id],
            [
                'plan_name' => 'Demo',
                'billing_cycle' => 'monthly',
                'amount' => 0,
                'starts_at' => today(),
                'ends_at' => today()->addMonth(),
                'status' => 'active',
            ]
        );

        $categories = [];
        foreach (['Entradas', 'Platos', 'Bebidas', 'Postres'] as $i => $name) {
            $categories[$name] = $restaurant->categories()->firstOrCreate(
                ['name' => $name],
                ['sort_order' => $i + 1, 'active' => true]
            );
        }

        $products = [
            ['Causa limeña', 'Entradas', 12000, 'Papa amarilla, pollo y mayonesa.', 10, null],
            ['Ceviche clásico', 'Platos', 28000, 'Pescado fresco, limón, cilantro y cebolla.', 12, 50],
            ['Lomo saltado', 'Platos', 26000, 'Carne, tomate, cebolla, papa frita y arroz.', 15, 40],
            ['Ají de gallina', 'Platos', 24000, 'Pollo, ají amarillo, nueces y pan.', 15, 30],
            ['Gaseosa 500ml', 'Bebidas', 5000, 'Refresco embotellado.', 0, null],
            ['Limonada', 'Bebidas', 7000, 'Limonada natural.', 5, null],
            ['Pie de limón', 'Postres', 11000, 'Postre cremoso de limón.', 8, 25],
        ];

        foreach ($products as $i => $p) {
            Product::updateOrCreate(
                ['restaurant_id' => $restaurant->id, 'name' => $p[0]],
                [
                    'category_id' => $categories[$p[1]]->id,
                    'description' => $p[3],
                    'price' => $p[2],
                    'prep_minutes' => $p[4],
                    'image_path' => null,
                    'available' => true,
                    'is_sold_out' => false,
                    'stock' => $p[5],
                    'featured' => $i < 2,
                    'sort_order' => $i + 1,
                ]
            );
        }

        foreach (['Mesa 1', 'Mesa 2', 'Mesa 3', 'Mesa 4'] as $i => $name) {
            $table = RestaurantTable::firstOrCreate(
                ['restaurant_id' => $restaurant->id, 'name' => $name],
                [
                    'code' => 'M'.($i + 1),
                    'token' => 'demo-mesa-'.($i + 1),
                    'active' => true,
                ]
            );

            if (! $table->smartLink()->exists()) {
                do {
                    $code = strtolower(\Illuminate\Support\Str::random(12));
                } while (\App\Models\SmartLink::where('code', $code)->exists());

                $business->smartLinks()->create([
                    'restaurant_id' => $restaurant->id,
                    'restaurant_table_id' => $table->id,
                    'type' => 'menu',
                    'code' => $code,
                ]);
            }
        }

        $zones = [
            ['Centro', 4000, 25],
            ['Norte', 6000, 35],
            ['Sur', 5000, 30],
        ];

        foreach ($zones as $z) {
            Zone::firstOrCreate(
                ['restaurant_id' => $restaurant->id, 'name' => $z[0]],
                ['delivery_fee' => $z[1], 'estimated_minutes' => $z[2], 'active' => true]
            );
        }
    }
}
