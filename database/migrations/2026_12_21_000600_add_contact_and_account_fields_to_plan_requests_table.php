<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_requests', function (Blueprint $table) {
            $table->string('email', 190)->nullable()->after('owner_name');
            $table->unsignedBigInteger('business_id')->nullable()->index()->after('notes');
            $table->unsignedBigInteger('restaurant_id')->nullable()->index()->after('business_id');
            $table->timestamp('provisioned_at')->nullable()->after('restaurant_id');
        });
    }

    public function down(): void
    {
        Schema::table('plan_requests', function (Blueprint $table) {
            $table->dropColumn(['email', 'business_id', 'restaurant_id', 'provisioned_at']);
        });
    }
};
