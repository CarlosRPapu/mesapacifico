<?php
namespace App\Http\Controllers\Restaurant;
use App\Http\Controllers\Controller;
use App\Services\AnalyticsService;
use Illuminate\Http\Request;
class DashboardController extends Controller
{
    public function __invoke(Request $request, AnalyticsService $analytics){
        if (!$request->user()->hasRole('owner')) {
            return redirect()->route('restaurant.operations.orders');
        }
        $restaurant=$request->user()->business?->restaurant; abort_unless($restaurant,404);
        $stats=$analytics->dashboard($restaurant);
        $pendingCombos=$restaurant->combos()->where('is_active', false)->count();
        return view('restaurant.dashboard',compact('restaurant','stats','pendingCombos'));
    }
}
