<?php

/**
 * Fuente única de verdad para los planes de Mesa Pacífico.
 *
 * Cada plan define su precio, prueba, límites y capacidades que el backend
 * hace cumplir (usuarios, sedes, instancias de WhatsApp, bot IA y alertas
 * automáticas de comprobantes).
 */
$plans = [
    'piloto' => [
        'name' => 'Plan Piloto',
        'price_cop' => 0,
        'trial_days' => 15,
        'max_users' => 3,
        'max_branches' => 1,
        'max_whatsapp_instances' => 1,
        'whatsapp_ai_bot' => true,
        'payment_proof_alerts' => true,
    ],
    'normal' => [
        'name' => 'Plan Normal',
        'price_cop' => 25000,
        'trial_days' => 0,
        'max_users' => 2,
        'max_branches' => 1,
        'max_whatsapp_instances' => 0,
        'whatsapp_ai_bot' => false,
        'payment_proof_alerts' => false,
    ],
    'ia' => [
        'name' => 'Plan IA',
        'price_cop' => 45000,
        'trial_days' => 0,
        'max_users' => 5,
        'max_branches' => 1,
        'max_whatsapp_instances' => 1,
        'whatsapp_ai_bot' => true,
        'payment_proof_alerts' => true,
    ],
    'full' => [
        'name' => 'Plan Full',
        'price_cop' => 75000,
        'trial_days' => 0,
        'max_users' => null,
        'max_branches' => null,
        'max_whatsapp_instances' => null,
        'whatsapp_ai_bot' => true,
        'payment_proof_alerts' => true,
    ],
];

return array_merge(['plans' => $plans], $plans);
