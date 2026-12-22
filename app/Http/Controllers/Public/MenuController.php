<?php
namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Combo;
use App\Models\Order;
use App\Notifications\NewOrderNotification;
use App\Services\OrderCreationService;
use App\Services\OrderPricingService;
use App\Services\PaymentMethodsService;
use App\Services\PublicMenuCache;
use App\Services\TableSessionService;
use Illuminate\Http\Request;

class MenuController extends Controller
{
    public function __construct(private OrderPricingService $pricing, private TableSessionService $tableSessions) {}

    public function show(Request $request, string $slug){
        $business=Business::where('slug',$slug)->where('active',true)->with('restaurant')->firstOrFail();
        abort_unless($business->restaurant,404);
        $restaurant=$business->restaurant;
        $ctx=$request->hasSession() ? $request->session()->get('customer_table_'.$restaurant->id) : null;
        $tableId=is_array($ctx) && (($ctx['expires_at']??0)>=now()->timestamp) ? ($ctx['id']??null) : null;
        if(!$tableId&&$request->hasSession())$request->session()->forget('customer_table_'.$restaurant->id);
        $table=$tableId ? $restaurant->tables()->whereKey($tableId)->where('active',true)->first() : null;
        $tableSession=null;
        $tableAccount=null;
        $tableRounds=collect();
        $origin=is_array($ctx) && in_array(($ctx['origin']??null),['qr','nfc','direct'],true) ? $ctx['origin'] : 'direct';

        if($table){
            $tableSession=$this->tableSessions->openOrJoin($table,$origin);
            $tableAccount=$this->tableSessions->accountForSession($tableSession);
            $tableRounds=$tableAccount['rounds'];
            $ctx=is_array($ctx)?$ctx:[];
            $ctx['id']=$table->id;
            $ctx['expires_at']=$ctx['expires_at']??now()->addHours(2)->timestamp;
            $ctx['session_id']=$tableSession->id;
            $ctx['session_token']=$tableSession->token;
            $ctx['origin']=$origin;
            if($request->hasSession())$request->session()->put('customer_table_'.$restaurant->id,$ctx);
        }

        $categories=PublicMenuCache::categories($restaurant);
        $promotions=$this->pricing->activePromotions($restaurant);
        $this->decorateProducts($categories,$promotions);
        $combos=$this->orderableCombos($restaurant);
        $serviceActive=$restaurant->isServiceActive();
        $response=response()->view('public.menu',compact('business','restaurant','table','tableSession','tableAccount','tableRounds','origin','categories','promotions','combos','serviceActive'));
        // El menú depende de la sesión (mesa), así que se cachea solo en el
        // cliente/navegador y nunca en proxies compartidos.
        $response->headers->set('Cache-Control','private, max-age=30, stale-while-revalidate=120');

        return $response;
    }

    public function catalog(Request $request, string $slug){
        $business=Business::where('slug',$slug)->where('active',true)->with('restaurant')->firstOrFail();
        abort_unless($business->restaurant,404);

        $payload=$this->catalogPayload($request,$business,$business->restaurant);
        $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $etag='"'.md5($json).'"';

        $headers=[
            'Cache-Control'=>'private, max-age=60, stale-while-revalidate=300',
            'ETag'=>$etag,
        ];

        if(trim((string)$request->header('If-None-Match'))===$etag){
            return response('',304)->withHeaders($headers);
        }

        return response($json,200,$headers+['Content-Type'=>'application/json; charset=UTF-8']);
    }

    /**
     * Catálogo serializable que el navegador guarda en localStorage para
     * seguir consultando la carta con la red caída.
     */
    private function catalogPayload(Request $request, Business $business, $restaurant): array
    {
        $categories=PublicMenuCache::categories($restaurant);
        $promotions=$this->pricing->activePromotions($restaurant);
        $this->decorateProducts($categories,$promotions);
        $combos=$this->orderableCombos($restaurant);

        $ctx=$request->hasSession() ? $request->session()->get('customer_table_'.$restaurant->id) : null;
        $tableId=is_array($ctx) && (($ctx['expires_at']??0)>=now()->timestamp) ? ($ctx['id']??null) : null;
        $table=$tableId ? $restaurant->tables()->whereKey($tableId)->where('active',true)->first() : null;

        $paymentMethods=app(PaymentMethodsService::class);

        $payload=[
            'ok'=>true,
            'version'=>'',
            'restaurant'=>[
                'id'=>$restaurant->id,
                'name'=>$business->name,
                'slug'=>$business->slug,
            ],
            'table'=>$table ? ['id'=>$table->id,'name'=>$table->name] : null,
            'service'=>[
                'active'=>$restaurant->isServiceActive(),
                'accepting_orders'=>($restaurant->ordersAvailability()['state'] ?? null)==='open',
            ],
            'payment'=>[
                'methods'=>$paymentMethods->enabled($restaurant),
                'proof_required'=>$restaurant->paymentProofRequired(),
                'cash_unavailable'=>$restaurant->cashEnabled() && ! $restaurant->acceptsCashNow(),
                'cash_window_label'=>$restaurant->cashWindowLabel(),
            ],
            'promotions'=>$promotions->map(fn($promotion)=>[
                'id'=>$promotion->id,
                'label'=>$promotion->name,
                'discount_type'=>$promotion->discount_type,
                'discount_value'=>(float)$promotion->discount_value,
                'discount_label'=>$promotion->discountLabel(),
                'scope'=>$promotion->scope,
                'scope_label'=>$promotion->scopeLabel(),
                'min_quantity'=>max(1,(int)$promotion->min_quantity),
                'schedule_label'=>$promotion->scheduleLabel(),
            ])->values(),
            'combos'=>$combos->map(fn(Combo $combo)=>[
                'id'=>$combo->id,
                'name'=>$combo->name,
                'description'=>$combo->description,
                'price'=>(float)$combo->price,
                'image'=>$combo->image_path ? asset('storage/'.$combo->image_path) : null,
                'components'=>$combo->componentSnapshot(),
            ])->values(),
            'categories'=>$categories->map(fn($category)=>[
                'id'=>$category->id,
                'name'=>$category->name,
                'products'=>$category->products->map(fn($product)=>[
                    'id'=>$product->id,
                    'name'=>$product->name,
                    'description'=>$product->description,
                    'price'=>(float)$product->price,
                    'image'=>$product->image_path ? asset('storage/'.$product->image_path) : null,
                    'featured'=>(bool)$product->featured,
                    'promotion'=>$product->active_promotion ?? null,
                ])->values(),
            ])->values(),
        ];

        $payload['version']=md5(json_encode([
            'categories'=>$payload['categories'],
            'promotions'=>$payload['promotions'],
            'combos'=>$payload['combos'],
        ],JSON_UNESCAPED_UNICODE));

        return $payload;
    }

    public function storeOrder(Request $request, string $slug, OrderCreationService $orders){
        $business=Business::where('slug',$slug)->where('active',true)->with('restaurant')->firstOrFail();
        $restaurant=$business->restaurant;
        abort_unless($restaurant,404);

        $data=$request->validate([
            'items'=>['required','array','min:1','max:'.OrderCreationService::MAX_ITEMS],
            'items.*.product_id'=>['nullable','integer'],
            'items.*.combo_id'=>['nullable','integer'],
            'items.*.quantity'=>['required','integer','min:1','max:'.OrderCreationService::MAX_QUANTITY_PER_ITEM],
            'notes'=>['nullable','string','max:500'],
        ],[
            'items.required'=>'Agrega al menos un producto antes de enviar el pedido.',
            'items.array'=>'Los productos del pedido no son válidos. Recarga la página e inténtalo de nuevo.',
            'items.min'=>'Agrega al menos un producto antes de enviar el pedido.',
            'items.max'=>'El pedido supera el máximo de 30 productos. Quita algunos.',
            'items.*.product_id.required'=>'Uno de los productos ya no está disponible. Recarga el menú e inténtalo de nuevo.',
            'items.*.product_id.integer'=>'Uno de los productos no es válido. Recarga el menú e inténtalo de nuevo.',
            'items.*.quantity.required'=>'Indica la cantidad de cada producto. Escribe al menos 1.',
            'items.*.quantity.integer'=>'La cantidad debe ser un número entero. Escribe solo cifras.',
            'items.*.quantity.min'=>'La cantidad mínima por producto es 1. Ajusta el valor.',
            'items.*.quantity.max'=>'La cantidad máxima por producto es 20. Reduce el valor.',
            'notes.max'=>'La nota es demasiado larga. Máximo 500 caracteres; acórtala.',
        ],[
            'items'=>'productos del pedido','notes'=>'nota del pedido',
        ]);

        $ctx=$request->hasSession() ? $request->session()->get('customer_table_'.$restaurant->id) : null;
        $tableId=is_array($ctx) && (($ctx['expires_at']??0)>=now()->timestamp) ? ($ctx['id']??null) : null;
        if(!$tableId&&$request->hasSession())$request->session()->forget('customer_table_'.$restaurant->id);
        $table=$tableId ? $restaurant->tables()->whereKey($tableId)->where('active',true)->first() : null;
        abort_unless($table,422,'Para enviar un pedido, abre el menú desde el NFC o QR de tu mesa.');

        $order=$orders->createDineIn($restaurant,$table,[
            'items'=>$data['items'],
            'notes'=>$data['notes']??null,
        ],[
            'source'=>'web',
            'note'=>'Pedido enviado por el cliente.',
        ]);

        foreach($business->users()->where('active',true)->whereIn('role',['owner','cashier','waiter','kitchen','delivery'])->get() as $user){
            try { $user->notify(new NewOrderNotification($order)); } catch (\Throwable $e) { report($e); }
        }
        return response()->json(['ok'=>true,'token'=>$order->tracking_token,'url'=>route('public.order.track',$order->tracking_token)]);
    }

    private function decorateProducts($categories,$promotions): void
    {
        foreach($categories as $category){
            foreach($category->products as $product){
                $product->setAttribute('active_promotion',$this->pricing->promotionSummary($product,$promotions));
            }
        }
    }

    /**
     * Combos visibles en la carta: activos, vigentes y con stock suficiente en
     * todos sus componentes. Se filtran en memoria para reutilizar isOrderable().
     */
    private function orderableCombos($restaurant): \Illuminate\Support\Collection
    {
        return PublicMenuCache::combos($restaurant);
    }

    public function track(string $token){ $order=Order::with(['restaurant.business','table','zone','items','histories'])->where('tracking_token',$token)->orWhere('order_number',$token)->firstOrFail(); return view('public.order_track',compact('order')); }

    public function status(string $token){
        $o=Order::with(['table','items'])
            ->where('tracking_token',$token)
            ->orWhere('order_number',$token)
            ->orWhere('order_number',strtoupper($token))
            ->firstOrFail();
        $base=$o->preparing_at ?? $o->accepted_at;
        return response()->json([
            'status'=>$o->status==='accepted' ? 'preparing' : ($o->status==='paid' ? 'delivered' : $o->status),
            'estimated_minutes'=>$o->estimated_minutes,
            'estimated_at'=>$o->estimated_at?->toIso8601String(),
            'eta_from'=>$base?->toIso8601String(),
            'eta_to'=>$o->estimated_at?->toIso8601String(),
            'updated_at'=>$o->updated_at->toIso8601String(),
            'ready'=>$o->status==='ready',
        ]);
    }
}
