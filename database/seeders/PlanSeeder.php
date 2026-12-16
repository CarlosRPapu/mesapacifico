<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'slug' => 'pilot',
                'name' => 'Piloto',
                'monthly_price' => 0,
                'quarterly_discount' => 0,
                'semiannual_discount' => 0,
                'max_users' => 5,
                'whatsapp_bot_enabled' => true,
                'trial_days' => 15,
                'features' => json_encode([
                    'Bot de WhatsApp con IA',
                    'Hasta 5 usuarios',
                    'Menú web/QR y domicilios',
                ]),
                'sort_order' => 1,
            ],
            [
                'slug' => 'normal',
                'name' => 'Plan Normal',
                'monthly_price' => 25000,
                'quarterly_discount' => 10,
                'semiannual_discount' => 20,
                'max_users' => 2,
                'whatsapp_bot_enabled' => false,
                'trial_days' => 0,
                'features' => json_encode([
                    'Menú web/QR y domicilios web',
                    'Hasta 2 usuarios',
                    'Sin bot de WhatsApp con IA',
                ]),
                'sort_order' => 2,
            ],
            [
                'slug' => 'ia',
                'name' => 'Plan IA',
                'monthly_price' => 45000,
                'quarterly_discount' => 10,
                'semiannual_discount' => 20,
                'max_users' => 5,
                'whatsapp_bot_enabled' => true,
                'trial_days' => 0,
                'features' => json_encode([
                    'Todo el Plan Normal',
                    'Asistente de WhatsApp con IA (Evolution API)',
                    'Recepción de comprobantes y alertas automáticas',
                    'Hasta 5 usuarios',
                ]),
                'sort_order' => 3,
            ],
            [
                'slug' => 'full',
                'name' => 'Plan Full',
                'monthly_price' => 75000,
                'quarterly_discount' => 10,
                'semiannual_discount' => 20,
                'max_users' => null,
                'whatsapp_bot_enabled' => true,
                'trial_days' => 0,
                'features' => json_encode([
                    'Todo el Plan IA',
                    'Múltiples sedes/instancias',
                    'Usuarios ilimitados',
                ]),
                'sort_order' => 4,
            ],
        ];

        foreach ($plans as $plan) {
            Plan::updateOrCreate(['slug' => $plan['slug']], $plan);
        }
    }
}
