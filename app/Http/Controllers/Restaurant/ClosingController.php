<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\DailyClosingService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ClosingController extends Controller
{
    public function index(Request $request, DailyClosingService $service)
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant, 404);

        $isOwner = $request->user()->hasRole(User::ROLE_OWNER);
        $requested = trim((string) $request->query('date'));

        if ($isOwner) {
            $date = $this->resolveDate($requested);
        } else {
            // El cajero solo consulta/ejecuta el cierre del día actual; el
            // historial de días anteriores queda reservado al dueño.
            $today = $restaurant->todayDateString();
            abort_unless($requested === '' || $requested === $today, 403);
            $date = Carbon::parse($today)->startOfDay();
        }

        return view('restaurant.closing', [
            'restaurant' => $restaurant,
            'closing' => $service->forDate($restaurant, $date),
            'date' => $date,
        ]);
    }

    /**
     * Fecha del cierre. Si el valor es inválido o vacío, usa el día de hoy.
     */
    private function resolveDate(?string $value): Carbon
    {
        $value = trim((string) $value);

        if ($value === '') {
            return now()->startOfDay();
        }

        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $value);
        } catch (\Throwable $e) {
            return now()->startOfDay();
        }

        return $parsed !== false && $parsed->format('Y-m-d') === $value
            ? $parsed->startOfDay()
            : now()->startOfDay();
    }
}
