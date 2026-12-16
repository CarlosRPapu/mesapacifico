<?php
namespace App\Http\Controllers\Public;
use App\Http\Controllers\Controller;
use App\Models\SmartLink;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
class QrController extends Controller
{
    public function __invoke(string $code)
    {
        $link=SmartLink::where('code',$code)->where('active',true)->firstOrFail();
        $url=route('smart.open',$link->code).'?via=qr';
        $options=new QROptions;
        $options->outputBase64=false;
        $svg=(new QRCode($options))->render($url);
        return response($svg,200,['Content-Type'=>'image/svg+xml','Cache-Control'=>'public, max-age=3600']);
    }
}
