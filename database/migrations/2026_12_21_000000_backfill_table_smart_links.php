<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $tables = DB::table('restaurant_tables')
            ->join('restaurants', 'restaurants.id', '=', 'restaurant_tables.restaurant_id')
            ->leftJoin('smart_links', 'smart_links.restaurant_table_id', '=', 'restaurant_tables.id')
            ->whereNull('smart_links.id')
            ->select([
                'restaurant_tables.id',
                'restaurant_tables.restaurant_id',
                'restaurants.business_id',
            ])
            ->get();

        foreach ($tables as $table) {
            if (! $table->business_id) {
                continue;
            }

            do {
                $code = Str::lower(Str::random(12));
            } while (DB::table('smart_links')->where('code', $code)->exists());

            DB::table('smart_links')->insert([
                'business_id' => $table->business_id,
                'restaurant_id' => $table->restaurant_id,
                'restaurant_table_id' => $table->id,
                'type' => 'menu',
                'code' => $code,
                'destination_url' => null,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // No se eliminan enlaces: podrían haber sido usados en NFC/QR impresos.
    }
};
