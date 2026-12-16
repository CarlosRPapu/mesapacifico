<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Los combos pasan a crearse como borrador por defecto. Además, los combos
     * que ya existan en "El Pacífico" (generados por IA/semilla) se dejan como
     * borradores para que no salgan solos al cliente hasta que el dueño los
     * revise y los apruebe explícitamente.
     */
    public function up(): void
    {
        Schema::table('combos', function (Blueprint $table) {
            $table->boolean('is_active')->default(false)->change();
        });

        $restaurantIds = DB::table('restaurants')
            ->join('businesses', 'businesses.id', '=', 'restaurants.business_id')
            ->where(function ($query): void {
                $query->where('businesses.slug', 'el-pacifico')
                    ->orWhere('businesses.name', 'like', '%Pacífico%')
                    ->orWhere('businesses.name', 'like', '%Pacifico%');
            })
            ->pluck('restaurants.id')
            ->all();

        if ($restaurantIds !== []) {
            DB::table('combos')
                ->whereIn('restaurant_id', $restaurantIds)
                ->update(['is_active' => false]);
        }
    }

    public function down(): void
    {
        Schema::table('combos', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->change();
        });
    }
};
