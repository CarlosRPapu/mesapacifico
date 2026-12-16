<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement("ALTER TABLE `orders` MODIFY `source` VARCHAR(30) NOT NULL DEFAULT 'web'");
        }

        DB::table('orders')->whereIn('source', ['web_dine_in', 'web_delivery'])->update(['source' => 'web']);
        DB::table('orders')->where('source', 'whatsapp_ai')->update(['source' => 'whatsapp']);

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement("ALTER TABLE `orders` MODIFY `source` ENUM('web', 'whatsapp') NOT NULL DEFAULT 'web'");
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement("ALTER TABLE `orders` MODIFY `source` VARCHAR(30) NOT NULL DEFAULT 'web'");
        }

        DB::table('orders')->where('source', 'web')->update(['source' => 'web_dine_in']);
        DB::table('orders')->where('source', 'whatsapp')->update(['source' => 'whatsapp_ai']);

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement("ALTER TABLE `orders` MODIFY `source` ENUM('web_dine_in', 'web_delivery', 'whatsapp_ai') NOT NULL DEFAULT 'web_dine_in'");
        }
    }
};
