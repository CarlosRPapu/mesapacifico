<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->unsignedBigInteger('plan_id')->nullable()->index();
            $table->string('billing_cycle', 20)->nullable();
            $table->date('expires_at')->nullable()->index();
            $table->string('service_status', 20)->nullable();
            $table->string('currency', 3)->default('COP');
            $table->string('timezone', 64)->default('America/Bogota');
            $table->unsignedInteger('grace_days')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->dropColumn([
                'plan_id',
                'billing_cycle',
                'expires_at',
                'service_status',
                'currency',
                'timezone',
                'grace_days',
            ]);
        });
    }
};
