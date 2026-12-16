<?php
namespace App\Http\Controllers\Restaurant;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
class PushController extends Controller
{
    public function publicKey(){ return response()->json(['publicKey'=>config('webpush.vapid.public_key')]); }
    public function store(Request $request){
        $data=$request->validate(['endpoint'=>['required','string'],'keys.p256dh'=>['required','string'],'keys.auth'=>['required','string'],'contentEncoding'=>['nullable','string']]);
        $request->user()->updatePushSubscription($data['endpoint'],$data['keys']['p256dh'],$data['keys']['auth'],$data['contentEncoding']??null);
        return response()->json(['ok'=>true]);
    }
}
