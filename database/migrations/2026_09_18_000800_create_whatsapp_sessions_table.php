<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('whatsapp_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('phone', 30)->index(); // Teléfono / remitente
            $table->string('state', 50)->default('idle'); // Estado conversacional
            $table->json('cart_data')->nullable(); // Carrito / borrador en JSON
            $table->string('last_message_id', 100)->nullable()->unique(); // Clave de idempotencia / mensaje
            $table->timestamp('last_interaction_at')->nullable();
            $table->timestamps();

            $table->unique(['restaurant_id', 'phone']);
        });
    }

    public function down(): void {
        Schema::dropIfExists('whatsapp_sessions');
    }
};
