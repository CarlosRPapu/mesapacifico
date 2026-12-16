<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        // Eliminar tablas previas si se requiere reestructuración limpia o adaptar con Schema::table
        Schema::dropIfExists('order_status_histories');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('restaurant_table_id')->nullable()->constrained('restaurant_tables')->nullOnDelete();
            $table->foreignId('zone_id')->nullable()->constrained('zones')->nullOnDelete();

            // Identificadores y Códigos
            $table->string('order_number', 30)->unique(); // #PED-XXX (código corto legible)
            $table->uuid('tracking_token')->unique(); // Token único de seguimiento web

            // Tipos y Origen
            $table->enum('order_type', ['dine_in', 'delivery'])->default('dine_in');
            $table->enum('source', ['web', 'whatsapp', 'web_dine_in', 'web_delivery', 'whatsapp_ai'])->default('web');

            // Estados y Pagos
            $table->string('status', 30)->default('pending'); // pending, accepted, preparing, ready, delivered, completed, cancelled
            $table->enum('payment_status', ['pending', 'paid', 'failed'])->default('pending');
            $table->string('idempotency_key', 100)->nullable()->unique();

            // Datos del Cliente (para delivery / WhatsApp)
            $table->string('customer_name')->nullable();
            $table->string('customer_phone', 30)->nullable();
            $table->text('customer_address')->nullable();
            $table->text('notes')->nullable();

            // Montos y Costos
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('delivery_fee', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);

            // Tiempos estimados
            $table->unsignedSmallInteger('estimated_minutes')->nullable();
            $table->timestamp('estimated_at')->nullable();

            // Timestamps de estados
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('preparing_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['restaurant_id', 'status', 'created_at']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product_name');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 12, 2);
            $table->decimal('subtotal', 12, 2); // line_total
            $table->text('notes')->nullable(); // Notas / personalizaciones
            $table->timestamps();
        });

        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 30);
            $table->string('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void {
        Schema::dropIfExists('order_status_histories');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
