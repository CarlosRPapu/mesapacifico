<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->boolean('delivery_paused')->default(false)->after('status');
            $table->unsignedSmallInteger('base_prep_minutes')->default(20)->after('delivery_paused');
            $table->string('whatsapp_provider', 30)->default('evolution')->after('whatsapp'); // evolution, cloud_api, wa_me
            $table->text('whatsapp_config')->nullable()->after('whatsapp_provider'); // Credenciales cifradas / JSON
        });

        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_sold_out')->default(false)->after('available');
            $table->integer('stock')->nullable()->after('is_sold_out');
        });
    }

    public function down(): void {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['is_sold_out', 'stock']);
        });

        Schema::table('restaurants', function (Blueprint $table) {
            $table->dropColumn(['delivery_paused', 'base_prep_minutes', 'whatsapp_provider', 'whatsapp_config']);
        });
    }
};
