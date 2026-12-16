<?php

namespace App\Services\WhatsApp\Incoming;

use App\Http\Controllers\Public\OrderFlowController;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\WhatsappSession;
use App\Models\Zone;
use App\Services\EstimatedTimeService;
use App\Services\WhatsAppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class IncomingWhatsAppService
{
    private const ORDER_TYPES = ['dine_in', 'delivery'];

    private const MAX_ITEMS = 30;

    private const MAX_QUANTITY_PER_ITEM = 20;

    public function __construct(
        private WhatsAppNotificationService $whatsapp,
        private EstimatedTimeService $etaService,
        private OrderFlowController $orderFlow,
    ) {}

    public function handle(string $provider, Restaurant $restaurant, array $payload): array
    {
        $adapter = WhatsAppAdapterFactory::make($provider);

        if (! $adapter->supports($payload)) {
            return ['ok' => true, 'ignored' => 'non_message_event'];
        }

        $message = $adapter->normalize($payload);

        if ($message === null) {
            return ['ok' => true, 'ignored' => 'non_text_or_empty'];
        }

        if ($message->fromMe) {
            return ['ok' => true, 'ignored' => 'from_me'];
        }

        $phone = $this->normalizePhone($message->phone, $restaurant);

        if ($phone === '' || $phone === null) {
            return ['ok' => true, 'ignored' => 'no_phone'];
        }

        if ($this->isOwnNumber($restaurant, $phone)) {
            return ['ok' => true, 'ignored' => 'own_number_loop'];
        }

        $session = $this->session($restaurant, $phone);

        if ($message->messageId !== null && $message->messageId !== '' && $message->messageId === $session->last_message_id) {
            return ['ok' => true, 'ignored' => 'duplicate_message_id'];
        }

        $session->forceFill(['last_interaction_at' => now()]);

        if ($message->messageId !== null && $message->messageId !== '') {
            $session->last_message_id = $message->messageId;
        }

        $reply = $this->dispatch($restaurant, $session, $phone, $message->text);

        $session->save();

        if ($reply !== null && trim($reply) !== '') {
            $this->reply($restaurant, $phone, $reply, $session);
        }

        return ['ok' => true, 'restaurant_id' => $restaurant->id, 'phone' => $phone, 'replied' => $reply !== null];
    }

    public function session(Restaurant $restaurant, string $phone): WhatsappSession
    {
        $session = WhatsappSession::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('phone', $phone)
            ->first();

        if ($session instanceof WhatsappSession) {
            return $session;
        }

        return WhatsappSession::query()->create([
            'restaurant_id' => $restaurant->id,
            'phone' => $phone,
            'state' => 'idle',
            'cart_data' => [],
            'last_message_id' => null,
            'last_interaction_at' => now(),
        ]);
    }

    private function dispatch(Restaurant $restaurant, WhatsappSession $session, string $phone, string $text): ?string
    {
        $text = trim($text);

        $parts = preg_split('/\s+/', $text) ?: [];
        $split2 = preg_split('/\s+/', $text, 2) ?: [];

        $first = Str::lower(Str::ascii((string) ($parts[0] ?? '')));
        $arg1 = $parts[1] ?? null;
        $arg2 = $parts[2] ?? null;
        $rest = isset($split2[1]) ? trim($split2[1]) : '';

        if (in_array($first, ['reset', 'reiniciar', 'cancelar', 'vaciar'], true)) {
            return $this->reset($session);
        }

        if (in_array($first, ['menu', 'menú', 'carta', 'productos', 'products'], true)) {
            return $this->menuReply($restaurant);
        }

        if (in_array($first, ['zonas', 'zona', 'zones'], true) && $session->state !== 'delivery') {
            return $this->zonesReply($restaurant);
        }

        if (in_array($first, ['pedido', 'estado', 'estatus', 'tracking', 'seguimiento', 'order'], true)) {
            return $this->orderStatusReply($restaurant, $arg1, $session);
        }

        if (in_array($first, ['dine_in', 'dine-in', 'dinein', 'mesa', 'table', 'local'], true)) {
            return $this->startDineIn($restaurant, $session, $arg1);
        }

        if (in_array($first, ['delivery', 'domicilio', 'envio', 'envío'], true) && $session->state !== 'delivery') {
            return $this->startDelivery($restaurant, $session);
        }

        if (in_array($first, ['agregar', 'add', 'añadir', 'anadir'], true)) {
            return $this->addItem($restaurant, $session, $arg1, $arg2);
        }

        if ($first === 'zona_id' && $session->state === 'delivery') {
            return $this->setField($session, 'zone_id', $arg1);
        }

        if ($first === 'nombre' && $session->state === 'delivery') {
            return $this->setField($session, 'customer_name', $rest !== '' ? $rest : $arg1);
        }

        if (in_array($first, ['direccion', 'dirección', 'address'], true) && $session->state === 'delivery') {
            return $this->setField($session, 'customer_address', $rest !== '' ? $rest : $arg1);
        }

        if (in_array($first, ['confirmar', 'confirm', 'enviar'], true)) {
            return $this->confirmOrder($restaurant, $session, $phone);
        }

        return $this->helpReply($restaurant, $session);
    }

    private function reset(WhatsappSession $session): string
    {
        $session->state = 'idle';
        $session->cart_data = [];

        return 'Listo, reinicié tu sesión. Escribe "menu", "zonas", "dine_in <token-mesa>", "delivery" o "pedido <referencia>".';
    }

    private function menuReply(Restaurant $restaurant): string
    {
        $products = Product::query()
            ->where('restaurant_id', $restaurant->id)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        if ($products->isEmpty()) {
            return 'No hay productos registrados en el menú en este momento.';
        }

        $lines = $products->map(function (Product $p) {
            $isSoldOut = ! $p->is_available
                || $p->is_sold_out
                || ($p->stock !== null && (int) $p->stock <= 0);
            $status = $isSoldOut ? ' (AGOTADO)' : '';
            $stock = $p->stock !== null ? " (stock {$p->stock})" : '';

            return '- #'.$p->id.' '.$p->name.': '.number_format((float) $p->price, 2, ',', '.').$status.$stock;
        })->implode("\n");

        return "Menú disponible:\n".$lines."\n\nPara pedir: dine_in <token-mesa> / delivery y luego agregar <product_id> <cantidad>; confirmar.";
    }

    private function zonesReply(Restaurant $restaurant): string
    {
        if ($restaurant->deliveryPausedNow()) {
            return 'El servicio a domicilio está pausado en este momento. No hay zonas disponibles para pedir ahora.';
        }

        $zones = Zone::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('active', true)
            ->orderBy('name')
            ->get();

        if ($zones->isEmpty()) {
            return 'No hay zonas activas para domicilio.';
        }

        $lines = $zones->map(function (Zone $z) {
            return '- #'.$z->id.' '.$z->name.': envío '.number_format((float) $z->delivery_fee, 2, ',', '.').', ~'.$z->estimated_minutes.' min';
        })->implode("\n");

        return "Zonas activas:\n".$lines;
    }

    private function orderStatusReply(Restaurant $restaurant, ?string $reference, WhatsappSession $session): string
    {
        $reference = $reference !== null && trim($reference) !== ''
            ? trim($reference)
            : (string) ($session->cart_data['last_order']['tracking_token'] ?? $session->cart_data['last_order']['order_number'] ?? '');

        if ($reference === '') {
            return 'Indica la referencia: pedido <tracking_token|order_number>.';
        }

        $order = Order::query()
            ->with(['table', 'zone', 'items', 'histories'])
            ->where('restaurant_id', $restaurant->id)
            ->whereIn('order_type', self::ORDER_TYPES)
            ->where(function ($query) use ($reference) {
                $query->where('tracking_token', $reference)
                    ->orWhere('order_number', $reference);
            })
            ->latest()
            ->first();

        if (! $order instanceof Order) {
            return 'No encontré ese pedido en este restaurante.';
        }

        try {
            $eta = $this->etaService->estimate($order);
        } catch (\Throwable $e) {
            $eta = [];
        }

        $estimatedMinutes = $order->estimated_minutes ?? ($eta['estimated_minutes'] ?? null);
        $estimatedAt = $order->estimated_at?->toIso8601String() ?? ($eta['estimated_at'] ?? null);

        $lines = $order->items->map(fn ($i) => $i->quantity.' x '.$i->product_name)->implode(', ');

        $histories = $order->histories->take(3)->map(function (OrderStatusHistory $h) {
            return $h->status.($h->note ? ' ('.$h->note.')' : '').' '.($h->created_at?->format('H:i') ?? '');
        })->implode('; ');

        $where = $order->order_type === 'delivery'
            ? 'domicilio '.$order->zone?->name
            : 'mesa '.$order->table?->name;

        return implode("\n", array_filter([
            'Pedido '.$order->order_number.' ('.$order->order_type.', '.$where.')',
            'Estado: '.$order->status.' / pago '.$order->payment_status,
            'Tiempo estimado: '.($estimatedMinutes !== null ? $estimatedMinutes.' min' : '—').($estimatedAt ? ' (~'.$estimatedAt.')' : ''),
            $lines !== '' ? 'Ítems: '.$lines : null,
            'Total: '.number_format((float) $order->total, 2, ',', '.'),
            $histories !== '' ? 'Historial: '.$histories : null,
            'Referencia: '.$order->tracking_token,
        ]));
    }

    private function startDineIn(Restaurant $restaurant, WhatsappSession $session, ?string $tableToken): string
    {
        if ($tableToken === null || trim($tableToken) === '') {
            return 'Indica el token de la mesa: dine_in <token-mesa>.';
        }

        $table = RestaurantTable::query()
            ->where('token', trim($tableToken))
            ->where('restaurant_id', $restaurant->id)
            ->where('active', true)
            ->first();

        if (! $table instanceof RestaurantTable) {
            return 'Mesa no encontrada o inactiva en este restaurante.';
        }

        $cart = $session->cart_data ?? [];
        $cart['table_token'] = $table->token;
        $cart['order_type'] = 'dine_in';
        $cart['items'] = $cart['items'] ?? [];

        $session->state = 'dine_in';
        $session->cart_data = $cart;

        return 'Mesa '.$table->name.'. Agrega productos: agregar <product_id> <cantidad>. Ver menu. Luego confirmar.';
    }

    private function startDelivery(Restaurant $restaurant, WhatsappSession $session): string
    {
        $cart = $session->cart_data ?? [];
        $cart['order_type'] = 'delivery';
        $cart['items'] = $cart['items'] ?? [];
        $cart['idempotency_key'] = $cart['idempotency_key'] ?? 'wa-'.(string) Str::uuid();

        $session->state = 'delivery';
        $session->cart_data = $cart;

        $zones = $this->zonesReply($restaurant);

        return "Domicilio.\n".$zones."\n\nzona_id <id>, nombre <nombre>, direccion <direccion>, agregar <product_id> <cantidad>, confirmar.";
    }

    private function addItem(Restaurant $restaurant, WhatsappSession $session, ?string $productId, ?string $quantity): string
    {
        if (! in_array($session->state, ['dine_in', 'delivery'], true)) {
            return 'Primero inicia pedido: dine_in <token-mesa> o delivery.';
        }

        if ($productId === null || ! ctype_digit((string) $productId)) {
            return 'Indica product_id: agregar <product_id> <cantidad>.';
        }

        $quantity = $quantity !== null && ctype_digit((string) $quantity) ? (int) $quantity : 1;
        $quantity = max(1, min(self::MAX_QUANTITY_PER_ITEM, $quantity));

        $product = Product::query()
            ->where('restaurant_id', $restaurant->id)
            ->whereKey((int) $productId)
            ->first();

        if (! $product instanceof Product || ! $product->isOrderable()) {
            return 'Producto no disponible en este restaurante.';
        }

        if ($product->stock !== null && $quantity > (int) $product->stock) {
            return 'Solo quedan '.(int) $product->stock.' de '.$product->name.'.';
        }

        $cart = $session->cart_data ?? [];
        $items = $cart['items'] ?? [];

        if (count($items) >= self::MAX_ITEMS && ! isset($items[(int) $productId])) {
            return 'Máximo '.self::MAX_ITEMS.' productos por pedido.';
        }

        $items[(int) $productId] = $quantity;
        $cart['items'] = $items;
        $session->cart_data = $cart;

        return 'Agregado '.$quantity.' x '.$product->name.'. confirmar para enviar.';
    }

    private function setField(WhatsappSession $session, string $field, ?string $value): string
    {
        $value = $value !== null ? trim($value) : '';

        if ($value === '') {
            return 'Falta valor.';
        }

        $cart = $session->cart_data ?? [];
        $cart[$field] = $field === 'zone_id' ? (int) $value : $value;
        $session->cart_data = $cart;

        return 'Guardado '.$field.'.';
    }

    private function confirmOrder(Restaurant $restaurant, WhatsappSession $session, string $phone): string
    {
        $cart = $session->cart_data ?? [];
        $items = [];

        foreach (($cart['items'] ?? []) as $productId => $quantity) {
            $items[] = ['product_id' => (int) $productId, 'quantity' => (int) $quantity];
        }

        if ($items === []) {
            return 'Agrega al menos un producto: agregar <product_id> <cantidad>.';
        }

        $notes = $cart['notes'] ?? null;

        try {
            if ($session->state === 'dine_in') {
                $tableToken = $cart['table_token'] ?? null;

                if ($tableToken === null) {
                    return 'Falta mesa: dine_in <token-mesa>.';
                }

                $table = RestaurantTable::query()
                    ->where('token', $tableToken)
                    ->where('restaurant_id', $restaurant->id)
                    ->where('active', true)
                    ->firstOrFail();

                $request = $this->orderRequest([
                    'items' => $items,
                    'notes' => $notes,
                    'customer_phone' => $phone,
                ]);

                $response = $this->orderFlow->dineIn($request, $table->token, $this->etaService, $this->whatsapp);
            } elseif ($session->state === 'delivery') {
                $zoneId = $cart['zone_id'] ?? null;
                $customerName = $cart['customer_name'] ?? null;
                $customerAddress = $cart['customer_address'] ?? null;

                if ($zoneId === null || $customerName === null || $customerAddress === null) {
                    return 'Faltan datos de domicilio: zona_id, nombre, direccion.';
                }

                $zone = Zone::query()
                    ->where('restaurant_id', $restaurant->id)
                    ->whereKey((int) $zoneId)
                    ->where('active', true)
                    ->first();

                if (! $zone instanceof Zone) {
                    return 'Zona no válida o inactiva en este restaurante.';
                }

                if ($restaurant->deliveryPausedNow()) {
                    return 'El servicio a domicilio está pausado en este momento.';
                }

                $idempotencyKey = (string) ($cart['idempotency_key'] ?? 'wa-'.(string) Str::uuid());

                $request = $this->orderRequest([
                    'restaurant_id' => $restaurant->id,
                    'items' => $items,
                    'zone_id' => $zone->id,
                    'customer_name' => $customerName,
                    'customer_phone' => $phone,
                    'customer_address' => $customerAddress,
                    'notes' => $notes,
                    'idempotency_key' => $idempotencyKey,
                ]);

                $response = $this->orderFlow->delivery($request, $this->etaService, $this->whatsapp);
            } else {
                return 'Primero inicia pedido: dine_in <token-mesa> o delivery.';
            }
        } catch (ValidationException $e) {
            $messages = collect($e->errors())->flatten()->filter()->implode(' ');

            return 'No se pudo crear el pedido: '.($messages !== '' ? $messages : 'datos no válidos.');
        } catch (NotFoundHttpException $e) {
            return 'Recurso no encontrado en este restaurante.';
        } catch (\Throwable $e) {
            report($e);

            return 'No se pudo crear el pedido. Inténtalo de nuevo.';
        }

        $data = $response instanceof JsonResponse ? $response->getData(true) : [];
        $order = $data['order'] ?? $data['reference'] ?? [];

        $reference = [
            'order_id' => $order['id'] ?? null,
            'order_number' => $order['order_number'] ?? null,
            'tracking_token' => $order['tracking_token'] ?? null,
            'restaurant_id' => $restaurant->id,
            'order_type' => $order['order_type'] ?? $session->state,
            'estimated_minutes' => $data['estimated_minutes'] ?? $order['estimated_minutes'] ?? null,
            'estimated_at' => $data['estimated_at'] ?? $order['estimated_at'] ?? null,
            'total' => $data['total'] ?? $order['total'] ?? null,
        ];

        $session->state = 'idle';
        $session->cart_data = ['last_order' => $reference];

        $orderNumber = $order['order_number'] ?? '—';
        $total = ($data['total'] ?? $order['total'] ?? null) !== null
            ? number_format((float) ($data['total'] ?? $order['total']), 2, ',', '.')
            : '—';

        $trackingReference = trim((string) ($order['tracking_token'] ?? '')) ?: (string) $orderNumber;

        return implode("\n", array_filter([
            'Pedido recibido. Está a la espera de validación por el restaurante.',
            'Número de pedido: '.$orderNumber,
            'Referencia: '.($order['tracking_token'] ?? '—'),
            'Total: '.$total,
            'Te avisaremos por WhatsApp cuando cambie el estado de tu pedido.',
            'Puedes consultar el estado escribiendo: pedido '.$orderNumber,
            $trackingReference !== '' && $trackingReference !== '—'
                ? 'Sigue el estado de tu pedido aquí: '.url('/pedido/'.$trackingReference)
                : null,
        ]));
    }

    private function orderRequest(array $data): Request
    {
        $request = Request::create('/', 'POST', $data);
        $request->headers->set('CONTENT_TYPE', 'application/json');
        $request->headers->set('Accept', 'application/json');
        $request->setJson(new InputBag($data));

        return $request;
    }

    private function reply(Restaurant $restaurant, string $phone, string $message, WhatsappSession $session): void
    {
        try {
            $this->whatsapp->send($restaurant, $phone, $message, [
                'event' => 'whatsapp_incoming_reply',
                'restaurant_id' => $restaurant->id,
                'channel' => 'whatsapp',
                'session_state' => $session->state,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function helpReply(Restaurant $restaurant, WhatsappSession $session): string
    {
        $lines = [
            '¡Hola! ¿Qué quieres hacer?',
        ];

        try {
            $menuUrl = route('order.flow.delivery.show', ['restaurant' => $restaurant->id]);
        } catch (\Throwable $e) {
            $menuUrl = null;
        }

        $lines[] = $menuUrl !== null
            ? '1) Ver el menú digital en la página: '.$menuUrl
            : '1) Ver el menú digital en la página del restaurante.';
        $lines[] = $restaurant->ordersAvailability()['state'] === 'open'
            ? '2) Tomar tu pedido aquí mismo con el asistente.'
            : 'Ahora mismo no estamos recibiendo pedidos; puedes revisar el menú y escribirnos más tarde.';
        $lines[] = '';

        return implode("\n", array_merge($lines, [
            'Comandos:',
            'menu - ver productos disponibles',
            'zonas - ver zonas activas'.($restaurant->deliveryPausedNow() ? ' (domicilio pausado)' : ''),
            'dine_in <token-mesa> - pedir en mesa',
            'delivery - pedido a domicilio',
            'agregar <product_id> <cantidad>',
            'zona_id <id> | nombre <nombre> | direccion <direccion>',
            'confirmar - enviar pedido',
            'pedido <tracking_token|order_number> - estado del pedido',
            'reset - reiniciar',
            'Estado actual: '.$session->state,
        ]));
    }

    private function normalizePhone(string $phone, Restaurant $restaurant): ?string
    {
        try {
            return $this->whatsapp->normalizePhone($phone, $this->whatsapp->restaurantConfig($restaurant));
        } catch (\Throwable $e) {
            $digits = preg_replace('/\D+/', '', $phone) ?? '';

            return $digits === '' ? null : $digits;
        }
    }

    private function isOwnNumber(Restaurant $restaurant, string $phone): bool
    {
        try {
            $config = $this->whatsapp->restaurantConfig($restaurant);
        } catch (\Throwable $e) {
            $config = [];
        }

        $candidates = [
            $restaurant->getAttribute('whatsapp'),
            $config['sender_phone'] ?? null,
            $config['phone'] ?? null,
            $config['sender'] ?? null,
        ];

        foreach ($candidates as $own) {
            if (! is_string($own) || trim($own) === '') {
                continue;
            }

            try {
                $ownNormalized = $this->whatsapp->normalizePhone($own, $config);
            } catch (\Throwable $e) {
                $ownNormalized = preg_replace('/\D+/', '', $own) ?? '';
            }

            if ($ownNormalized !== null && $ownNormalized !== '' && $ownNormalized === $phone) {
                return true;
            }
        }

        return false;
    }
}
