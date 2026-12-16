<?php
namespace App\Http\Controllers\Restaurant;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
class MoreController extends Controller
{
    public function __invoke(Request $request){
        $business=$request->user()->business; $r=$business?->restaurant; if($r){$r->load('tables.smartLink');} $staff=$business ? $business->users()->where('role','!=','owner')->get() : collect(); $subscription=$business?->subscriptions()->latest('ends_at')->first();
        $validators=$r ? $r->paymentValidators()->get() : collect();
        $zones=$r ? $r->zones()->orderBy('name')->get() : collect();
        return view('restaurant.more',compact('business','r','subscription','staff','validators','zones'));
    }
}
