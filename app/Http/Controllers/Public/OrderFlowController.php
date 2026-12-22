<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Services\EstimatedTimeService;
use App\Services\OrderCreationService;
use App\Services\PaymentMethodsService;
use App\Services\PaymentProofService;
use App\Services\TableSessionService;
use App\Services\WhatsAppNotificationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderFlowController extends Controller
{
    public function __construct(
        private OrderCreationService $orders,
        private PaymentMethodsService $payments,
        private PaymentProofService $paymentProofs,
        private TableSessionService $tableSessions,
    ) {}

    public function dineIn(Request $request, string $token, EstimatedTimeService $etaService, WhatsAppNotificationService $whatsappService)
    {
        $table = RestaurantTable::query()
            ->where('token', $token)
            ->where('active', true)
            ->firstOrFail();

        $restaurant = $table->restaurant;

        abort_unless($restaurant instanceof Restaurant, 404);

        $this->decodeItems($request);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.OrderCreationService::MAX_ITEMS],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.combo_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.OrderCreationService::MAX_QUANTITY_PER_ITEM],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'payment_method' => ['nullable', 'string', 'max:30'],
            'cash_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
            'diner_alias' => ['nullable', 'string', 'max:80'],
            'guest_token' => ['nullable', 'string', 'max:64'],
            'origin' => ['nullable', 'in:qr,nfc,direct'],
        ], [
            'items.required' => 'Agrega al menos un producto antes de enviar el pedido.',
            'items.array' => 'Los productos del pedido no son válidos. Recarga la página e inténtalo de nuevo.',
            'items.min' => 'Agrega al menos un producto antes de enviar el pedido.',
            'items.max' => 'El pedido supera el máximo de productos permitidos. Quita algunos.',
            'items.*.product_id.required' => 'Uno de los productos ya no está disponible. Recarga el menú e inténtalo de nuevo.',
            'items.*.quantity.required' => 'Indica la cantidad de cada producto. Escribe al menos 1.',
            'items.*.quantity.min' => 'La cantidad mínima por producto es 1. Ajusta el valor.',
            'items.*.quantity.max' => 'La cantidad máxima por producto se superó. Reduce el valor.',
            'items.*.notes.max' => 'La nota del producto es demasiado larga. Máximo 500 caracteres.',
            'notes.max' => 'La nota es demasiado larga. Máximo 500 caracteres; acórtala.',
            'customer_phone.max' => 'El teléfono es demasiado largo. Máximo 40 caracteres; acórtalo.',
            'payment_method.max' => 'El medio de pago no es válido. Vuelve a elegir uno de la lista.',
            'cash_amount.numeric' => 'El monto con el que pagas debe ser un número. Corrígelo.',
            'cash_amount.min' => 'El monto con el que pagas no puede ser negativo.',
            'payment_proof.file' => 'El comprobante debe ser un archivo válido.',
            'payment_proof.mimes' => 'El comprobante debe ser una imagen JPG, PNG o WEBP.',
            'payment_proof.max' => 'El comprobante es demasiado grande. Usa una imagen de máximo 5 MB.',
        ], [
            'items' => 'productos del pedido',
            'notes' => 'nota del pedido',
            'customer_phone' => 'teléfono',
            'payment_method' => 'medio de pago',
            'cash_amount' => 'monto con el que pagas',
            'payment_proof' => 'comprobante de pago',
        ]);

        $idempotencyKey = trim((string) $request->input('idempotency_key', ''));

        if ($idempotencyKey === '') {
            $idempotencyKey = (string) Str::uuid();
        }

        $existing = $this->tableSessions->findRoundByKey($idempotencyKey);

        if ($existing instanceof \App\Models\OrderRound) {
            if ((int) $existing->restaurant_table_id !== (int) $table->id) {
                throw ValidationException::withMessages([
                    'idempotency_key' => 'La clave de envío ya fue utilizada en otra mesa. Recarga la página e inténtalo de nuevo.',
                ]);
            }

            $existingOrder = $existing->order;

            if ($existingOrder instanceof Order) {
                $payload = $this->orderResponse($existingOrder, $table->id, null);
                $payload['round'] = [
                    'id' => $existing->id,
                    'round_number' => $existing->round_number,
                    'label' => $existing->fullLabel(),
                    'code' => $existing->roundLabel(),
                    'status' => $existing->status,
                ];

                return response()->json($payload, 200);
            }
        }

        $this->guardPayment($request, $restaurant, $data['payment_method'] ?? null);

        $proof = $this->storePaymentProof($request, $restaurant);
        $data = array_merge($data, $proof);

        $context = $request->hasSession() ? $request->session()->get('customer_table_'.$restaurant->id) : null;
        $origin = $data['origin']
            ?? $request->query('via')
            ?? (is_array($context) ? ($context['origin'] ?? null) : null)
            ?? 'direct';

        try {
            $result = $this->tableSessions->submitRound($table, $data, $idempotencyKey, [
                'origin' => $origin,
                'diner_alias' => $data['diner_alias'] ?? null,
                'guest_token' => $data['guest_token'] ?? null,
                'session_token' => is_array($context) ? ($context['session_token'] ?? null) : null,
            ]);
        } catch (ValidationException $e) {
            $this->paymentProofs->delete($proof['payment_proof_path'] ?? null);

            throw $e;
        }

        if (! $result['created']) {
            $this->paymentProofs->delete($proof['payment_proof_path'] ?? null);
        }

        $order = $result['order'];
        $round = $result['round'];

        $payload = $this->orderResponse($order, $table->id, null);
        $payload['round'] = [
            'id' => $round->id,
            'round_number' => $round->round_number,
            'label' => $round->fullLabel(),
            'code' => $round->roundLabel(),
            'status' => $round->status,
            'status_label' => $round->statusLabel(),
            'requires_confirmation' => (bool) $round->requires_confirmation,
            'confirmed_at' => $round->confirmed_at?->toIso8601String(),
            'origin' => $round->origin,
            'diner_alias' => $round->diner_alias,
            'items' => $round->items->map(fn ($item) => [
                'product_name' => $item->product_name,
                'quantity' => (int) $item->quantity,
                'notes' => $item->notes,
            ])->values()->all(),
        ];

        return response()->json($payload, $result['created'] ? 201 : 200);
    }

    public function delivery(Request $request, EstimatedTimeService $etaService, WhatsAppNotificationService $whatsappService)
    {
        $this->decodeItems($request);

        $base = $request->validate([
            'restaurant_id' => ['required', 'integer'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ], [
            'restaurant_id.required' => 'No se pudo identificar el restaurante. Recarga la página e inténtalo de nuevo.',
            'restaurant_id.integer' => 'El restaurante no es válido. Recarga la página e inténtalo de nuevo.',
            'idempotency_key.required' => 'No se pudo registrar el pedido de forma segura. Recarga la página e inténtalo de nuevo.',
            'idempotency_key.max' => 'No se pudo registrar el pedido de forma segura. Recarga la página e inténtalo de nuevo.',
        ], [
            'restaurant_id' => 'restaurante',
            'idempotency_key' => 'clave del pedido',
        ]);

        $restaurant = Restaurant::query()->findOrFail((int) $base['restaurant_id']);

        $idempotencyKey = trim((string) $base['idempotency_key']);

        $existing = $this->orders->findExistingOrder($restaurant, OrderCreationService::ORDER_TYPE_DELIVERY, $idempotencyKey);

        if ($existing instanceof Order) {
            return response()->json($this->orderResponse($existing, null, $existing->zone_id), 200);
        }

        $request->validate([
            'payment_method' => ['nullable', 'string', 'max:30'],
            'cash_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'payment_method.max' => 'El medio de pago no es válido. Vuelve a elegir uno de la lista.',
            'cash_amount.numeric' => 'El monto con el que pagas debe ser un número. Corrígelo.',
            'cash_amount.min' => 'El monto con el que pagas no puede ser negativo.',
            'payment_proof.file' => 'El comprobante debe ser un archivo válido.',
            'payment_proof.mimes' => 'El comprobante debe ser una imagen JPG, PNG o WEBP.',
            'payment_proof.max' => 'El comprobante es demasiado grande. Usa una imagen de máximo 5 MB.',
        ], [
            'payment_method' => 'medio de pago',
            'cash_amount' => 'monto con el que pagas',
            'payment_proof' => 'comprobante de pago',
        ]);

        $this->guardPayment($request, $restaurant, $request->input('payment_method'));

        $proof = $this->storePaymentProof($request, $restaurant);
        $data = array_merge($request->all(), $proof);

        try {
            $order = $this->orders->createDelivery($restaurant, $data, [
                'require_location' => $request->route() !== null,
            ]);
        } catch (QueryException $e) {
            $existing = $this->recoverIdempotentOrder($e, $restaurant, OrderCreationService::ORDER_TYPE_DELIVERY, $idempotencyKey, $proof);

            return response()->json($this->orderResponse($existing, null, $existing->zone_id), 200);
        }

        return response()->json($this->orderResponse($order, null, $order->zone_id), $order->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Si dos envíos simultáneos con la misma clave chocan contra el índice
     * único, devolvemos el pedido que ganó la carrera y borramos el archivo
     * recién subido para no dejar comprobantes huérfanos.
     */
    private function recoverIdempotentOrder(QueryException $e, Restaurant $restaurant, string $orderType, string $idempotencyKey, array $proof): Order
    {
        if ($idempotencyKey !== '' && $this->isUniqueConstraintViolation($e)) {
            $existing = $this->orders->findExistingOrder($restaurant, $orderType, $idempotencyKey);

            if ($existing instanceof Order) {
                $this->paymentProofs->delete($proof['payment_proof_path'] ?? null);

                return $existing;
            }
        }

        throw $e;
    }

    private function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        $message = strtolower($e->getMessage());

        return $sqlState === '23000'
            || $driverCode === 1062
            || str_contains($message, 'unique')
            || str_contains($message, 'duplicate');
    }

    /**
     * FormData envía "items" como texto JSON; lo decodificamos para que la
     * validación de Laravel y el servicio de pedidos reciban un arreglo real.
     */
    private function decodeItems(Request $request): void
    {
        if ($request->has('items') && is_string($request->input('items'))) {
            $decoded = json_decode((string) $request->input('items'), true);

            if (is_array($decoded)) {
                $request->merge(['items' => $decoded]);
            }
        }
    }

    private function guardPayment(Request $request, Restaurant $restaurant, ?string $method): void
    {
        $method = strtolower(trim((string) $method));
        $enabled = $this->payments->enabledKeys($restaurant);

        if ($method !== '' && $enabled !== [] && ! in_array($method, $enabled, true)) {
            throw ValidationException::withMessages([
                'payment_method' => 'El medio de pago seleccionado no está disponible. Elige otro de la lista.',
            ]);
        }

        $digital = $method !== '' && $this->payments->isDigital($method);

        if ($digital && $this->payments->proofRequired($restaurant) && ! $request->hasFile('payment_proof')) {
            throw ValidationException::withMessages([
                'payment_proof' => 'Adjunta el comprobante de pago (JPG, PNG o WEBP de hasta 5 MB) para continuar.',
            ]);
        }
    }

    /**
     * @return array{payment_proof_path?: string, payment_proof_name?: string}
     */
    private function storePaymentProof(Request $request, Restaurant $restaurant): array
    {
        if (! $restaurant->paymentProofAlertsEnabled()) {
            return [];
        }

        if (! $request->hasFile('payment_proof')) {
            return [];
        }

        $proof = $this->paymentProofs->storeUploadedFile($restaurant, $request->file('payment_proof'));

        return [
            'payment_proof_path' => $proof['path'],
            'payment_proof_name' => $proof['name'],
        ];
    }

    private function orderResponse(Order $order, ?int $tableId, ?int $zoneId): array
    {
        $reference = [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'tracking_token' => $order->tracking_token,
            'order_type' => $order->order_type,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'restaurant_id' => $order->restaurant_id,
            'restaurant_table_id' => $order->restaurant_table_id ?? $tableId,
            'zone_id' => $order->zone_id ?? $zoneId,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'customer_address' => $order->customer_address,
            'delivery_latitude' => $order->delivery_latitude,
            'delivery_longitude' => $order->delivery_longitude,
            'delivery_reference' => $order->delivery_reference,
            'maps_url' => $order->delivery_latitude !== null && $order->delivery_longitude !== null
                ? 'https://www.google.com/maps/search/?api=1&query='.$order->delivery_latitude.','.$order->delivery_longitude
                : null,
            'subtotal' => (float) $order->subtotal,
            'discount_total' => (float) $order->discount_total,
            'promotion_label' => $order->promotion_label,
            'delivery_fee' => (float) $order->delivery_fee,
            'total' => (float) $order->total,
            'estimated_minutes' => $order->estimated_minutes,
            'estimated_at' => $order->estimated_at?->toIso8601String(),
            'idempotency_key' => $order->idempotency_key,
            'created_at' => $order->created_at?->toIso8601String(),
            'items' => $order->items->map(fn ($item) => [
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'quantity' => $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'subtotal' => (float) $item->subtotal,
                'discount_total' => (float) $item->discount_total,
                'notes' => $item->notes,
            ])->values()->all(),
        ];

        $notification = $order->getAttribute('__notification');
        $ownerNotification = $order->getAttribute('__owner_notification');
        $ownerNotified = is_array($ownerNotification)
            && ($ownerNotification['success'] ?? false) === true
            && (string) ($ownerNotification['driver'] ?? '') !== WhatsAppNotificationService::PROVIDER_WA_ME;

        return [
            'ok' => true,
            'order' => $reference,
            'reference' => $reference,
            'order_type' => $order->order_type,
            'status' => $order->status,
            'estimated_minutes' => $order->estimated_minutes,
            'estimated_at' => $order->estimated_at?->toIso8601String(),
            'subtotal' => (float) $order->subtotal,
            'discount_total' => (float) $order->discount_total,
            'promotion_label' => $order->promotion_label,
            'delivery_fee' => (float) $order->delivery_fee,
            'total' => (float) $order->total,
            'notification' => $notification,
            'whatsapp_sent' => $ownerNotified,
            'whatsapp_driver' => is_array($ownerNotification) ? ($ownerNotification['driver'] ?? null) : null,
            'fallback' => (bool) ($notification['fallback'] ?? $notification['fallback_used'] ?? false),
            'localStorage' => [
                'key' => 'nfc_restaurante_laravel.order.'.($order->id ?? $order->order_number),
                'value' => $reference,
            ],
        ];
    }
}
