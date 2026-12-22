<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderRound;
use App\Models\Restaurant;
use App\Models\RestaurantTable;
use App\Models\TableSession;
use App\Services\OrderInventoryService;
use App\Services\OrderStatusTransitionService;
use App\Services\TableSessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KdsController extends Controller
{
    public function __construct(private TableSessionService $sessions) {}

    public function index(Request $request)
    {
        $restaurant = $this->restaurant($request);

        $rounds = $this->activeRoundsQuery($restaurant)
            ->with(['items', 'table', 'session', 'order'])
            ->get();

        $latestRoundId = (int) (OrderRound::query()
            ->where('restaurant_id', $restaurant->id)
            ->max('id') ?? 0);

        return view('restaurant.kds.index', [
            'restaurant' => $restaurant,
            'rounds' => $rounds,
            'latestRoundId' => $latestRoundId,
            'canViewMoney' => $request->user()->canViewFinance(),
        ]);
    }

    public function poll(Request $request)
    {
        $restaurant = $this->restaurant($request);
        $canViewMoney = $request->user()->canViewFinance();

        $rounds = $this->activeRoundsQuery($restaurant)
            ->with(['items', 'table', 'session'])
            ->get();

        $latestRoundId = (int) (OrderRound::query()
            ->where('restaurant_id', $restaurant->id)
            ->max('id') ?? 0);

        return response()->json([
            'ok' => true,
            'latest_round_id' => $latestRoundId,
            'active_count' => $rounds->count(),
            'pending_count' => $rounds->whereIn('status', [OrderRound::STATUS_PENDING, OrderRound::STATUS_PRINTED])->count(),
            'awaiting_confirmation_count' => $rounds->filter(fn (OrderRound $round) => $round->isAwaitingConfirmation())->count(),
            'server_time' => now()->toIso8601String(),
            'rounds' => $rounds->map(fn (OrderRound $round) => $this->roundJson($round, $canViewMoney))->values(),
        ]);
    }

    public function ticket(Request $request, string $round)
    {
        $restaurant = $this->restaurant($request);
        $roundModel = $this->roundForRestaurant($restaurant, $round);

        return view('restaurant.kds.ticket', [
            'restaurant' => $restaurant,
            'business' => $restaurant->business,
            'round' => $roundModel,
            'autoPrint' => $request->boolean('auto', true),
            'reprint' => (int) $roundModel->print_count > 0,
        ]);
    }

    public function printTicket(Request $request, string $round)
    {
        $restaurant = $this->restaurant($request);
        $roundModel = $this->roundForRestaurant($restaurant, $round);

        $roundModel = DB::transaction(function () use ($restaurant, $roundModel): OrderRound {
            $locked = OrderRound::query()
                ->where('restaurant_id', $restaurant->id)
                ->whereKey($roundModel->id)
                ->lockForUpdate()
                ->firstOrFail();

            $wasPrinted = (int) $locked->print_count > 0;
            $updates = [
                'printed_at' => $locked->printed_at ?? now(),
                'print_count' => (int) $locked->print_count + 1,
            ];

            if ($locked->status === OrderRound::STATUS_PENDING && ! $locked->isAwaitingConfirmation()) {
                $updates['status'] = OrderRound::STATUS_PRINTED;
            }

            $locked->update($updates);

            $locked->setAttribute('__was_reprint', $wasPrinted);

            return $locked;
        });

        $roundModel->load(['items', 'table', 'session', 'order']);

        return view('restaurant.kds.ticket', [
            'restaurant' => $restaurant,
            'business' => $restaurant->business,
            'round' => $roundModel,
            'autoPrint' => $request->boolean('auto', true),
            'reprint' => (bool) $roundModel->getAttribute('__was_reprint'),
        ]);
    }

    public function confirm(Request $request, string $round)
    {
        $restaurant = $this->restaurant($request);
        $roundModel = $this->roundForRestaurant($restaurant, $round);

        DB::transaction(function () use ($restaurant, $roundModel, $request): void {
            $locked = OrderRound::query()
                ->where('restaurant_id', $restaurant->id)
                ->whereKey($roundModel->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->confirmed_at === null) {
                $locked->update([
                    'confirmed_at' => now(),
                    'confirmed_by' => $request->user()->id,
                ]);
            }

            if ($locked->status === OrderRound::STATUS_PENDING) {
                $locked->update(['status' => OrderRound::STATUS_PREPARING]);
            }

            $this->syncOrderStatus($locked, OrderRound::STATUS_PREPARING);
        });

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => 'Comanda confirmada y enviada a cocina.']);
        }

        return back()->with('ok', 'Comanda confirmada y enviada a cocina.');
    }

    public function markPreparing(Request $request, string $round)
    {
        $restaurant = $this->restaurant($request);
        $roundModel = $this->roundForRestaurant($restaurant, $round);

        DB::transaction(function () use ($restaurant, $roundModel): void {
            $locked = OrderRound::query()
                ->where('restaurant_id', $restaurant->id)
                ->whereKey($roundModel->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isAwaitingConfirmation()) {
                throw ValidationException::withMessages([
                    'status' => 'Confirma la comanda antes de iniciar su preparación.',
                ]);
            }

            if (in_array($locked->status, [OrderRound::STATUS_CANCELLED, OrderRound::STATUS_SERVED, OrderRound::STATUS_READY], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Esta comanda ya no puede pasar a preparación.',
                ]);
            }

            $locked->update(['status' => OrderRound::STATUS_PREPARING]);

            $this->syncOrderStatus($locked, OrderRound::STATUS_PREPARING);
        });

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => 'Ronda en preparación.']);
        }

        return back()->with('ok', 'Ronda en preparación.');
    }

    public function markReady(Request $request, string $round)
    {
        $restaurant = $this->restaurant($request);
        $roundModel = $this->roundForRestaurant($restaurant, $round);

        DB::transaction(function () use ($restaurant, $roundModel): void {
            $locked = OrderRound::query()
                ->where('restaurant_id', $restaurant->id)
                ->whereKey($roundModel->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isAwaitingConfirmation()) {
                throw ValidationException::withMessages([
                    'status' => 'Confirma la comanda antes de marcarla como lista.',
                ]);
            }

            if (in_array($locked->status, [OrderRound::STATUS_CANCELLED, OrderRound::STATUS_SERVED], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Esta comanda ya fue cerrada.',
                ]);
            }

            $locked->update([
                'status' => OrderRound::STATUS_READY,
                'ready_at' => $locked->ready_at ?? now(),
            ]);

            $this->syncOrderStatus($locked, OrderRound::STATUS_READY);
        });

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => 'Ronda marcada como lista.']);
        }

        return back()->with('ok', 'Ronda marcada como lista.');
    }

    public function markServed(Request $request, string $round)
    {
        $restaurant = $this->restaurant($request);
        $roundModel = $this->roundForRestaurant($restaurant, $round);

        DB::transaction(function () use ($restaurant, $roundModel): void {
            $locked = OrderRound::query()
                ->where('restaurant_id', $restaurant->id)
                ->whereKey($roundModel->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === OrderRound::STATUS_CANCELLED) {
                throw ValidationException::withMessages([
                    'status' => 'Una comanda cancelada no puede marcarse como servida.',
                ]);
            }

            $locked->update([
                'status' => OrderRound::STATUS_SERVED,
                'served_at' => $locked->served_at ?? now(),
            ]);
        });

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => 'Ronda marcada como servida.']);
        }

        return back()->with('ok', 'Ronda marcada como servida.');
    }

    public function cancel(Request $request, string $round)
    {
        $restaurant = $this->restaurant($request);
        $roundModel = $this->roundForRestaurant($restaurant, $round);
        $reason = trim((string) $request->input('reason', ''));

        DB::transaction(function () use ($restaurant, $roundModel, $reason): void {
            $locked = OrderRound::query()
                ->with('order')
                ->where('restaurant_id', $restaurant->id)
                ->whereKey($roundModel->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === OrderRound::STATUS_CANCELLED) {
                return;
            }

            $locked->update([
                'status' => OrderRound::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ]);

            $order = $locked->order;

            if ($order instanceof Order && $order->status !== 'cancelled') {
                $previous = $order->status;

                if (OrderStatusTransitionService::canTransition($previous, 'cancelled')) {
                    OrderStatusTransitionService::apply($order, 'cancelled');
                } else {
                    $order->update(['status' => 'cancelled', 'cancelled_at' => now()]);
                }

                if ($reason !== '') {
                    $order->update(['cancellation_reason' => $reason]);
                }

                app(OrderInventoryService::class)->restore($order);
            }
        });

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => 'Ronda cancelada.']);
        }

        return back()->with('ok', 'Ronda cancelada.');
    }

    public function tableAccount(Request $request, string $table)
    {
        $restaurant = $this->restaurant($request);

        $tableModel = RestaurantTable::query()
            ->where('restaurant_id', $restaurant->id)
            ->whereKey($table)
            ->firstOrFail();

        $session = $this->sessions->openOrJoin($tableModel, 'direct');
        $account = $this->sessions->accountForSession($session);

        return view('restaurant.kds.table_account', [
            'restaurant' => $restaurant,
            'table' => $tableModel,
            'session' => $session,
            'account' => $account,
            'rounds' => $account['rounds'],
            'canViewMoney' => $request->user()->canViewFinance(),
        ]);
    }

    private function restaurant(Request $request): Restaurant
    {
        $restaurant = $request->user()?->business?->restaurant;
        abort_unless($restaurant instanceof Restaurant, 404);

        return $restaurant;
    }

    private function roundForRestaurant(Restaurant $restaurant, string $round): OrderRound
    {
        return OrderRound::query()
            ->with(['items', 'table', 'session', 'order'])
            ->where('restaurant_id', $restaurant->id)
            ->findOrFail($round);
    }

    private function activeRoundsQuery(Restaurant $restaurant)
    {
        return OrderRound::query()
            ->where('restaurant_id', $restaurant->id)
            ->whereIn('status', OrderRound::ACTIVE_STATUSES)
            ->orderBy('created_at')
            ->orderBy('id');
    }

    private function roundJson(OrderRound $round, bool $canViewMoney): array
    {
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
            'requires_confirmation' => (bool) $round->requires_confirmation,
            'awaiting_confirmation' => $round->isAwaitingConfirmation(),
            'confirmed_at' => $round->confirmed_at?->toIso8601String(),
            'printed_at' => $round->printed_at?->toIso8601String(),
            'ready_at' => $round->ready_at?->toIso8601String(),
            'print_count' => (int) $round->print_count,
            'notes' => $round->notes,
            'subtotal' => $canViewMoney ? (float) $round->subtotal : null,
            'discount_total' => $canViewMoney ? (float) $round->discount_total : null,
            'total' => $canViewMoney ? (float) $round->total : null,
            'created_at' => $round->created_at?->toIso8601String(),
            'created_time' => $round->created_at?->format('H:i'),
            'items' => $round->items->map(fn ($item) => [
                'product_name' => $item->product_name,
                'quantity' => (int) $item->quantity,
                'notes' => $item->notes,
                'modifiers' => $item->modifiers,
            ])->values()->all(),
        ];
    }

    private function syncOrderStatus(OrderRound $round, string $target): void
    {
        $order = $round->order;

        if (! $order instanceof Order) {
            return;
        }

        if ($order->status === $target || $order->status === 'cancelled' || $order->status === 'paid') {
            return;
        }

        if ($target === OrderRound::STATUS_PREPARING && $order->status === 'pending') {
            OrderStatusTransitionService::apply($order, 'preparing');

            return;
        }

        if ($target === OrderRound::STATUS_READY) {
            if ($order->status === 'pending') {
                OrderStatusTransitionService::apply($order, 'preparing');
            }

            $order->refresh();

            if (OrderStatusTransitionService::canTransition($order->status, 'ready')) {
                OrderStatusTransitionService::apply($order, 'ready');
            }
        }
    }
}
