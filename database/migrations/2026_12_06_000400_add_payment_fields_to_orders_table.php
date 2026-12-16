<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'cash_amount')) {
                $table->decimal('cash_amount', 12, 2)->nullable()->after('payment_method');
            }

            if (! Schema::hasColumn('orders', 'payment_proof_path')) {
                $table->string('payment_proof_path')->nullable()->after('cash_amount');
            }

            if (! Schema::hasColumn('orders', 'payment_proof_name')) {
                $table->string('payment_proof_name')->nullable()->after('payment_proof_path');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['cash_amount', 'payment_proof_path', 'payment_proof_name']);
        });
    }
};
