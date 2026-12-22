<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_requests', function (Blueprint $table) {
            $table->id();
            $table->string('plan_slug', 40);
            $table->string('status', 30)->default('pending');
            $table->timestamp('trial_ends_at')->nullable();
            $table->string('restaurant_name', 150);
            $table->string('owner_name', 120);
            $table->string('phone', 40);
            $table->string('city', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['plan_slug', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_requests');
    }
};
