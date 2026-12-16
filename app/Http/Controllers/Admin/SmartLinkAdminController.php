<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\Business;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
class SmartLinkAdminController extends Controller
{
    public function storeReview(Request $request, Business $business){
        $data=$request->validate(['destination_url'=>['required','url']],[
            'destination_url.required'=>'El enlace de destino es obligatorio. Escríbelo para continuar.',
            'destination_url.url'=>'El enlace de destino no es una URL válida. Debe empezar con https://.',
        ],['destination_url'=>'enlace de destino']);
        $business->update(['google_review_url'=>$data['destination_url']]);
        $link=$business->smartLinks()->create(['type'=>'review','code'=>Str::lower(Str::random(12)),'destination_url'=>$data['destination_url']]);
        return back()->with('ok','NFC de reseñas creado: '.route('smart.open',$link->code).'?via=nfc');
    }
}
