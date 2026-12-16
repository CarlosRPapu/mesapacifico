<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('products')
            ->where(function ($query) {
                $query->where('is_sold_out', true)
                    ->orWhere('stock', '<=', 0);
            })
            ->update([
                'is_available' => false,
                'available' => false,
            ]);
    }

    public function down(): void
    {
        // La normalización de datos no se revierte.
    }
};
