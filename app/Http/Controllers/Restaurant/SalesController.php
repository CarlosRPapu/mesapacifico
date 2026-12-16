<?php
namespace App\Http\Controllers\Restaurant;
use App\Http\Controllers\Controller;
use App\Services\AnalyticsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
class SalesController extends Controller
{
    public function index(Request $request, AnalyticsService $analytics){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);
        $period=$request->query('period','today');
        if ($period==='custom') {
            $dates=$request->validate(['from'=>['required','date'],'to'=>['required','date','after_or_equal:from']],[
                'from.required'=>'Elige la fecha de inicio. Escríbela para continuar.',
                'from.date'=>'La fecha de inicio no es válida. Elige una fecha del calendario.',
                'to.required'=>'Elige la fecha de fin. Escríbela para continuar.',
                'to.date'=>'La fecha de fin no es válida. Elige una fecha del calendario.',
                'to.after_or_equal'=>'La fecha de fin debe ser igual o posterior a la fecha de inicio. Corrige el rango.',
            ],[
                'from'=>'fecha desde','to'=>'fecha hasta',
            ]);
            $from=Carbon::parse($dates['from'])->startOfDay();
            $to=Carbon::parse($dates['to'])->endOfDay();
        } else {
            [$from,$to]=match($period){
                'week'=>[now()->startOfWeek(),now()],
                'month'=>[now()->startOfMonth(),now()],
                default=>[now()->startOfDay(),now()],
            };
        }
        $stats=$analytics->report($r,$from,$to); return view('restaurant.sales',compact('r','stats','period','from','to'));
    }
}
