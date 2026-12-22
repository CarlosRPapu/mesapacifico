<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderRound;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\TableSession;
use App\Services\OrderCreationService;
use App\Services\PaymentMethodsService;
use App\Services\PaymentProofService;
use App\Services\PublicMenuCache;
use App\Services\TableSessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TableOrderController extends Controller
{
    public function showByTableToken(Request $request, string $token, TableSessionService $sessions)
    {
        $table = RestaurantTable::query()
            ->with(['restaurant.business', 'smartLink'])
            ->where('token', $token)
            ->where('active', true)
            ->firstOrFail();

        $restaurant = $table->restaurant;

        abort_unless($restaurant instanceof Restaurant, 404);

        $context = $request->hasSession() ? $request->session()->get('customer_table_'.$restaurant->id) : null;
        $origin = $request->query('via')
            ?: (is_array($context) ? ($context['origin'] ?? null) : null);

        $session = $sessions->openOrJoin($table, $origin ?? 'direct');

        $this->rememberTableContext($request, $table, $restaurant, $session);

        return $this->tableView($request, $table, $restaurant, $session, $sessions);
    }

    public function showBySessionToken(Request $request, string $sessionToken, TableSessionService $sessions)
    {
        $session = TableSession::query()
            ->with(['table.restaurant.business'])
            ->where('token', $sessionToken)
            ->firstOrFail();

        $table = $session->table;
        $restaurant = $table?->restaurant;

        abort_unless($table instanceof RestaurantTable && $restaurant instanceof Restaurant, 404);

        if (! $session->isOpen()) {
            $session = $sessions->openOrJoin($table, $session->origin ?: 'direct');
        }

        $this->rememberTableContext($request, $table, $restaurant, $session);

        return $this->tableView($request, $table, $restaurant, $session, $sessions);
    }

    private function tableView(Request $request, RestaurantTable $table, Restaurant $restaurant, TableSession $session, TableSessionService $sessions)
    {
        $products = PublicMenuCache::products($restaurant);
        $account = $sessions->accountForSession($session);

        return view('public.dine_in', [
            'table' => $table,
            'restaurant' => $restaurant,
            'products' => $products,
            'serviceActive' => $restaurant->isServiceActive(),
            'session' => $session,
            'account' => $account,
            'rounds' => $account['rounds'],
            'origin' => $session->origin,
        ]);
    }

    private function rememberTableContext(Request $request, RestaurantTable $table, Restaurant $restaurant, TableSession $session): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $request->session()->put('customer_table_'.$restaurant->id, [
            'id' => $table->id,
            'session_id' => $session->id,
            'session_token' => $session->token,
            'origin' => $session->origin,
            'expires_at' => now()->addHours(2)->timestamp,
        ]);
    }

    public function summaryByTableToken(Request $request, string $token, TableSessionService $sessions)
    {
        $table = RestaurantTable::query()
            ->with('restaurant')
            ->where('token', $token)
            ->where('active', true)
            ->firstOrFail();

        abort_unless($table->restaurant instanceof Restaurant, 404);

        $context = $request->hasSession() ? $request->session()->get('customer_table_'.$table->restaurant_id) : null;
        $origin = $request->query('via') ?: (is_array($context) ? ($context['origin'] ?? null) : null);
        $session = $sessions->openOrJoin($table, $origin ?? 'direct');
        $account = $sessions->accountForSession($session);

        return response()->json([
            'ok' => true,
            'table' => ['id' => $table->id, 'name' => $table->name],
            'session' => [
                'id' => $session->id,
                'token' => $session->token,
                'status' => $session->status,
                'opened_at' => $session->opened_at?->toIso8601String(),
            ],
            'rounds' => $account['rounds']->map(fn (OrderRound $round) => $this->roundPayload($round))->values(),
            'account' => [
                'rounds_count' => $account['rounds_count'],
                'active_rounds_count' => $account['active_rounds_count'],
                'subtotal' => $account['subtotal'],
                'discount_total' => $account['discount_total'],
                'total' => $account['total'],
            ],
        ]);
    }

    public function storeByTableToken(
        Request $request,
        string $token,
        TableSessionService $sessions,
        PaymentMethodsService $payments,
        PaymentProofService $proofs,
    ) {
        $table = RestaurantTable::query()
            ->with('restaurant')
            ->where('token', $token)
            ->where('active', true)
            ->firstOrFail();

        return $this->storeRound($request, $table, $sessions, $payments, $proofs);
    }

    public function storeBySessionToken(
        Request $request,
        string $sessionToken,
        TableSessionService $sessions,
        PaymentMethodsService $payments,
        PaymentProofService $proofs,
    ) {
        $session = TableSession::query()
            ->with(['table.restaurant'])
            ->where('token', $sessionToken)
            ->where('status', TableSession::STATUS_OPEN)
            ->firstOrFail();

        $table = $session->table;

        abort_unless($table instanceof RestaurantTable && $table->restaurant instanceof Restaurant, 404);

        return $this->storeRound($request, $table, $sessions, $payments, $proofs, $session->token);
    }

    private function storeRound(
        Request $request,
        RestaurantTable $table,
        TableSessionService $sessions,
        PaymentMethodsService $payments,
        PaymentProofService $proofs,
        ?string $sessionToken = null,
    ) {
        $restaurant = $table->restaurant;

        abort_unless($restaurant instanceof Restaurant, 404);

        $this->decodeItems($request);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.OrderCreationService::MAX_ITEMS],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.combo_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.OrderCreationService::MAX_QUANTITY_PER_ITEM],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'items.*.modifiers' => ['nullable', 'array'],
            'notes' => ['nullable', 'string', 'max:500'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'payment_method' => ['nullable', 'string', 'max:30'],
            'cash_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'diner_alias' => ['nullable', 'string', 'max:80'],
            'guest_token' => ['nullable', 'string', 'max:64'],
            'origin' => ['nullable', 'in:qr,nfc,direct'],
            'session_token' => ['nullable', 'string', 'max:64'],
        ], [
            'items.required' => 'Agrega al menos un producto antes de enviar la comanda.',
            'items.array' => 'Los productos de la comanda no son válidos. Recarga la página e inténtalo de nuevo.',
            'items.min' => 'Agrega al menos un producto antes de enviar la comanda.',
            'items.max' => 'La comanda supera el máximo de productos permitidos. Quita algunos.',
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
            'idempotency_key.required' => 'No se pudo registrar la comanda de forma segura. Recarga la página e inténtalo de nuevo.',
            'idempotency_key.max' => 'No se pudo registrar la comanda de forma segura. Recarga la página e inténtalo de nuevo.',
            'diner_alias.max' => 'El alias es demasiado largo. Máximo 80 caracteres; acórtalo.',
            'guest_token.max' => 'La identificación del comensal no es válida.',
            'origin.in' => 'El origen de la comanda no es válido.',
        ], [
            'items' => 'productos de la comanda',
            'notes' => 'nota de la comanda',
            'customer_phone' => 'teléfono',
            'payment_method' => 'medio de pago',
            'cash_amount' => 'monto con el que pagas',
            'payment_proof' => 'comprobante de pago',
            'idempotency_key' => 'clave de envío',
            'diner_alias' => 'alias del comensal',
            'guest_token' => 'identificación del comensal',
            'origin' => 'origen',
        ]);

        $idempotencyKey = trim((string) $data['idempotency_key']);
        $existing = $sessions->findRoundByKey($idempotencyKey);

        if ($existing instanceof OrderRound) {
            if ((int) $existing->restaurant_table_id !== (int) $table->id) {
                throw ValidationException::withMessages([
                    'idempotency_key' => 'La clave de envío ya fue utilizada en otra mesa. Recarga la página e inténtalo de nuevo.',
                ]);
            }

            return $this->roundResponse($existing->order, $existing, $table->id, false);
        }

        $method = $data['payment_method'] ?? null;
        $this->guardPayment($request, $restaurant, $method, $payments);

        $proof = $this->storePaymentProof($request, $restaurant, $proofs);
        $data = array_merge($data, $proof);

        $context = $request->hasSession() ? $request->session()->get('customer_table_'.$restaurant->id) : null;
        $origin = $data['origin']
            ?? $request->query('via')
            ?? (is_array($context) ? ($context['origin'] ?? null) : null)
            ?? 'direct';

        try {
            $result = $sessions->submitRound($table, $data, $idempotencyKey, [
                'origin' => $origin,
                'diner_alias' => $data['diner_alias'] ?? null,
                'guest_token' => $data['guest_token'] ?? null,
                'session_token' => $sessionToken ?? ($data['session_token'] ?? null),
            ]);
        } catch (ValidationException $e) {
            $proofs->delete($proof['payment_proof_path'] ?? null);

            throw $e;
        }

        if (! $result['created']) {
            $proofs->delete($proof['payment_proof_path'] ?? null);
        }

        return $this->roundResponse($result['order'], $result['round'], $table->id, (bool) $result['created']);
    }

    private function decodeItems(Request $request): void
    {
        if ($request->has('items') && is_string($request->input('items'))) {
            $decoded = json_decode((string) $request->input('items'), true);

            if (is_array($decoded)) {
                $request->merge(['items' => $decoded]);
            }
        }
    }

    private function guardPayment(Request $request, Restaurant $restaurant, ?string $method, PaymentMethodsService $payments): void
    {
        $method = strtolower(trim((string) $method));
        $enabled = $payments->enabledKeys($restaurant);

        if ($method !== '' && $enabled !== [] && ! in_array($method, $enabled, true)) {
            throw ValidationException::withMessages([
                'payment_method' => 'El medio de pago seleccionado no está disponible. Elige otro de la lista.',
            ]);
        }

        $digital = $method !== '' && $payments->isDigital($method);

        if ($digital && $payments->proofRequired($restaurant) && ! $request->hasFile('payment_proof')) {
            throw ValidationException::withMessages([
                'payment_proof' => 'Adjunta el comprobante de pago (JPG, PNG o WEBP de hasta 5 MB) para continuar.',
            ]);
        }
    }

    /**
     * @return array{payment_proof_path?: string, payment_proof_name?: string}
     */
    private function storePaymentProof(Request $request, Restaurant $restaurant, PaymentProofService $proofs): array
    {
        if (! $request->hasFile('payment_proof')) {
            return [];
        }

        $proof = $proofs->storeUploadedFile($restaurant, $request->file('payment_proof'));

        return [
            'payment_proof_path' => $proof['path'],
            'payment_proof_name' => $proof['name'],
        ];
    }

    private function roundPayload(OrderRound $round): array
    {
        $round->loadMissing(['items', 'table', 'session']);

        return [
            'id' => $round->id,
            'round_number' => $round->round_number,
            'label' => $round->fullLabel(),
            'code' => $round->roundLabel(),
            'status' => $round->status,
            'status_label' => $round->statusLabel(),
            'origin' => $round->origin,
            'origin_label' => $round->originLabel(),
            'diner_alias' => $round->diner_alias,
            'table_id' => $round->restaurant_table_id,
            'table_name' => $round->table?->name,
            'session_id' => $round->table_session_id,
            'requires_confirmation' => (bool) $round->requires_confirmation,
            'confirmed_at' => $round->confirmed_at?->toIso8601String(),
            'printed_at' => $round->printed_at?->toIso8601String(),
            'ready_at' => $round->ready_at?->toIso8601String(),
            'served_at' => $round->served_at?->toIso8601String(),
            'print_count' => (int) $round->print_count,
            'notes' => $round->notes,
            'subtotal' => (float) $round->subtotal,
            'discount_total' => (float) $round->discount_total,
            'total' => (float) $round->total,
            'created_at' => $round->created_at?->toIso8601String(),
            'items' => $round->items->map(fn ($item) => [
                'product_id' => $item->product_id,
                'combo_id' => $item->combo_id,
                'product_name' => $item->product_name,
                'quantity' => (int) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'subtotal' => (float) $item->subtotal,
                'discount_total' => (float) $item->discount_total,
                'notes' => $item->notes,
            ])->values()->all(),
        ];
    }

    private function roundResponse(?Order $order, OrderRound $round, int $tableId, bool $created)
    {
        $round->loadMissing(['items', 'table', 'session']);

        if ($order instanceof Order) {
            $order->loadMissing(['items', 'zone']);
        }

        $reference = $order instanceof Order ? [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'tracking_token' => $order->tracking_token,
            'order_type' => $order->order_type,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'restaurant_id' => $order->restaurant_id,
            'restaurant_table_id' => $order->restaurant_table_id ?? $tableId,
            'zone_id' => $order->zone_id,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'notes' => $order->notes,
            'subtotal' => (float) $order->subtotal,
            'discount_total' => (float) $order->discount_total,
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
        ] : null;

        $roundData = $this->roundPayload($round);

        return response()->json([
            'ok' => true,
            'order' => $reference,
            'reference' => $reference,
            'round' => $roundData,
            'round_number' => $roundData['round_number'],
            'idempotency_key' => $round->idempotency_key,
            'order_type' => 'dine_in',
            'status' => $round->status,
            'subtotal' => (float) $round->subtotal,
            'discount_total' => (float) $round->discount_total,
            'delivery_fee' => 0.0,
            'total' => (float) $round->total,
            'table_id' => $tableId,
            'localStorage' => [
                'key' => 'nfc_restaurante_laravel.order.'.($order?->id ?? $round->id),
                'value' => $reference,
            ],
        ], $created ? 201 : 200);
    }
}
