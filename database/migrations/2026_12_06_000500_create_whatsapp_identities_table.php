<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('jid', 80);
            $table->string('phone', 40)->nullable();
            $table->string('push_name', 120)->nullable();
            $table->string('customer_name', 120)->nullable();
            $table->timestamps();

            $table->unique(['restaurant_id', 'jid']);
            $table->index(['restaurant_id', 'phone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_identities');
    }
};
