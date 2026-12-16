<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\Business;
class TrialAdminController extends Controller
{
    public function __invoke(Business $business)
    {
        $business->subscriptions()->where('status','active')->update(['status'=>'expired']);
        $business->subscriptions()->create(['plan_name'=>'Prueba 7 días','billing_cycle'=>'trial','amount'=>0,'starts_at'=>today(),'ends_at'=>today()->addDays(7),'status'=>'active']);
        return back()->with('ok','Prueba activada por 7 días.');
    }
}
