<?php

namespace App\Services;

use App\Models\Combo;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\Zone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Punto único de creación de pedidos.
 *
 * Tanto la web (OrderFlowController) como el asistente de WhatsApp reutilizan
 * esta lógica para respetar el aislamiento por restaurant_id, validar stock y
 * precios contra la base de datos y calcular subtotal/envío/total.
 */
class OrderCreationService
{
    public const MAX_ITEMS = 30;

    public const MAX_QUANTITY_PER_ITEM = 20;

    public const ORDER_TYPE_DINE_IN = 'dine_in';

    public const ORDER_TYPE_DELIVERY = 'delivery';

    public const ORDER_STATUS_PENDING = 'pending';

    /**
     * Estado inicial de un pedido nuevo: queda pendiente de validación por el
     * restaurante. En este sistema el equivalente ya existente es "pending".
     */
    public const ORDER_STATUS_AWAITING_VALIDATION = self::ORDER_STATUS_PENDING;

    public function __construct(
        private EstimatedTimeService $etaService,
        private WhatsAppNotificationService $whatsappService,
        private PaymentProofService $paymentProofs,
        private OrderPricingService $pricing,
        private PushNotificationService $push,
    ) {}

    /**
     * Crea un pedido para consumir en mesa (o retiro en local cuando no hay mesa).
     *
     * @param  array{items: array, notes?: ?string, customer_phone?: ?string}  $data
     * @param  array{idempotency_key?: ?string, notify_owner?: bool, notify_push?: bool, source?: string, note?: string, customer_name?: ?string}  $options
     */
    public function createDineIn(Restaurant $restaurant, ?RestaurantTable $table, array $data, array $options = []): Order
    {
        $idempotencyKey = trim((string) ($options['idempotency_key'] ?? ($data['idempotency_key'] ?? '')));
        $notifyOwner = (bool) ($options['notify_owner'] ?? true);
        $notifyPush = (bool) ($options['notify_push'] ?? true);
        $source = $this->normalizeSource($options['source'] ?? null);
        $note = trim((string) ($options['note'] ?? 'Pedido dine_in por token de mesa.')) ?: 'Pedido dine_in por token de mesa.';
        $customerName = $options['customer_name'] ?? null;

        return DB::transaction(function () use ($restaurant, $table, $data, $idempotencyKey, $notifyOwner, $notifyPush, $source, $note, $customerName): Order {
            if ($idempotencyKey !== '') {
                $existing = $this->findExisting($restaurant, self::ORDER_TYPE_DINE_IN, $idempotencyKey);

                if ($existing instanceof Order) {
                    return $existing;
                }
            }

            $validated = $this->validateDineInData($data);

            $this->ensureRestaurantAvailable($restaurant);

            return $this->persistOrder(
                $restaurant,
                self::ORDER_TYPE_DINE_IN,
                $validated,
                [
                    'restaurant_table_id' => $table?->id,
                    'zone_id' => null,
                    'zone' => null,
                    'customer_name' => is_string($customerName) && trim($customerName) !== '' ? trim($customerName) : null,
                    'customer_address' => null,
                    'customer_phone' => $this->normalizeCustomerPhone($data['customer_phone'] ?? null),
                    'delivery_fee' => 0.0,
                    'note' => $note,
                    'source' => $source,
                ],
                $idempotencyKey !== '' ? $idempotencyKey : null,
                $notifyOwner,
                $notifyPush,
            );
        });
    }

    /**
     * Crea un pedido a domicilio.
     *
     * @param  array{items: array, zone_id: int|string, customer_name: string, customer_phone: string, customer_address: string, notes?: ?string, idempotency_key?: ?string}  $data
     * @param  array{notify_owner?: bool, notify_push?: bool, source?: string}  $options
     */
    public function createDelivery(Restaurant $restaurant, array $data, array $options = []): Order
    {
        $idempotencyKey = trim((string) ($data['idempotency_key'] ?? ($options['idempotency_key'] ?? '')));
        $notifyOwner = (bool) ($options['notify_owner'] ?? true);
        $notifyPush = (bool) ($options['notify_push'] ?? true);
        $source = $this->normalizeSource($options['source'] ?? null);
        $requireLocation = (bool) ($options['require_location'] ?? false);

        return DB::transaction(function () use ($restaurant, $data, $idempotencyKey, $notifyOwner, $notifyPush, $source, $requireLocation): Order {
            if ($idempotencyKey !== '') {
                $existing = $this->findExisting($restaurant, self::ORDER_TYPE_DELIVERY, $idempotencyKey);

                if ($existing instanceof Order) {
                    return $existing;
                }
            }

            $validated = $this->validateDeliveryData($data, $requireLocation);

            $this->ensureRestaurantAvailable($restaurant);

            if ($restaurant->deliveryPausedNow()) {
                throw ValidationException::withMessages([
                    'restaurant' => ['El restaurante tiene la entrega pausada (delivery_paused).'],
                ]);
            }

            $zone = Zone::query()
                ->whereKey((int) $validated['zone_id'])
                ->where('restaurant_id', $restaurant->id)
                ->first();

            if (! $zone instanceof Zone || ! $zone->active) {
                throw ValidationException::withMessages([
                    'zone_id' => ['La zona seleccionada no existe, no pertenece al restaurante o no está activa.'],
                ]);
            }

            return $this->persistOrder(
                $restaurant,
                self::ORDER_TYPE_DELIVERY,
                $validated,
                [
                    'restaurant_table_id' => null,
                    'zone_id' => $zone->id,
                    'zone' => $zone,
                    'customer_name' => trim((string) $validated['customer_name']),
                    'customer_address' => trim((string) $validated['customer_address']),
                    'customer_phone' => $this->normalizeCustomerPhone((string) $validated['customer_phone']),
                    'delivery_fee' => (float) $zone->delivery_fee,
                    'note' => 'Pedido delivery.',
                    'source' => $source,
                ],
                $idempotencyKey,
                $notifyOwner,
                $notifyPush,
            );
        });
    }

    /**
     * Busca un pedido ya creado para la misma clave de idempotencia.
     *
     * Se expone para que los controladores puedan resolver un reintento antes
     * de guardar archivos (por ejemplo el comprobante) y evitar huérfanos.
     */
    public function findExistingOrder(Restaurant $restaurant, string $orderType, string $idempotencyKey): ?Order
    {
        $idempotencyKey = trim($idempotencyKey);

        if ($idempotencyKey === '') {
            return null;
        }

        return $this->findExisting($restaurant, $orderType, $idempotencyKey, false);
    }

    private function findExisting(Restaurant $restaurant, string $orderType, string $idempotencyKey, bool $lockForUpdate = true): ?Order
    {
        $query = Order::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('order_type', $orderType)
            ->where('idempotency_key', $idempotencyKey);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $existing = $query->first();

        if ($existing instanceof Order) {
            $existing->load(['items', 'table', 'restaurant', 'zone']);

            return $existing;
        }

        return null;
    }

    private function validateDineInData(array $data): array
    {
        $validator = Validator::make($data, [
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.combo_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.self::MAX_QUANTITY_PER_ITEM],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
            'payment_method' => ['nullable', 'string', 'max:30'],
            'cash_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_proof_path' => ['nullable', 'string', 'max:255'],
            'payment_proof_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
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
            'payment_method.max' => 'El método de pago no es válido. Vuelve a elegir uno de la lista.',
            'customer_phone.max' => 'El teléfono es demasiado largo. Máximo 40 caracteres; acórtalo.',
        ], [
            'items' => 'productos del pedido',
            'notes' => 'nota del pedido',
            'payment_method' => 'método de pago',
            'customer_phone' => 'teléfono',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
    }

    private function validateDeliveryData(array $data, bool $requireLocation = false): array
    {
        $locationRule = $requireLocation ? 'required' : 'nullable';

        $validator = Validator::make($data, [
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.combo_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.self::MAX_QUANTITY_PER_ITEM],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'zone_id' => ['required', 'integer'],
            'customer_name' => ['required', 'string', 'max:120'],
            'customer_phone' => ['required', 'string', 'max:40', 'regex:/\d/'],
            'customer_address' => ['required', 'string', 'max:500'],
            'delivery_latitude' => [$locationRule, 'numeric', 'between:-90,90'],
            'delivery_longitude' => [$locationRule, 'numeric', 'between:-180,180'],
            'delivery_reference' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
            'payment_method' => ['nullable', 'string', 'max:30'],
            'cash_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_proof_path' => ['nullable', 'string', 'max:255'],
            'payment_proof_name' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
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
            'zone_id.required' => 'Selecciona tu zona de entrega. Es obligatoria para pedidos a domicilio.',
            'zone_id.integer' => 'La zona de entrega no es válida. Vuelve a elegir una de la lista.',
            'customer_name.required' => 'El nombre es obligatorio para pedidos a domicilio. Escríbelo para continuar.',
            'customer_name.max' => 'El nombre es demasiado largo. Máximo 120 caracteres; acórtalo.',
            'customer_phone.required' => 'El teléfono es obligatorio para pedidos a domicilio. Escríbelo para continuar.',
            'customer_phone.max' => 'El teléfono es demasiado largo. Máximo 40 caracteres; acórtalo.',
            'customer_phone.regex' => 'Ingresa un número de teléfono válido. Debe incluir al menos un dígito.',
            'customer_address.required' => 'La dirección es obligatoria para pedidos a domicilio. Escríbela para continuar.',
            'customer_address.max' => 'La dirección es demasiado larga. Máximo 500 caracteres; acórtala.',
            'delivery_latitude.numeric' => 'La ubicación del mapa no es válida. Vuelve a colocar el pin o busca tu dirección.',
            'delivery_latitude.required' => 'Marca tu ubicación en el mapa antes de enviar el pedido.',
            'delivery_latitude.between' => 'La latitud de entrega debe estar entre -90 y 90. Vuelve a colocar el pin.',
            'delivery_longitude.numeric' => 'La ubicación del mapa no es válida. Vuelve a colocar el pin o busca tu dirección.',
            'delivery_longitude.required' => 'Marca tu ubicación en el mapa antes de enviar el pedido.',
            'delivery_longitude.between' => 'La longitud de entrega debe estar entre -180 y 180. Vuelve a colocar el pin.',
            'delivery_reference.max' => 'La referencia del mapa es demasiado larga. Máximo 500 caracteres; acórtala.',
            'notes.max' => 'La nota es demasiado larga. Máximo 500 caracteres; acórtala.',
            'payment_method.max' => 'El método de pago no es válido. Vuelve a elegir uno de la lista.',
        ], [
            'items' => 'productos del pedido',
            'zone_id' => 'zona de entrega',
            'customer_name' => 'nombre',
            'customer_phone' => 'teléfono',
            'customer_address' => 'dirección',
            'delivery_latitude' => 'latitud de entrega',
            'delivery_longitude' => 'longitud de entrega',
            'delivery_reference' => 'referencia del mapa',
            'notes' => 'nota del pedido',
            'payment_method' => 'método de pago',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
    }

    private function persistOrder(
        Restaurant $restaurant,
        string $orderType,
        array $data,
        array $context,
        ?string $idempotencyKey,
        bool $notifyOwner,
        bool $notifyPush = true,
    ): Order {
        $pricing = $this->validatedLines(
            $restaurant,
            $data['items'],
            true,
            (float) ($context['delivery_fee'] ?? 0.0),
        );
        $lines = $pricing['lines'];
        $subtotal = $pricing['subtotal'];
        $discountTotal = $pricing['discount_total'];
        $deliveryFee = $pricing['delivery_fee'];
        $total = $pricing['total'];

        $estimatedOrder = new Order;
        $estimatedOrder->setAttribute('restaurant_id', $restaurant->id);
        $estimatedOrder->setAttribute('order_type', $orderType);
        $estimatedOrder->setAttribute('status', self::ORDER_STATUS_AWAITING_VALIDATION);
        $estimatedOrder->setAttribute('zone_id', $context['zone_id']);
        $estimatedOrder->setAttribute('restaurant_table_id', $context['restaurant_table_id']);
        $estimatedOrder->setRelation('restaurant', $restaurant);
        $estimatedOrder->setRelation('zone', $context['zone']);
        $estimatedOrder->setRelation('table', null);

        $estimated = $this->etaService->estimate($estimatedOrder);

        $order = Order::create([
            'restaurant_id' => $restaurant->id,
            'restaurant_table_id' => $context['restaurant_table_id'],
            'zone_id' => $context['zone_id'],
            'order_type' => $orderType,
            'source' => $context['source'] ?? 'web',
            'status' => self::ORDER_STATUS_AWAITING_VALIDATION,
            'payment_status' => 'pending',
            'promotion_id' => $pricing['promotion_id'],
            'promotion_label' => $pricing['promotion_label'],
            'payment_method' => $this->normalizePaymentMethod($data['payment_method'] ?? null),
            'cash_amount' => isset($data['cash_amount']) && $data['cash_amount'] !== '' ? (float) $data['cash_amount'] : null,
            'payment_proof_path' => $data['payment_proof_path'] ?? null,
            'payment_proof_name' => $data['payment_proof_name'] ?? null,
            'idempotency_key' => $idempotencyKey !== null && trim($idempotencyKey) !== '' ? trim($idempotencyKey) : null,
            'customer_name' => $context['customer_name'],
            'customer_phone' => $context['customer_phone'],
            'customer_address' => $context['customer_address'],
            'delivery_latitude' => $data['delivery_latitude'] ?? null,
            'delivery_longitude' => $data['delivery_longitude'] ?? null,
            'delivery_reference' => isset($data['delivery_reference']) ? trim((string) $data['delivery_reference']) : null,
            'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
            'subtotal' => $subtotal,
            'discount_total' => $discountTotal,
            'delivery_fee' => $deliveryFee,
            'total' => $total,
            'estimated_minutes' => $estimated['estimated_minutes'] ?? null,
            'estimated_at' => $estimated['estimated_at'] ?? null,
        ]);

        foreach ($lines as $line) {
            $order->items()->create([
                'product_id' => $line['product_id'],
                'combo_id' => $line['combo_id'] ?? null,
                'item_type' => $line['item_type'] ?? 'product',
                'product_name' => $line['product_name'],
                'unit_price' => $line['unit_price'],
                'quantity' => $line['quantity'],
                'subtotal' => $line['subtotal'],
                'discount_total' => $line['discount_total'],
                'notes' => $line['notes'],
                'metadata' => $line['metadata'] ?? null,
            ]);
        }

        $order->histories()->create([
            'status' => self::ORDER_STATUS_AWAITING_VALIDATION,
            'note' => $context['note'] ?? null,
        ]);

        $proofPath = trim((string) ($data['payment_proof_path'] ?? ''));

        if ($proofPath !== '') {
            $this->paymentProofs->attach(
                $order,
                $proofPath,
                $data['payment_proof_name'] ?? null,
                (string) ($context['source'] ?? 'web'),
            );
        }

        $order->setRelation('restaurant', $restaurant);
        $order->setRelation('zone', $context['zone']);
        $order->load(['items', 'table']);
        $order->loadMissing(['restaurant', 'zone', 'table']);

        if ($notifyPush && $order->wasRecentlyCreated) {
            try {
                $this->push->notifyOrderCreated($order);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if ($notifyOwner && $orderType === self::ORDER_TYPE_DELIVERY) {
            try {
                $ownerNotification = $this->whatsappService->send(
                    $restaurant,
                    $this->restaurantNotificationPhone($restaurant),
                    $this->deliveryOwnerMessage($order),
                    [
                        'event' => 'new_delivery_order',
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'order_type' => $order->order_type,
                        'restaurant_id' => $restaurant->id,
                        'payment_status' => $order->payment_status,
                        'zone_id' => $order->zone_id,
                        'total' => (float) $order->total,
                        'url' => url('app/operacion/pedidos/'.$order->id),
                    ],
                );

                if (is_array($ownerNotification)) {
                    $order->setAttribute('__owner_notification', $ownerNotification);
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $order;
    }

    private function normalizeSource(?string $source): string
    {
        $source = strtolower(trim((string) $source));

        return match ($source) {
            'whatsapp', 'whatsapp_ai' => 'whatsapp',
            'web', 'web_delivery', 'web_dine_in' => 'web',
            default => 'web',
        };
    }

    private function normalizePaymentMethod(?string $method): ?string
    {
        $method = strtolower(trim((string) $method));

        return $method !== '' ? $method : null;
    }

    private function normalizeCustomerPhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $trimmed = trim($phone);

        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d+@(?:lid|s\.whatsapp\.net|c\.us)$/i', $trimmed) === 1) {
            return strtolower($trimmed);
        }

        $hasPlus = str_starts_with($trimmed, '+');
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';

        if ($digits === '') {
            return null;
        }

        return ($hasPlus ? '+' : '').$digits;
    }

    private function restaurantNotificationPhone(Restaurant $restaurant): ?string
    {
        $whatsapp = $restaurant->getAttribute('whatsapp');

        if (is_string($whatsapp) && trim($whatsapp) !== '') {
            return trim($whatsapp);
        }

        $phone = $restaurant->getAttribute('phone');

        if (is_string($phone) && trim($phone) !== '') {
            return trim($phone);
        }

        return null;
    }

    private function deliveryOwnerMessage(Order $order): string
    {
        $zoneName = $order->zone instanceof Zone && is_string($order->zone->name) ? $order->zone->name : 'Sin zona';
        $mapUrl = $this->orderMapUrl($order);

        return implode("\n", array_filter([
            'Nuevo pedido de domicilio',
            'Referencia: '.$order->order_number.' ('.$order->tracking_token.')',
            'Cliente: '.((string) ($order->customer_name ?? '-')).' '.$order->customer_phone,
            'Dirección: '.((string) ($order->customer_address ?? '-')),
            $order->delivery_reference ? 'Referencia mapa: '.$order->delivery_reference : null,
            'Zona: '.$zoneName,
            $mapUrl ? 'Ubicación: '.$mapUrl : null,
            'Total: '.number_format((float) $order->total, 2, ',', '.'),
            'Estado de pago: '.$order->payment_status,
            'Confirma el pago y gestiona el pedido en /app/operacion/pedidos: '.url('app/operacion/pedidos/'.$order->id),
        ]));
    }

    private function orderMapUrl(Order $order): ?string
    {
        if ($order->delivery_latitude !== null && $order->delivery_longitude !== null) {
            return 'https://www.google.com/maps/search/?api=1&query='.$order->delivery_latitude.','.$order->delivery_longitude;
        }

        $address = trim((string) ($order->customer_address ?? ''));

        return $address !== '' ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($address) : null;
    }

    private function validatedLines(Restaurant $restaurant, array $items, bool $lockForUpdate = false, float $deliveryFee = 0.0): array
    {
        $comboIds = collect($items)
            ->pluck('combo_id')
            ->filter(fn ($id) => $id !== null && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $combos = $comboIds->isEmpty()
            ? collect()
            : Combo::query()
                ->with(['items.product'])
                ->where('restaurant_id', $restaurant->id)
                ->whereIn('id', $comboIds)
                ->get()
                ->keyBy('id');

        $requiredPerProduct = [];
        $errors = [];

        foreach ($items as $item) {
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $comboId = (int) ($item['combo_id'] ?? 0);

            if ($comboId > 0) {
                $combo = $combos->get($comboId);

                if (! $combo instanceof Combo) {
                    $errors['items'][] = "El combo {$comboId} no existe en este restaurante.";

                    continue;
                }

                if (! $combo->isWithinValidity()) {
                    $errors['items'][] = "El combo '{$combo->name}' no está disponible en este momento.";
                }

                $components = $combo->items;

                if ($components->isEmpty()) {
                    $errors['items'][] = "El combo '{$combo->name}' no tiene productos configurados.";

                    continue;
                }

                foreach ($components as $component) {
                    $productId = (int) $component->product_id;
                    $componentQuantity = max(1, (int) $component->quantity) * $quantity;
                    $requiredPerProduct[$productId] = ($requiredPerProduct[$productId] ?? 0) + $componentQuantity;
                }

                continue;
            }

            $productId = (int) ($item['product_id'] ?? 0);
            $requiredPerProduct[$productId] = ($requiredPerProduct[$productId] ?? 0) + $quantity;
        }

        $products = Product::query()
            ->where('restaurant_id', $restaurant->id)
            ->whereIn('id', array_keys($requiredPerProduct))
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->get()
            ->keyBy('id');

        foreach ($requiredPerProduct as $productId => $requiredQuantity) {
            $product = $products->get($productId);

            if (! $product instanceof Product) {
                $errors['items'][] = "El producto {$productId} no existe en este restaurante.";

                continue;
            }

            if (! $product->is_available) {
                $errors['items'][] = "El producto '{$product->name}' no está disponible.";
            }

            if ($product->is_sold_out) {
                $errors['items'][] = "El producto '{$product->name}' está agotado (is_sold_out).";
            }

            if ($product->stock !== null && (int) $product->stock < $requiredQuantity) {
                $errors['items'][] = "Stock insuficiente para '{$product->name}'.";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($requiredPerProduct as $productId => $requiredQuantity) {
            $product = $products->get($productId);

            if (! $product instanceof Product || $product->stock === null) {
                continue;
            }

            $newStock = max(0, (int) $product->stock - (int) $requiredQuantity);

            $product->update([
                'stock' => $newStock,
                'is_sold_out' => $newStock <= 0,
                'is_available' => $newStock > 0,
            ]);
        }

        return $this->pricing->price(
            $restaurant,
            $items,
            $products->all(),
            $deliveryFee,
        );
    }

    private function ensureRestaurantAvailable(Restaurant $restaurant): void
    {
        $availability = $restaurant->ordersAvailability();

        if ($availability['state'] !== 'open') {
            throw ValidationException::withMessages([
                'restaurant' => [$availability['message'] ?? 'El restaurante no está recibiendo pedidos en este momento.'],
            ]);
        }

        $business = $restaurant->business;

        if ($business !== null && ! (bool) ($business->active ?? true)) {
            throw ValidationException::withMessages([
                'restaurant' => ['El servicio de pedidos del restaurante está temporalmente inactivo.'],
            ]);
        }
    }
}
