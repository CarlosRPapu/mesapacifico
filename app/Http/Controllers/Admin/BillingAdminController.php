<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Subscription;
use Illuminate\Http\Request;
class BillingAdminController extends Controller
{
    public function store(Request $request, Business $business)
    {
        $data=$request->validate([
            'billing_cycle'=>['required','in:monthly,quarterly'],
            'amount'=>['required','numeric','min:0'],
            'months'=>['required','integer','in:1,3'],
            'method'=>['required','string','max:40'],
            'reference'=>['nullable','string','max:100'],
        ],[
            'billing_cycle.required'=>'Debes elegir un ciclo de facturación. Selecciona una opción de la lista.',
            'billing_cycle.in'=>'El ciclo seleccionado no es válido. Elige mensual o trimestral.',
            'amount.required'=>'El monto es obligatorio. Escríbelo para continuar.',
            'amount.numeric'=>'El monto debe ser un número. Escribe solo cifras, sin símbolos.',
            'amount.min'=>'El monto no puede ser negativo. Escribe un valor de 0 en adelante.',
            'months.required'=>'Debes indicar la duración en meses. Elige una opción.',
            'months.integer'=>'La duración debe ser un número entero de meses.',
            'months.in'=>'La duración seleccionada no es válida. Elige 1 o 3 meses.',
            'method.required'=>'El método de pago es obligatorio. Escríbelo para continuar.',
            'method.max'=>'El método de pago es demasiado largo. Máximo 40 caracteres; acórtalo.',
            'reference.max'=>'La referencia es demasiado larga. Máximo 100 caracteres; acórtala.',
        ],[
            'billing_cycle'=>'ciclo de facturación','amount'=>'monto','months'=>'duración en meses','method'=>'método de pago','reference'=>'referencia',
        ]);

        $current=$business->subscriptions()
            ->where('status','active')
            ->whereDate('ends_at','>=',today())
            ->latest('ends_at')
            ->first();

        if($current){
            $ends=$current->ends_at->copy()->addMonthsNoOverflow((int)$data['months']);
            $current->update([
                'plan_name'=>'Restaurante',
                'billing_cycle'=>$data['billing_cycle'],
                'amount'=>$data['amount'],
                'ends_at'=>$ends,
                'status'=>'active',
            ]);
            $sub=$current;
        }else{
            $starts=today();
            $ends=$starts->copy()->addMonthsNoOverflow((int)$data['months']);
            $sub=Subscription::create([
                'business_id'=>$business->id,
                'plan_name'=>'Restaurante',
                'billing_cycle'=>$data['billing_cycle'],
                'amount'=>$data['amount'],
                'starts_at'=>$starts,
                'ends_at'=>$ends,
                'status'=>'active',
            ]);
        }

        $business->payments()->create([
            'subscription_id'=>$sub->id,
            'amount'=>$data['amount'],
            'method'=>$data['method'],
            'reference'=>$data['reference']??null,
            'paid_at'=>now(),
        ]);

        return back()->with('ok','Suscripción registrada hasta '.$ends->format('d/m/Y').'.');
    }
}
