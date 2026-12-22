<?php
namespace App\Http\Controllers\Restaurant;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use App\Models\TenantEvent;
use App\Models\Zone;
use App\Services\OrderInventoryService;
use App\Services\OrderPricingService;
use App\Services\OrderStatusTransitionService;
use App\Services\WhatsAppNotificationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
class OrderController extends Controller
{
    private const PER_PAGE = 20;

    public function operations(Request $request){
        $restaurant=$request->user()->business?->restaurant; abort_unless($restaurant,404);

        $user=$request->user();
        $isWaiter=$user->isWaiter();
        $canViewMoney=$user->canViewFinance();
        // Solo el dueño navega el historial de días anteriores. El cajero
        // opera el día en curso y el mesero, además, solo pedidos de mesa.
        $canBrowseHistory=$user->isOwner();

        $search=trim((string)$request->query('search',''));
        $dateParam=trim((string)$request->query('date',''));

        if (! $canBrowseHistory) {
            $dateParam='';
            $allDates=false;
            $range=$restaurant->dayRange($restaurant->todayDateString());
            $selectedDate=Carbon::parse($restaurant->todayDateString());
        } else {
            $allDates=$dateParam==='all';
            $range=$this->boardDayRange($restaurant,$dateParam);
            $selectedDate=$allDates ? null : ($this->parseDate($dateParam) ?? Carbon::parse($restaurant->todayDateString()));
        }

        $statusFilters=[
            'new'=>['pending'],
            'preparing'=>['accepted','preparing'],
            'ready'=>['ready','delivered'],
        ];
        $statusParam=trim((string)$request->query('status','all'));
        $statusFilter=array_key_exists($statusParam,$statusFilters) ? $statusParam : 'all';
        $statuses=$statusFilters[$statusFilter] ?? null;

        $activeStatuses=['pending','accepted','preparing','ready','delivered'];

        // Filtros de fecha y búsqueda compartidos (sin aplicar el estado).
        // Se usan para que los contadores de las pestañas reflejen exactamente
        // lo que el operador ve en el tablero. La fecha respeta la zona del local.
        $scope=function() use ($restaurant,$range,$search,$isWaiter){
            return $restaurant->orders()
                ->whereIn('order_type', $isWaiter ? ['dine_in'] : ['dine_in','delivery'])
                ->when($range!==null,fn($query)=>$query->whereBetween('created_at',$range))
                ->when($search!=='',function($query) use ($search){
                    $query->where(function($nested) use ($search){
                        $nested->where('order_number','like','%'.$search.'%')
                            ->orWhere('customer_name','like','%'.$search.'%')
                            ->orWhere('customer_phone','like','%'.$search.'%');
                    });
                });
        };

        $buildQuery=fn()=>$scope()->when($statuses!==null,fn($query)=>$query->whereIn('status',$statuses));

        $orders=$buildQuery()
            ->with(['table','zone','items'])
            ->latest('created_at')
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $daySummaries=$this->daySummaries($buildQuery(),$orders);

        // Contadores por bloque de estado (En revisión, En preparación, En camino, Entregado).
        $statusCounts=$scope()
            ->whereIn('status',$activeStatuses)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate','status');

        $bucketCounts=[
            'review'=>(int)($statusCounts['pending'] ?? 0),
            'preparing'=>(int)($statusCounts['accepted'] ?? 0)+(int)($statusCounts['preparing'] ?? 0),
            'on_the_way'=>(int)($statusCounts['ready'] ?? 0),
            'delivered'=>(int)($statusCounts['delivered'] ?? 0),
        ];

        // El badge de "nuevos" usa la misma fecha y búsqueda que las pestañas
        // (por defecto hoy en la zona del local), así no arrastra pendientes de
        // días anteriores. Para verlos, se filtra por esa fecha o "Todas".
        $pending=$bucketCounts['review'];

        // El último ID se mantiene global para detectar pedidos nuevos que
        // lleguen por el auto-refresco, incluso si el filtro no es "hoy".
        $allOrders=$restaurant->orders()->whereIn('order_type', $isWaiter ? ['dine_in'] : ['dine_in','delivery']);
        $latestOrderId=(int)((clone $allOrders)->max('id') ?? 0);

        $latestOrderUpdate=(string)($scope()
            ->whereIn('status',$activeStatuses)
            ->max('updated_at') ?? '');

        $humanRequests = TenantEvent::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('type', 'whatsapp_human_request')
            ->where('created_at', '>=', now()->subDay())
            ->latest('id')
            ->limit(5)
            ->get();

        return view('restaurant.operations.orders',[
            'restaurant'=>$restaurant,
            'orders'=>$orders,
            'humanRequests'=>$humanRequests,
            'daySummaries'=>$daySummaries,
            'todaySummary'=>$this->todaySummary($restaurant),
            'pending'=>$pending,
            'bucketCounts'=>$bucketCounts,
            'latestOrderId'=>$latestOrderId,
            'latestOrderUpdate'=>$latestOrderUpdate,
            'selectedDate'=>$selectedDate,
            'allDates'=>$allDates,
            'search'=>$search,
            'statusFilter'=>$statusFilter,
            'isWaiter'=>$isWaiter,
            'canViewMoney'=>$canViewMoney,
            'canBrowseHistory'=>$canBrowseHistory,
        ]);
    }

    /**
     * Rango de fechas del tablero según la zona horaria del local.
     * Devuelve null cuando se piden todas las fechas.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    private function boardDayRange($restaurant,string $dateParam): ?array
    {
        if ($dateParam==='all') {
            return null;
        }

        $date=$this->parseDate($dateParam) ?? Carbon::parse($restaurant->todayDateString());

        return $restaurant->dayRange($date->toDateString());
    }

    /**
     * Permite a un encargado corregir datos del cliente, cambiar la zona y
     * ajustar productos/cantidades de un pedido creado (por ejemplo por la IA).
     */
    public function updateDetails(Request $request, string $order, OrderPricingService $pricing)
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant, 404);

        $orderModel = Order::query()
            ->where('restaurant_id', $restaurant->id)
            ->whereIn('order_type', ['dine_in', 'delivery'])
            ->findOrFail($order);

        // El mesero solo edita/toma pedidos de mesa; domicilio es de caja.
        abort_unless($request->user()->canOperateOrderType($orderModel->order_type), 403);

        abort_if($orderModel->status === 'cancelled', 422, 'No puedes editar un pedido cancelado.');

        $data = $request->validate([
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:30'],
            'customer_address' => ['nullable', 'string', 'max:480'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'zone_id' => ['nullable', 'integer'],
            'items' => ['nullable', 'array'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:20'],
            'new_product_id' => ['nullable', 'integer'],
            'new_quantity' => ['nullable', 'integer', 'min:0', 'max:20'],
        ], [
            'items.*.quantity.integer' => 'La cantidad debe ser un número entero.',
            'items.*.quantity.min' => 'La cantidad no puede ser negativa.',
            'items.*.quantity.max' => 'La cantidad máxima por plato es 20.',
            'new_quantity.integer' => 'La cantidad debe ser un número entero.',
            'new_quantity.max' => 'La cantidad máxima por plato es 20.',
        ]);

        DB::transaction(function () use ($request, $data, $restaurant, $order, $pricing) {
            $orderModel = Order::query()
                ->where('restaurant_id', $restaurant->id)
                ->whereIn('order_type', ['dine_in', 'delivery'])
                ->lockForUpdate()
                ->findOrFail($order);

            $orderModel->load('items');

            $rows = [];
            $oldByProduct = [];

            foreach ($orderModel->items as $item) {
                $productId = (int) ($item->product_id ?? 0);
                $oldByProduct[$productId] = ($oldByProduct[$productId] ?? 0) + (int) $item->quantity;

                $quantity = $data['items'][$item->id]['quantity'] ?? $item->quantity;
                $quantity = max(0, min(20, (int) $quantity));

                $rows[] = [
                    'order_item_id' => $item->id,
                    'product_id' => $productId,
                    'name' => $item->product_name,
                    'unit_price' => (float) $item->unit_price,
                    'quantity' => $quantity,
                ];
            }

            $newProductId = (int) ($data['new_product_id'] ?? 0);
            $newQuantity = max(0, min(20, (int) ($data['new_quantity'] ?? 0)));

            if ($newProductId > 0 && $newQuantity > 0) {
                $newProduct = Product::query()
                    ->where('restaurant_id', $restaurant->id)
                    ->whereKey($newProductId)
                    ->first();

                if (! $newProduct instanceof Product) {
                    throw ValidationException::withMessages([
                        'new_product_id' => 'El producto seleccionado no pertenece a este restaurante.',
                    ]);
                }

                if (! $newProduct->is_available || $newProduct->is_sold_out) {
                    throw ValidationException::withMessages([
                        'new_product_id' => 'El producto seleccionado está agotado.',
                    ]);
                }

                $merged = false;

                foreach ($rows as &$row) {
                    if ($row['product_id'] === (int) $newProduct->id) {
                        $row['quantity'] = max(0, min(20, $row['quantity'] + $newQuantity));
                        $merged = true;

                        break;
                    }
                }

                unset($row);

                if (! $merged) {
                    $rows[] = [
                        'order_item_id' => null,
                        'product_id' => (int) $newProduct->id,
                        'name' => $newProduct->name,
                        'unit_price' => (float) $newProduct->price,
                        'quantity' => $newQuantity,
                    ];
                }
            }

            $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['quantity'] > 0));

            if ($rows === []) {
                throw ValidationException::withMessages([
                    'items' => 'El pedido debe tener al menos un producto.',
                ]);
            }

            $newByProduct = [];

            foreach ($rows as $row) {
                $productId = (int) $row['product_id'];
                $newByProduct[$productId] = ($newByProduct[$productId] ?? 0) + (int) $row['quantity'];
            }

            $productIds = array_values(array_unique(array_merge(array_keys($oldByProduct), array_keys($newByProduct))));

            $products = Product::query()
                ->where('restaurant_id', $restaurant->id)
                ->whereIn('id', $productIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($productIds as $productId) {
                $oldQuantity = (int) ($oldByProduct[$productId] ?? 0);
                $newQuantity = (int) ($newByProduct[$productId] ?? 0);

                if ($oldQuantity === $newQuantity) {
                    continue;
                }

                $product = $products->get($productId);

                if (! $product instanceof Product) {
                    if ($newQuantity > 0) {
                        throw ValidationException::withMessages([
                            'items' => 'Un producto del pedido ya no existe.',
                        ]);
                    }

                    continue;
                }

                if ($newQuantity > $oldQuantity && (! $product->is_available || $product->is_sold_out)) {
                    throw ValidationException::withMessages([
                        'items' => "El producto '{$product->name}' está agotado.",
                    ]);
                }

                if ($product->stock !== null) {
                    $newStock = (int) $product->stock + $oldQuantity - $newQuantity;

                    if ($newStock < 0) {
                        throw ValidationException::withMessages([
                            'items' => "Stock insuficiente para '{$product->name}'.",
                        ]);
                    }

                    $product->update([
                        'stock' => $newStock,
                        'is_sold_out' => $newStock <= 0,
                        'is_available' => $newStock > 0,
                    ]);
                }
            }

            $subtotal = 0.0;
            $keptItemIds = [];

            foreach ($rows as $row) {
                $lineSubtotal = (float) $row['unit_price'] * (int) $row['quantity'];
                $subtotal += $lineSubtotal;

                if ($row['order_item_id'] === null) {
                    continue;
                }

                $item = $orderModel->items->firstWhere('id', $row['order_item_id']);

                if ($item instanceof \App\Models\OrderItem) {
                    $item->update([
                        'quantity' => (int) $row['quantity'],
                        'subtotal' => $lineSubtotal,
                    ]);
                    $keptItemIds[] = $item->id;
                }
            }

            $orderModel->items()->whereNotIn('id', $keptItemIds)->delete();

            foreach ($rows as $row) {
                if ($row['order_item_id'] !== null) {
                    continue;
                }

                $lineSubtotal = (float) $row['unit_price'] * (int) $row['quantity'];

                $orderModel->items()->create([
                    'product_id' => (int) $row['product_id'],
                    'product_name' => (string) $row['name'],
                    'unit_price' => (float) $row['unit_price'],
                    'quantity' => (int) $row['quantity'],
                    'subtotal' => $lineSubtotal,
                    'notes' => null,
                ]);
            }

            $deliveryFee = (float) $orderModel->delivery_fee;

            if ($orderModel->order_type === 'delivery' && ! empty($data['zone_id'])) {
                $zone = Zone::query()
                    ->where('restaurant_id', $restaurant->id)
                    ->where('active', true)
                    ->find((int) $data['zone_id']);

                if (! $zone instanceof Zone) {
                    throw ValidationException::withMessages([
                        'zone_id' => 'La zona seleccionada no es válida.',
                    ]);
                }

                $orderModel->zone_id = $zone->id;
                $deliveryFee = (float) $zone->delivery_fee;
            }

            $pricingResult = $pricing->price(
                $restaurant,
                array_map(fn (array $row): array => [
                    'product_id' => (int) $row['product_id'],
                    'quantity' => (int) $row['quantity'],
                ], $rows),
                $products->all(),
                $deliveryFee,
            );

            $itemsByProduct = $orderModel->items()->get()->keyBy('product_id');

            foreach ($pricingResult['lines'] as $line) {
                $item = $itemsByProduct->get((int) $line['product_id']);

                if ($item instanceof \App\Models\OrderItem) {
                    $item->update([
                        'product_name' => (string) $line['product_name'],
                        'unit_price' => (float) $line['unit_price'],
                        'quantity' => (int) $line['quantity'],
                        'subtotal' => (float) $line['subtotal'],
                        'discount_total' => (float) $line['discount_total'],
                    ]);
                }
            }

            $orderModel->customer_name = trim((string) ($data['customer_name'] ?? '')) ?: null;
            $orderModel->customer_phone = trim((string) ($data['customer_phone'] ?? '')) ?: null;
            $orderModel->customer_address = trim((string) ($data['customer_address'] ?? '')) ?: null;
            $orderModel->notes = trim((string) ($data['notes'] ?? '')) ?: null;
            $orderModel->subtotal = (float) $pricingResult['subtotal'];
            $orderModel->discount_total = (float) $pricingResult['discount_total'];
            $orderModel->promotion_id = $pricingResult['promotion_id'];
            $orderModel->promotion_label = $pricingResult['promotion_label'];
            $orderModel->delivery_fee = $deliveryFee;
            $orderModel->total = (float) $pricingResult['total'];
            $orderModel->save();
        });

        return back()->with('ok', 'Pedido actualizado.');
    }

    /**
     * Resumen compacto del día: vendido por transferencia, vendido en efectivo
     * y total cancelado. Usa payment_method y, como respaldo, la nota del pedido
     * (los pedidos de WhatsApp guardan "Pago: <método>" en notes).
     *
     * @return array{transfer: float, cash: float, cancelled: float}
     */
    private function todaySummary($restaurant): array
    {
        [$start, $end] = $restaurant->dayRange();

        $base = fn () => $restaurant->orders()
            ->whereIn('order_type', ['dine_in', 'delivery'])
            ->whereBetween('created_at', [$start, $end]);

        $byMethod = function (string $method) use ($base) {
            return (float) $base()
                ->where('status', '!=', 'cancelled')
                ->where(function ($query) use ($method) {
                    $query->where('payment_method', $method)
                        ->orWhere(function ($fallback) use ($method) {
                            $fallback->whereNull('payment_method')
                                ->where('notes', 'like', '%Pago: '.$method.'%');
                        });
                })
                ->sum('total');
        };

        return [
            'transfer' => $byMethod('transferencia'),
            'cash' => $byMethod('efectivo'),
            'cancelled' => (float) $base()->where('status', 'cancelled')->sum('total'),
        ];
    }

    private function parseDate(?string $value): ?Carbon{
        $value=trim((string)$value);

        if ($value==='') {
            return null;
        }

        try {
            $date=Carbon::createFromFormat('Y-m-d',$value);
        } catch (\Throwable $e) {
            return null;
        }

        return $date!==false && $date->format('Y-m-d')===$value ? $date->startOfDay() : null;
    }

    /**
     * Totales reales por día para los días visibles en la página actual,
     * aunque la paginación corte el listado.
     *
     * @return array<string, array{count:int, total:float}>
     */
    private function daySummaries($query,$orders): array{
        $days=$orders->getCollection()
            ->pluck('created_at')
            ->filter()
            ->map(fn($date)=>$date->toDateString())
            ->unique()
            ->values();

        if ($days->isEmpty()) {
            return [];
        }

        $rows=$query
            ->selectRaw('DATE(created_at) as day, COUNT(*) as order_count, COALESCE(SUM(total), 0) as day_total')
            ->whereIn(DB::raw('DATE(created_at)'),$days->all())
            ->groupBy('day')
            ->get();

        $summaries=[];

        foreach ($rows as $row) {
            $summaries[(string)$row->day]=[
                'count'=>(int)$row->order_count,
                'total'=>(float)$row->day_total,
            ];
        }

        return $summaries;
    }

    public function index(Request $request){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);
        $orders=$r->orders()->with(['items','table'])->whereIn('status',['pending','accepted','preparing','ready','delivered'])->latest()->get();
        return view('restaurant.orders.index',compact('orders','r'));
    }
    public function poll(Request $request){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);

        $user=$request->user();
        $isWaiter=$user->isWaiter();
        $canViewMoney=$user->canViewFinance();
        $canBrowseHistory=$user->isOwner();

        $activeStatuses=['pending','accepted','preparing','ready','delivered'];
        $dateParam=trim((string)$request->query('date',''));
        $range=$canBrowseHistory
            ? $this->boardDayRange($r,$dateParam)
            : $r->dayRange($r->todayDateString());

        $query=$r->orders()
            ->whereIn('order_type', $isWaiter ? ['dine_in'] : ['dine_in','delivery'])
            ->when($range!==null,fn($query)=>$query->whereBetween('created_at',$range));

        $activeQuery=(clone $query)->whereIn('status',$activeStatuses);

        $count=(clone $activeQuery)->count();
        $pending=(clone $activeQuery)->where('status','pending')->count();
        $latestOrderId=(int)((clone $r->orders()->whereIn('order_type', $isWaiter ? ['dine_in'] : ['dine_in','delivery']))->max('id') ?? 0);
        $latestUpdate=(string)((clone $activeQuery)->max('updated_at') ?? '');
        $reception=$r->orderReceptionState();
        $orders=(clone $activeQuery)->with(['items','table'])->latest()->get();

        return response()->json([
            'count'=>$count,
            'pending'=>$pending,
            'latest_order_id'=>$latestOrderId,
            'latest_update'=>$latestUpdate,
            'reception_state'=>$reception['state'],
            'reception_source'=>$reception['source'],
            'reception_label'=>$reception['label'],
            'orders'=>$orders->map(fn($o)=>['id'=>$o->id,'number'=>$o->order_number,'table'=>$o->table?->name??'Sin mesa','status'=>$o->status,'total'=>$canViewMoney?(float)$o->total:null,'estimated_minutes'=>$o->estimated_minutes,'estimated_at'=>$o->estimated_at?->toIso8601String(),'created_at'=>$o->created_at->toIso8601String()]),
        ]);
    }
    public function update(Request $request, Order $order){
        $r=$request->user()->business?->restaurant; abort_unless($r && (int) $order->restaurant_id===(int) $r->id,403);
        // El mesero no gestiona pedidos de domicilio/WhatsApp.
        abort_unless($request->user()->canOperateOrderType($order->order_type),403);
        $data=$request->validate(['status'=>['required','in:'.implode(',', OrderStatusTransitionService::requestableStatuses())],'estimated_minutes'=>['nullable','integer','min:1','max:300'],'cancellation_reason'=>['required_if:status,cancelled','nullable','string','max:500']], [
            'status.required'=>'No se pudo identificar la acción del pedido. Inténtalo nuevamente.',
            'status.in'=>'La acción seleccionada para el pedido no es válida. Recarga la página e inténtalo nuevamente.',
            'estimated_minutes.integer'=>'El tiempo estimado debe ser un número entero de minutos. Escribe solo cifras.',
            'estimated_minutes.min'=>'El tiempo estimado debe ser al menos 1 minuto. Aumenta el valor.',
            'estimated_minutes.max'=>'El tiempo estimado es demasiado alto. Máximo 300 minutos; redúcelo.',
            'cancellation_reason.required_if'=>'Indica el motivo de cancelación del pedido.',
            'cancellation_reason.max'=>'El motivo de cancelación es demasiado largo. Máximo 500 caracteres; acórtalo.',
        ], [
            'status'=>'estado','estimated_minutes'=>'tiempo estimado','cancellation_reason'=>'motivo de cancelación',
        ]);
        $status=$data['status'];

        abort_unless(OrderStatusTransitionService::canTransition($order->status,$status),422,'Ese cambio de estado no es válido.');

        $role=$request->user()->role;
        abort_unless(OrderStatusTransitionService::isAllowedForRole($role,$status),403);

        OrderStatusTransitionService::apply($order,$status,$data['estimated_minutes']??null);

        if($status==='cancelled'){
            $order->update([
                'cancellation_reason'=>trim((string)($data['cancellation_reason']??'')),
                'cancelled_by'=>$request->user()->id,
            ]);

            app(OrderInventoryService::class)->restore($order);
        }

        $order->histories()->create(['user_id'=>$request->user()->id,'status'=>$status]);

        $order->refresh()->loadMissing(['restaurant','zone','table','items']);

        return back()->with('ok','Pedido actualizado.');
    }

    /**
     * Valida o rechaza el pago de un pedido. Solo owner y cashier (caja/pagos).
     * Al validar, un pedido pendiente pasa a preparación.
     */
    public function payment(Request $request, Order $order){
        $restaurant=$request->user()->business?->restaurant;
        abort_unless($restaurant && (int)$order->restaurant_id===(int)$restaurant->id,403);
        abort_unless($request->user()->canValidatePayments(),403);

        $data=$request->validate([
            'decision'=>['required','in:approve,reject'],
            'note'=>['nullable','string','max:120'],
        ], [
            'decision.required'=>'No se pudo identificar la decisión del pago. Inténtalo nuevamente.',
            'decision.in'=>'La decisión del pago no es válida. Elige aprobar o rechazar.',
            'note.max'=>'El motivo es demasiado largo. Máximo 120 caracteres; acórtalo.',
        ], [
            'decision'=>'decisión','note'=>'motivo',
        ]);

        $decision=$data['decision'];
        $note=trim((string)($data['note']??''));
        $alreadyPaid=false;

        \Illuminate\Support\Facades\DB::transaction(function() use ($order,$request,$decision,$note,$restaurant,&$alreadyPaid){
            $order=Order::query()
                ->where('restaurant_id', $restaurant->id)
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Un pago ya validado no puede volver atrás: ni aprobarse de nuevo
            // ni, sobre todo, rechazarse (lo que antes lo degradaba a "failed").
            if ((string) $order->payment_status === 'paid') {
                $alreadyPaid=true;
                return;
            }

            if ($decision==='approve') {
                $updates=['payment_status'=>'paid'];

                if ($order->paid_at===null) {
                    $updates['paid_at']=now();
                }

                $order->update($updates);

                if ($order->status==='pending') {
                    OrderStatusTransitionService::apply($order,'preparing');
                }

                $order->histories()->create([
                    'user_id'=>$request->user()->id,
                    'status'=>$order->status,
                    'note'=>$note!=='' ? 'Pago validado. '.$note : 'Pago validado.',
                ]);

                return;
            }

            $order->update(['payment_status'=>'failed']);

            $order->histories()->create([
                'user_id'=>$request->user()->id,
                'status'=>$order->status,
                'note'=>$note!=='' ? 'Pago rechazado. '.$note : 'Pago rechazado.',
            ]);
        });

        $order->refresh();

        if ($alreadyPaid) {
            return $this->paymentResponse($request,$order,'approve','El pago ya estaba validado.');
        }

        if ($decision==='reject') {
            $this->notifyPaymentRejected($restaurant, $order, $note);
        }

        return $this->paymentResponse($request,$order,$decision,$decision==='approve'
            ? 'Pago aprobado. El pedido quedó en preparación.'
            : 'Comprobante rechazado. Se avisó al cliente y el pedido sigue pendiente.');
    }

    /**
     * Responde al panel tradicional con una redirección y, cuando la validación
     * llega por el modal de la lista de pedidos (fetch), con JSON para actualizar
     * la tarjeta sin recargar la página.
     */
    private function paymentResponse(Request $request, Order $order, string $decision, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => $message,
                'decision' => $decision,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'payment_status' => $order->payment_status,
                'paid_at' => $order->paid_at?->toIso8601String(),
            ]);
        }

        return back()->with('ok',$message);
    }

    /**
     * Avisa al cliente que su comprobante fue rechazado y que puede reenviar
     * uno claro o cambiar a efectivo. El pedido conserva todos sus datos.
     */
    private function notifyPaymentRejected($restaurant, Order $order, string $note): void
    {
        $to = trim((string) $order->customer_phone);

        if ($to === '') {
            return;
        }

        $reason = $note !== '' ? ' Motivo: '.$note.'.' : '';
        $text = 'No pudimos validar tu comprobante.'.$reason
            .' Envía una foto o captura clara del comprobante o cámbiate a pago en efectivo.'
            .' Tu pedido '.$order->order_number.' sigue en revisión, sin perder tus datos.';

        try {
            app(WhatsAppNotificationService::class)->send($restaurant, $to, $text, [
                'event' => 'payment_rejected',
                'restaurant_id' => $restaurant?->id,
                'order_id' => $order->id,
                'channel' => 'whatsapp',
                'source' => 'panel_payment_validation',
            ]);
        } catch (\Throwable $e) {
            Log::warning('No se pudo avisar al cliente del comprobante rechazado.', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Sirve el comprobante del pedido dentro del panel (disco local o público).
     */
    public function paymentProof(Request $request, Order $order)
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant && (int) $order->restaurant_id === (int) $restaurant->id, 403);

        $path = trim((string) $order->payment_proof_path);
        abort_if($path === '', 404);

        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return Storage::disk($disk)->response($path);
            }
        }

        abort(404);
    }
}
