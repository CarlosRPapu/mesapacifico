<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->after('subscribable_id')->index();
            $table->string('role', 32)->nullable()->after('user_id')->index();
            $table->unsignedBigInteger('tenant_id')->nullable()->after('role')->index();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->string('last_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
            $table->dropIndex(['role']);
            $table->dropIndex(['tenant_id']);
            $table->dropColumn(['user_id', 'role', 'tenant_id', 'last_success_at', 'last_failure_at', 'last_error']);
        });
    }
};
