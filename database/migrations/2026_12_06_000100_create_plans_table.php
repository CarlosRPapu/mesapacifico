<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->decimal('monthly_price', 12, 2)->default(0);
            $table->unsignedTinyInteger('quarterly_discount')->default(0);
            $table->unsignedTinyInteger('semiannual_discount')->default(0);
            $table->unsignedInteger('max_users')->nullable();
            $table->boolean('whatsapp_bot_enabled')->default(false);
            $table->unsignedInteger('trial_days')->default(0);
            $table->text('features')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plans');
    }
};
