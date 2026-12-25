<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\OrderRound;
use App\Models\RestaurantTable;
use App\Services\OrderCreationService;
use App\Services\TableSessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ComandaController extends Controller
{
    public function __construct(private TableSessionService $sessions) {}

    public function store(Request $request)
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant, 404);
        abort_unless($request->user()->canOperateOrderType('dine_in'), 403);

        $data = $request->validate([
            'restaurant_table_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:'.OrderCreationService::MAX_ITEMS],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.OrderCreationService::MAX_QUANTITY_PER_ITEM],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
            'diner_alias' => ['nullable', 'string', 'max:80'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ], [
            'restaurant_table_id.required' => 'Selecciona la mesa de la comanda.',
            'items.required' => 'Agrega al menos un plato antes de enviar la comanda.',
            'items.min' => 'Agrega al menos un plato antes de enviar la comanda.',
            'items.max' => 'La comanda supera el máximo de productos permitidos.',
            'items.*.quantity.max' => 'La cantidad máxima por producto es '.OrderCreationService::MAX_QUANTITY_PER_ITEM.'.',
            'idempotency_key.required' => 'No se pudo registrar la comanda de forma segura. Recarga la página e inténtalo de nuevo.',
        ]);

        $table = RestaurantTable::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('active', true)
            ->find($data['restaurant_table_id']);

        if (! $table instanceof RestaurantTable) {
            throw ValidationException::withMessages([
                'restaurant_table_id' => 'La mesa seleccionada no existe o no está activa.',
            ]);
        }

        $alias = trim((string) ($data['diner_alias'] ?? ''));
        $items = array_map(fn (array $item): array => [
            'product_id' => (int) $item['product_id'],
            'quantity' => (int) $item['quantity'],
            'notes' => isset($item['notes']) && trim((string) $item['notes']) !== '' ? trim((string) $item['notes']) : null,
        ], $data['items']);

        $result = $this->sessions->submitRound(
            $table,
            [
                'items' => $items,
                'notes' => $data['notes'] ?? null,
            ],
            $data['idempotency_key'],
            [
                'origin' => 'direct',
                'diner_alias' => $alias !== '' ? $alias : $table->name,
                'confirmed_by' => (int) $request->user()->id,
            ],
        );

        /** @var OrderRound $round */
        $round = $result['round'];
        $order = $result['order'];
        $created = (bool) $result['created'];
        $awaitingConfirmation = $round->isAwaitingConfirmation();
        $message = $created
            ? ($awaitingConfirmation ? 'Comanda enviada. Queda pendiente de confirmación en cocina.' : 'Comanda enviada a cocina.')
            : 'Esta comanda ya había sido enviada.';

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'created' => $created,
                'message' => $message,
                'awaiting_confirmation' => $awaitingConfirmation,
                'round' => [
                    'id' => $round->id,
                    'label' => $round->fullLabel(),
                    'status' => $round->status,
                    'status_label' => $round->statusLabel(),
                    'requires_confirmation' => (bool) $round->requires_confirmation,
                    'confirmed_at' => $round->confirmed_at?->toIso8601String(),
                ],
                'order' => [
                    'id' => $order->id,
                    'number' => $order->order_number,
                    'status' => $order->status,
                ],
            ], $created ? 201 : 200);
        }

        return back()->with('ok', $message);
    }
}
