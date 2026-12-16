<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('discount_type', 20);
            $table->decimal('discount_value', 12, 2);
            $table->string('scope', 20);
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('min_quantity')->default(1);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->json('days_of_week')->nullable();
            $table->time('starts_time')->nullable();
            $table->time('ends_time')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['restaurant_id', 'active']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('promotion_id')->nullable()->after('payment_status')->constrained('promotions')->nullOnDelete();
            $table->string('promotion_label', 120)->nullable()->after('promotion_id');
            $table->decimal('discount_total', 12, 2)->default(0)->after('subtotal');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('discount_total', 12, 2)->default(0)->after('subtotal');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('discount_total');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['promotion_id']);
            $table->dropColumn(['promotion_id', 'promotion_label', 'discount_total']);
        });

        Schema::dropIfExists('promotions');
    }
};
