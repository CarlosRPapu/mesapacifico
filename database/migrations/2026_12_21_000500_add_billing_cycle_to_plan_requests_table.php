<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_requests', function (Blueprint $table) {
            $table->string('billing_cycle', 20)->default('monthly')->after('plan_slug');
        });
    }

    public function down(): void
    {
        Schema::table('plan_requests', function (Blueprint $table) {
            $table->dropColumn('billing_cycle');
        });
    }
};
