<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Restaurant;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class SalesReportService
{
    public const SOLD_STATUSES = ['accepted', 'preparing', 'ready', 'delivered', 'paid'];

    public const CHANNELS = [
        'all' => 'Todos los canales',
        'dine_in' => 'Mesa',
        'delivery' => 'Domicilio',
        'takeaway' => 'Para llevar',
    ];

    public const CHANNEL_LABELS = [
        'dine_in' => 'Mesa',
        'delivery' => 'Domicilio',
        'takeaway' => 'Para llevar',
    ];

    public const STATUS_LABELS = [
        'pending' => 'Pendiente',
        'accepted' => 'Aceptado',
        'preparing' => 'En preparación',
        'ready' => 'Listo',
        'delivered' => 'Entregado',
        'paid' => 'Pagado',
        'cancelled' => 'Cancelado',
    ];

    private const WEEKDAYS = [
        1 => 'Lunes',
        2 => 'Martes',
        3 => 'Miércoles',
        4 => 'Jueves',
        5 => 'Viernes',
        6 => 'Sábado',
        7 => 'Domingo',
    ];

    public function __construct(private PaymentMethodsService $paymentMethods) {}

    public function build(
        Restaurant $restaurant,
        Carbon $from,
        Carbon $to,
        string $channel = 'all',
        string $paymentMethod = 'all',
        string $period = 'today',
    ): array {
        $channel = array_key_exists($channel, self::CHANNELS) ? $channel : 'all';
        $paymentKeys = $this->paymentMethods->keys();
        $paymentMethod = $paymentMethod === 'all' || in_array($paymentMethod, $paymentKeys, true)
            ? $paymentMethod
            : 'all';

        $orders = $this->filteredOrders($restaurant, $from, $to, $channel, $paymentMethod)
            ->with(['items.product.category', 'table'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $sold = $orders->filter(fn (Order $order) => in_array($order->status, self::SOLD_STATUSES, true))->values();
        $cancelled = $orders->where('status', 'cancelled')->values();
        $pending = $orders->where('status', 'pending')->values();

        $sales = round((float) $sold->sum('total'), 2);
        $completedCount = $sold->count();
        $cancelledCount = $cancelled->count();
        $pendingCount = $pending->count();
        $avg = $completedCount > 0 ? round($sales / $completedCount, 2) : 0.0;

        $previous = $this->previousPeriod($restaurant, $from, $to, $channel, $paymentMethod);
        $salesPct = $this->pct($sales, $previous['sales']);
        $avgPct = $this->pct($avg, $previous['avg']);

        $paymentBreakdown = $this->paymentBreakdown($sold);
        $cashTotal = (float) collect($paymentBreakdown)->where('group', 'cash')->sum('total');
        $digitalTotal = (float) collect($paymentBreakdown)->where('group', 'digital')->sum('total');
        $otherTotal = (float) collect($paymentBreakdown)->where('group', 'other')->sum('total');
        $cashCount = (int) collect($paymentBreakdown)->where('group', 'cash')->sum('count');
        $digitalCount = (int) collect($paymentBreakdown)->where('group', 'digital')->sum('count');
        $otherCount = (int) collect($paymentBreakdown)->where('group', 'other')->sum('count');

        $items = $sold->flatMap->items;
        $daily = $this->dailySeries($sold, $from, $to);
        $hours = $this->hours($sold);
        $slots = $this->peakSlots($sold);
        $topProducts = $this->topProducts($items);
        $categories = $this->categories($items);
        $channels = $this->channelBreakdown($sold, $sales);
        $rotation = $this->rotationStats($restaurant, $items, $sold);
        $projection = $this->projection($restaurant, $sold, $from, $to, $channel, $paymentMethod, $period, $sales, $slots);
        $diagnostics = $this->diagnostics(
            $sold,
            $cancelled,
            $sales,
            $avg,
            $avgPct,
            $previous,
            $rotation,
            $channels,
            $salesPct,
        );
        $recommendations = $this->recommendations(
            $diagnostics,
            $projection,
            $slots,
            $topProducts,
            $channels,
            $sales,
            $avg,
        );

        return [
            'restaurant' => [
                'id' => $restaurant->id,
                'name' => $restaurant->business?->name ?? 'Restaurante',
                'initial' => Str::upper(Str::substr($restaurant->business?->name ?? 'R', 0, 1)),
                'currency' => trim((string) ($restaurant->currency ?? '')) ?: 'COP',
                'timezone' => $restaurant->timezoneName(),
            ],
            'period' => $period,
            'from' => $from->copy(),
            'to' => $to->copy(),
            'range_label' => $this->rangeLabel($from, $to),
            'generated_at' => now(),
            'days' => max(1, (int) floor($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay())) + 1),
            'filters' => [
                'channel' => $channel,
                'channel_label' => self::CHANNELS[$channel],
                'payment_method' => $paymentMethod,
                'payment_label' => $paymentMethod === 'all'
                    ? 'Todos los medios'
                    : $this->paymentMethods->label($paymentMethod),
            ],
            'has_data' => $orders->isNotEmpty(),
            'has_sales' => $sold->isNotEmpty(),
            'sales' => $sales,
            'sales_pct' => $salesPct,
            'completed_count' => $completedCount,
            'cancelled_count' => $cancelledCount,
            'cancelled_total' => round((float) $cancelled->sum('total'), 2),
            'pending_count' => $pendingCount,
            'pending_total' => round((float) $pending->sum('total'), 2),
            'orders' => $orders->count(),
            'avg' => $avg,
            'avg_pct' => $avgPct,
            'previous' => $previous,
            'subtotal' => round((float) $sold->sum('subtotal'), 2),
            'discount_total' => round((float) $sold->sum('discount_total'), 2),
            'delivery_total' => round((float) $sold->sum('delivery_fee'), 2),
            'payment_breakdown' => $paymentBreakdown,
            'cash' => [
                'cash_total' => $cashTotal,
                'cash_count' => $cashCount,
                'digital_total' => $digitalTotal,
                'digital_count' => $digitalCount,
                'other_total' => $otherTotal,
                'other_count' => $otherCount,
            ],
            'daily' => $daily,
            'hours' => $hours,
            'peak_slots' => $slots,
            'top_products' => $topProducts,
            'categories' => $categories,
            'channels' => $channels,
            'rotation' => $rotation,
            'projection' => $projection,
            'diagnostics' => $diagnostics,
            'recommendations' => $recommendations,
            'orders_detail' => $orders->map(fn (Order $order) => $this->detailRow($order))->values()->all(),
        ];
    }

    private function filteredOrders(
        Restaurant $restaurant,
        Carbon $from,
        Carbon $to,
        string $channel,
        string $paymentMethod,
    ): Builder {
        $query = Order::query()
            ->where('restaurant_id', $restaurant->id)
            ->whereIn('order_type', ['dine_in', 'delivery'])
            ->whereBetween('created_at', [$from, $to]);

        if ($channel === 'dine_in') {
            $query->where('order_type', 'dine_in')->whereNotNull('restaurant_table_id');
        } elseif ($channel === 'takeaway') {
            $query->where('order_type', 'dine_in')->whereNull('restaurant_table_id');
        } elseif ($channel === 'delivery') {
            $query->where('order_type', 'delivery');
        }

        if ($paymentMethod !== 'all') {
            $query->where(function (Builder $nested) use ($paymentMethod) {
                $nested->where('payment_method', $paymentMethod)
                    ->orWhere(function (Builder $fallback) use ($paymentMethod) {
                        $fallback->whereNull('payment_method')
                            ->where('notes', 'like', '%Pago: '.$paymentMethod.'%');
                    });
            });
        }

        return $query;
    }

    private function previousPeriod(
        Restaurant $restaurant,
        Carbon $from,
        Carbon $to,
        string $channel,
        string $paymentMethod,
    ): array {
        $seconds = max(1, (int) $from->diffInSeconds($to));
        $prevTo = $from->copy()->subSecond();
        $prevFrom = $prevTo->copy()->subSeconds($seconds);

        $sold = $this->filteredOrders($restaurant, $prevFrom, $prevTo, $channel, $paymentMethod)
            ->whereIn('status', self::SOLD_STATUSES)
            ->get(['id', 'status', 'total']);

        $sales = round((float) $sold->sum('total'), 2);
        $count = $sold->count();

        return [
            'sales' => $sales,
            'count' => $count,
            'avg' => $count > 0 ? round($sales / $count, 2) : 0.0,
        ];
    }

    private function paymentBreakdown(Collection $sold): array
    {
        $total = max(0.01, (float) $sold->sum('total'));

        return $sold
            ->groupBy(fn (Order $order) => $this->paymentKey($order))
            ->map(function (Collection $group, $key) use ($total) {
                $key = (string) $key;
                $groupKey = $key === 'efectivo' ? 'cash' : ($key === '' ? 'other' : 'digital');
                $label = $key === ''
                    ? 'Sin especificar'
                    : (PaymentMethodsService::CATALOG[$key]['label'] ?? Str::ucfirst(str_replace('_', ' ', $key)));

                return [
                    'key' => $key === '' ? 'sin_metodo' : $key,
                    'label' => $label,
                    'group' => $groupKey,
                    'count' => $group->count(),
                    'total' => round((float) $group->sum('total'), 2),
                    'pct' => round((float) $group->sum('total') / $total * 100, 1),
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();
    }

    private function dailySeries(Collection $sold, Carbon $from, Carbon $to): array
    {
        $spanDays = max(1, (int) floor($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay())) + 1);

        if ($spanDays > 62) {
            $byMonth = $sold->groupBy(fn (Order $order) => $order->created_at->format('Y-m'));
            $rows = [];
            $cursor = $from->copy()->startOfMonth();
            $last = $to->copy()->startOfMonth();
            $guard = 0;

            while ($cursor->lte($last) && $guard < 120) {
                $key = $cursor->format('Y-m');
                $group = $byMonth->get($key, collect());
                $rows[] = [
                    'label' => $cursor->format('m/Y'),
                    'date' => $key,
                    'total' => round((float) $group->sum('total'), 2),
                    'orders' => $group->count(),
                ];
                $cursor->addMonth();
                $guard++;
            }

            return $rows;
        }

        $byDay = $sold->groupBy(fn (Order $order) => $order->created_at->toDateString());
        $rows = [];
        $cursor = $from->copy()->startOfDay();
        $last = $to->copy()->startOfDay();

        while ($cursor->lte($last)) {
            $key = $cursor->toDateString();
            $group = $byDay->get($key, collect());
            $rows[] = [
                'label' => $cursor->format('d/m'),
                'date' => $key,
                'total' => round((float) $group->sum('total'), 2),
                'orders' => $group->count(),
            ];
            $cursor->addDay();
        }

        return $rows;
    }

    private function hours(Collection $sold): Collection
    {
        return $sold
            ->groupBy(fn (Order $order) => (int) $order->created_at->format('H'))
            ->map(fn (Collection $group, int $hour) => [
                'hour' => $hour,
                'count' => $group->count(),
                'pct' => round($group->count() / max(1, $sold->count()) * 100, 1),
            ])
            ->sortByDesc('count')
            ->take(5)
            ->map(fn (array $row) => (object) $row)
            ->values();
    }

    private function peakSlots(Collection $sold): array
    {
        if ($sold->isEmpty()) {
            return [];
        }

        return $sold
            ->groupBy(fn (Order $order) => intdiv((int) $order->created_at->format('H'), 2) * 2)
            ->map(function (Collection $group, int $start) use ($sold) {
                return [
                    'label' => sprintf('%02d:00–%02d:00', $start, ($start + 2) % 24),
                    'count' => $group->count(),
                    'pct' => round($group->count() / max(1, $sold->count()) * 100, 1),
                ];
            })
            ->sortByDesc('count')
            ->take(2)
            ->values()
            ->all();
    }

    private function topProducts(Collection $items): Collection
    {
        $totalQty = max(1, (int) $items->sum('quantity'));

        return $items
            ->groupBy(fn ($item) => trim((string) $item->product_name))
            ->map(fn (Collection $group, $name) => [
                'name' => (string) $name,
                'qty' => (int) $group->sum('quantity'),
                'revenue' => round((float) $group->sum('subtotal'), 2),
                'pct' => round((int) $group->sum('quantity') / $totalQty * 100, 1),
            ])
            ->sortByDesc('qty')
            ->take(8)
            ->map(fn (array $row) => (object) $row)
            ->values();
    }

    private function categories(Collection $items): Collection
    {
        $groups = $items->groupBy(function ($item) {
            if ($item->product?->category?->name) {
                return $item->product->category->name;
            }

            return $item->isCombo() ? 'Combos' : 'Otros';
        });

        $total = max(0.01, (float) $groups->sum(fn (Collection $group) => $group->sum('subtotal')));

        return $groups
            ->map(function (Collection $group, $name) use ($total) {
                $revenue = round((float) $group->sum('subtotal'), 2);

                return (object) [
                    'name' => (string) $name,
                    'revenue' => $revenue,
                    'pct' => round($revenue / $total * 100, 1),
                ];
            })
            ->sortByDesc('revenue')
            ->values();
    }

    private function channelBreakdown(Collection $sold, float $sales): array
    {
        $groups = $sold->groupBy(fn (Order $order) => $this->channelKey($order));
        $rows = [];

        foreach (self::CHANNEL_LABELS as $key => $label) {
            $group = $groups->get($key, collect());
            $total = round((float) $group->sum('total'), 2);
            $rows[] = [
                'key' => $key,
                'label' => $label,
                'count' => $group->count(),
                'total' => $total,
                'pct' => $sales > 0 ? round($total / $sales * 100, 1) : 0.0,
            ];
        }

        usort($rows, fn (array $a, array $b) => $b['total'] <=> $a['total']);

        return $rows;
    }

    private function rotationStats(Restaurant $restaurant, Collection $items, Collection $sold): array
    {
        $products = $restaurant->products()->get(['id', 'name', 'is_available', 'is_sold_out', 'stock']);
        $soldQty = $sold->isEmpty()
            ? collect()
            : $items->whereNotNull('product_id')->groupBy('product_id')->map(fn (Collection $group) => (int) $group->sum('quantity'));

        $soldOut = $products->filter(fn ($product) => (bool) $product->is_sold_out || ($product->stock !== null && (int) $product->stock <= 0))->values();
        $soldOutIds = $soldOut->pluck('id')->all();
        $lowRotation = $sold->isEmpty() ? collect() : $products->filter(function ($product) use ($soldOutIds, $soldQty) {
            if (in_array($product->id, $soldOutIds, true) || ! $product->is_available) {
                return false;
            }

            return (int) ($soldQty[$product->id] ?? 0) === 0;
        })->values();

        $productCount = max(1, $products->count());

        return [
            'product_count' => $products->count(),
            'sold_out_count' => $soldOut->count(),
            'sold_out' => $soldOut->take(5)->pluck('name')->values()->all(),
            'low_rotation_count' => $lowRotation->count(),
            'low_rotation_rate' => round($lowRotation->count() / $productCount * 100, 1),
            'low_rotation' => $lowRotation->take(5)->pluck('name')->values()->all(),
            'sold_count' => $sold->count(),
        ];
    }

    private function projection(
        Restaurant $restaurant,
        Collection $sold,
        Carbon $from,
        Carbon $to,
        string $channel,
        string $paymentMethod,
        string $period,
        float $sales,
        array $slots,
    ): array {
        $now = now();
        $historyEnd = $to->copy()->endOfDay()->gt($now) ? $now->copy() : $to->copy()->endOfDay();
        $historyStart = $historyEnd->copy()->subDays(29)->startOfDay();
        $historySold = $this->filteredOrders($restaurant, $historyStart, $historyEnd, $channel, $paymentMethod)
            ->whereIn('status', self::SOLD_STATUSES)
            ->get(['id', 'status', 'total', 'created_at']);

        $activeDays = $historySold->map(fn (Order $order) => $order->created_at->toDateString())->unique()->count();
        $isDemo = str_contains(Str::lower((string) ($restaurant->business?->slug ?? '')), 'demo');
        $isInitial = $isDemo || $activeDays < 14;

        $effectiveTo = $to->copy()->endOfDay()->gt($now) ? $now->copy() : $to->copy()->endOfDay();
        $elapsedDays = $from->copy()->startOfDay()->gt($effectiveTo)
            ? 1
            : max(1, (int) floor($from->copy()->startOfDay()->diffInDays($effectiveTo->copy()->startOfDay())) + 1);
        $spanDays = max(1, (int) floor($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay())) + 1);

        $projectMonth = ($period === 'month' && $from->isSameMonth($to))
            || ($from->day === 1 && $to->isSameMonth($now) && $to->isToday() && $from->isSameMonth($now));
        $periodDays = $projectMonth ? $to->daysInMonth : $spanDays;
        $projected = $sales > 0 ? round($sales / max(1, $elapsedDays) * $periodDays, 2) : 0.0;

        $weekdayStats = $historySold
            ->groupBy(fn (Order $order) => $order->created_at->isoWeekday())
            ->map(function (Collection $group) {
                $byDay = $group->groupBy(fn (Order $order) => $order->created_at->toDateString());

                return [
                    'sum' => (float) $group->sum('total'),
                    'days' => max(1, $byDay->count()),
                ];
            })
            ->map(fn (array $row) => round($row['sum'] / $row['days'], 2))
            ->sortDesc()
            ->take(2);

        $peakDays = $weekdayStats
            ->map(fn (float $avg, int $weekday) => [
                'label' => self::WEEKDAYS[$weekday] ?? (string) $weekday,
                'avg' => $avg,
            ])
            ->values()
            ->all();

        if ($peakDays === []) {
            $peakDays = collect($this->dailySeries($sold, $from, $to))
                ->sortByDesc('total')
                ->take(2)
                ->filter(fn (array $row) => $row['total'] > 0)
                ->map(fn (array $row) => ['label' => $row['label'], 'avg' => $row['total']])
                ->values()
                ->all();
        }

        $peakSlots = array_map(
            fn (array $slot) => $slot['label'].' ('.$slot['pct'].'%)',
            $slots,
        );

        $badge = $isInitial ? 'Estimación inicial / Recolectando datos' : 'Basado en historial real';
        $scopeLabel = $projectMonth ? 'mes' : 'periodo';
        $activeDaysLabel = $activeDays === 1 ? 'día' : 'días';
        $periodDaysLabel = $periodDays === 1 ? 'día' : 'días';
        $note = $isInitial
            ? ($isDemo
                ? 'Modo demo: la proyección es una referencia inicial y no representa certeza estadística.'
                : 'Historial corto ('.$activeDays.' '.$activeDaysLabel.' con ventas en los últimos 30 días): la proyección es una estimación inicial.')
            : 'Calculada con '.$activeDays.' '.$activeDaysLabel.' con ventas de los últimos 30 días; es una referencia, no una garantía.';

        return [
            'scope' => $scopeLabel,
            'label' => 'Proyección de cierre del '.$scopeLabel.' ('.$periodDays.' '.$periodDaysLabel.')',
            'projected' => $projected,
            'daily_avg' => round($sales / max(1, $elapsedDays), 2),
            'elapsed_days' => $elapsedDays,
            'period_days' => $periodDays,
            'active_days' => $activeDays,
            'history_window_days' => 30,
            'is_demo' => $isDemo,
            'confidence' => $isInitial ? 'initial' : 'historical',
            'badge' => $badge,
            'note' => $note,
            'peak_days' => $peakDays,
            'peak_slots' => $peakSlots,
        ];
    }

    private function diagnostics(
        Collection $sold,
        Collection $cancelled,
        float $sales,
        float $avg,
        float $avgPct,
        array $previous,
        array $rotation,
        array $channels,
        float $salesPct,
    ): array {
        $denominator = $sold->count() + $cancelled->count();
        $cancelRate = $denominator > 0 ? round($cancelled->count() / $denominator * 100, 1) : 0.0;
        $cancelLevel = $cancelRate > 12 ? 'red' : ($cancelRate > 5 ? 'amber' : 'green');
        $cancelDetail = $cancelled->count() > 0
            ? $cancelled->count().' de '.$denominator.' pedidos ('.$cancelRate.'%) · $'.number_format((float) $cancelled->sum('total'), 0, ',', '.').' no cobrados'
            : 'Sin cancelaciones en el rango seleccionado.';

        $ticketLevel = 'green';
        if ($previous['count'] > 0 && $previous['avg'] > 0) {
            $ticketLevel = $avgPct < -15 ? 'red' : ($avgPct < -5 ? 'amber' : 'green');
        }
        $ticketDetail = $previous['count'] > 0 && $previous['avg'] > 0
            ? 'Ticket actual $'.number_format($avg, 0, ',', '.').' vs. $'.number_format($previous['avg'], 0, ',', '.').' del periodo anterior ('.($avgPct >= 0 ? '+' : '').$avgPct.'%).'
            : 'Sin base previa comparable para calcular variación del ticket.';

        $rotationLevel = 'green';
        if ($rotation['sold_out_count'] >= 3 || $rotation['low_rotation_rate'] > 50) {
            $rotationLevel = 'red';
        } elseif ($rotation['sold_out_count'] > 0 || $rotation['low_rotation_rate'] > 25) {
            $rotationLevel = 'amber';
        }
        $rotationDetail = $sold->isEmpty()
            ? $rotation['sold_out_count'].' platos agotados · sin ventas completadas para evaluar rotación.'
            : $rotation['sold_out_count'].' platos agotados · '.$rotation['low_rotation_count'].' platos sin ventas ('.$rotation['low_rotation_rate'].'% del catálogo).';

        $maxChannel = collect($channels)->sortByDesc('total')->first();
        $maxShare = $sales > 0 && $maxChannel ? round($maxChannel['total'] / $sales * 100, 1) : 0.0;
        $activeChannels = collect($channels)->where('total', '>', 0)->count();
        $channelLevel = 'green';
        if ($sales > 0) {
            if ($maxShare > 90) {
                $channelLevel = $activeChannels > 1 ? 'red' : 'amber';
            } elseif ($maxShare > 70) {
                $channelLevel = 'amber';
            }
        }
        $channelDetail = $sales > 0 && $maxChannel
            ? 'Canal principal: '.$maxChannel['label'].' con '.$maxShare.'% de las ventas ('.$maxChannel['count'].' pedidos).'
            : 'Sin ventas para evaluar el balance entre canales.';

        $salesNote = $previous['sales'] > 0
            ? 'Ventas '.($salesPct >= 0 ? 'arriba' : 'abajo').' '.abs($salesPct).'% frente al periodo anterior.'
            : 'Sin ventas en el periodo anterior comparable.';

        return [
            [
                'key' => 'cancellations',
                'label' => 'Cancelaciones y rechazos',
                'level' => $cancelLevel,
                'value' => $cancelRate,
                'detail' => $cancelDetail,
                'context' => $salesNote,
            ],
            [
                'key' => 'ticket',
                'label' => 'Ticket promedio',
                'level' => $ticketLevel,
                'value' => $avgPct,
                'detail' => $ticketDetail,
                'context' => 'Pedidos completados: '.$sold->count().'.',
            ],
            [
                'key' => 'rotation',
                'label' => 'Agotados y baja rotación',
                'level' => $rotationLevel,
                'value' => $rotation['low_rotation_rate'],
                'detail' => $rotationDetail,
                'context' => $sold->isEmpty()
                    ? 'La rotación se evalúa cuando existan ventas completadas.'
                    : ($rotation['low_rotation_count'] > 0
                        ? 'Sin ventas: '.implode(', ', array_slice($rotation['low_rotation'], 0, 3)).'.'
                        : 'Todo el catálogo disponible tuvo movimiento.'),
            ],
            [
                'key' => 'channels',
                'label' => 'Balance entre canales',
                'level' => $channelLevel,
                'value' => $maxShare,
                'detail' => $channelDetail,
                'context' => collect($channels)->map(fn (array $row) => $row['label'].' '.$row['pct'].'%')->implode(' · '),
            ],
        ];
    }

    private function recommendations(
        array $diagnostics,
        array $projection,
        array $slots,
        Collection $topProducts,
        array $channels,
        float $sales,
        float $avg,
    ): array {
        $recommendations = [];
        $byKey = collect($diagnostics)->keyBy('key');

        $cancellations = $byKey->get('cancellations');
        if (($cancellations['level'] ?? 'green') !== 'green') {
            $recommendations[] = 'Revisa los motivos de cancelación y confirma pedidos antes de cocinar: '.$cancellations['detail'];
        }

        $ticket = $byKey->get('ticket');
        if (($ticket['level'] ?? 'green') !== 'green') {
            $recommendations[] = 'Impulsa combos, bebidas o adicionales para recuperar el ticket promedio: '.$ticket['detail'];
        }

        $rotation = $byKey->get('rotation');
        if (($rotation['level'] ?? 'green') !== 'green') {
            $recommendations[] = 'Ajusta inventario y carta: '.$rotation['detail'].' Revisa los platos sin ventas o con stock agotado.';
        }

        $channelDiag = $byKey->get('channels');
        if (($channelDiag['level'] ?? 'green') !== 'green') {
            $recommendations[] = 'Equilibra la venta entre canales: '.$channelDiag['detail'].' Promociona el canal con menor participación.';
        }

        if ($slots !== []) {
            $recommendations[] = 'Refuerza cocina y personal en la franja pico de '.$slots[0]['label'].' ('.$slots[0]['pct'].'% de los pedidos).';
        }

        if ($topProducts->isNotEmpty()) {
            $top = $topProducts->first();
            $recommendations[] = 'Mantén visible "'.$top->name.'" en la carta: '.$top->qty.' unidades y '.$top->pct.'% de las ventas del rango.';
        }

        if (count($recommendations) < 3) {
            $recommendations[] = 'Usa la proyección de cierre ('.$projection['label'].') para planear compras y flujo de caja: $'.number_format($projection['projected'], 0, ',', '.').'.';
        }

        if (count($recommendations) < 3) {
            $recommendations[] = $sales > 0
                ? 'Con ventas registradas, mantén el ticket promedio de $'.number_format($avg, 0, ',', '.').' y compara este reporte cada semana.'
                : 'Revisa los filtros o amplía el rango para obtener más historial antes de tomar decisiones.';
        }

        if (count($recommendations) < 3) {
            $active = collect($channels)->where('total', '>', 0)->pluck('label')->implode(' y ');
            $recommendations[] = $active !== ''
                ? 'Sigue monitoreando el mix de canales ('.$active.') y exporta el reporte al cierre de cada semana.'
                : 'Exporta este reporte al cierre de cada semana para comparar periodos.';
        }

        return array_slice($recommendations, 0, 5);
    }

    private function detailRow(Order $order): array
    {
        $paymentKey = $this->paymentKey($order);
        $paymentLabel = $paymentKey === ''
            ? 'Sin especificar'
            : (PaymentMethodsService::CATALOG[$paymentKey]['label'] ?? Str::ucfirst(str_replace('_', ' ', $paymentKey)));

        return [
            'code' => (string) $order->order_number,
            'datetime' => $order->created_at?->copy(),
            'channel' => $this->channelKey($order),
            'channel_label' => self::CHANNEL_LABELS[$this->channelKey($order)] ?? 'Mesa',
            'payment_label' => $paymentLabel,
            'status' => (string) $order->status,
            'status_label' => self::STATUS_LABELS[$order->status] ?? Str::ucfirst((string) $order->status),
            'subtotal' => round((float) $order->subtotal, 2),
            'delivery_fee' => round((float) $order->delivery_fee, 2),
            'discount_total' => round((float) $order->discount_total, 2),
            'total' => round((float) $order->total, 2),
            'is_cancelled' => $order->status === 'cancelled',
        ];
    }

    private function paymentKey(Order $order): string
    {
        $raw = Str::lower(trim((string) $order->payment_method));

        if ($raw === '' && preg_match('/Pago:\s*([^\r\n]+)/iu', (string) $order->notes, $matches) === 1) {
            $raw = Str::lower(trim($matches[1]));
        }

        return $raw;
    }

    private function channelKey(Order $order): string
    {
        if ($order->order_type === 'delivery') {
            return 'delivery';
        }

        return $order->restaurant_table_id !== null ? 'dine_in' : 'takeaway';
    }

    private function rangeLabel(Carbon $from, Carbon $to): string
    {
        if ($from->isSameDay($to)) {
            return $from->format('d/m/Y');
        }

        return $from->format('d/m/Y').' al '.$to->format('d/m/Y');
    }

    private function pct(float|int $current, float|int $previous): float
    {
        if ((float) $previous === 0.0) {
            return $current > 0 ? 100.0 : 0.0;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }
}
