<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE `users` MODIFY `role` ENUM('superadmin','owner','cashier','waiter','kitchen','delivery') NOT NULL DEFAULT 'owner'");
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::table('users')->where('role', 'delivery')->update(['role' => 'waiter']);

            DB::statement("ALTER TABLE `users` MODIFY `role` ENUM('superadmin','owner','cashier','waiter','kitchen') NOT NULL DEFAULT 'owner'");
        }
    }
};
