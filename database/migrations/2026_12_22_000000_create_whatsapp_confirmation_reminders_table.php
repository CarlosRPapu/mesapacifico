<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_confirmation_reminders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('restaurant_id');
            $table->string('recipient', 191);
            $table->string('fingerprint', 64);
            $table->timestamp('remind_at')->index();
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();

            $table->unique(['restaurant_id', 'recipient']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_confirmation_reminders');
    }
};
