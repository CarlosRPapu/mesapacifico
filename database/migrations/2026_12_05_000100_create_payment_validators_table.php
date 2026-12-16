<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_validators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120)->nullable();
            $table->string('phone', 40);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['restaurant_id', 'phone']);
            $table->index(['restaurant_id', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_validators');
    }
};
