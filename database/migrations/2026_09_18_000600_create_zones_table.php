<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name'); // Barrio / Sector
            $table->decimal('delivery_fee', 12, 2)->default(0);
            $table->unsignedSmallInteger('estimated_minutes')->default(30);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['restaurant_id', 'active']);
        });
    }

    public function down(): void {
        Schema::dropIfExists('zones');
    }
};
