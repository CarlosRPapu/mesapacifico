<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $now = now();

        DB::table('orders')
            ->where('status', 'accepted')
            ->orderBy('id')
            ->chunkById(200, function ($orders) use ($now) {
                foreach ($orders as $order) {
                    DB::table('orders')->where('id', $order->id)->update([
                        'status' => 'preparing',
                        'preparing_at' => $order->preparing_at ?? $order->accepted_at ?? $now,
                        'updated_at' => $now,
                    ]);
                }
            });

        DB::table('order_status_histories')
            ->where('status', 'accepted')
            ->update([
                'status' => 'preparing',
                'note' => 'Pedido confirmado e iniciado en preparación.',
                'updated_at' => $now,
            ]);
    }

    public function down(): void
    {
        // No se revierte: UX V6 elimina el estado visible "Aceptado" del flujo.
    }
};
