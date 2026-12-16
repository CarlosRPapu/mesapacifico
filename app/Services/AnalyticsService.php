<?php

namespace App\Services;

use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\Visit;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AnalyticsService
{
    public function dashboard(Restaurant $restaurant): array
    {
        $todayDate = $restaurant->todayDateString();
        $yesterdayDate = Carbon::createFromFormat('Y-m-d', $todayDate)->subDay()->toDateString();

        [$todayStart, $todayEnd] = $restaurant->dayRange($todayDate);
        [$yesterdayStart, $yesterdayEnd] = $restaurant->dayRange($yesterdayDate);

        $todayOrders = $this->paidBetween($restaurant, $todayStart, now())->get();
        $yesterdayOrders = $this->paidBetween($restaurant, $yesterdayStart, $yesterdayEnd)->get();
        $sales = (float) $todayOrders->sum('total');
        $prev = (float) $yesterdayOrders->sum('total');
        $paidCount = $todayOrders->count();
        $prevPaidCount = $yesterdayOrders->count();
        $avg = $paidCount ? $sales / $paidCount : 0;
        $prevAvg = $prevPaidCount ? $prev / $prevPaidCount : 0;

        // "Pedidos de hoy" cuenta todos los pedidos operativos del día (no
        // solo los pagados) para que sea coherente con "Pedidos nuevos".
        $todayOrderCount = $this->operationalBetween($restaurant, $todayStart, $todayEnd)->count();
        $yesterdayOrderCount = $this->operationalBetween($restaurant, $yesterdayStart, $yesterdayEnd)->count();

        // "Pedidos nuevos" se limita al día actual en la zona del local: no
        // arrastra pedidos pendientes de días anteriores.
        $newOrders = $this->operationalBetween($restaurant, $todayStart, $todayEnd)
            ->where('status', 'pending')
            ->count();

        $topHour = $todayOrders
            ->filter(fn ($order) => $order->paid_at !== null)
            ->groupBy(fn ($order) => $order->paid_at->format('H'))
            ->map(fn ($group, $hour) => ['hour' => (int) $hour, 'count' => $group->count()])
            ->sortByDesc('count')
            ->first();

        return [
            'sales' => $sales, 'sales_pct' => $this->pct($sales, $prev),
            'orders' => $todayOrderCount, 'orders_pct' => $this->pct($todayOrderCount, $yesterdayOrderCount),
            'avg' => $avg, 'avg_pct' => $this->pct($avg, $prevAvg),
            'new_orders' => $newOrders,
            'top_product' => $this->topProducts($restaurant, $todayStart, now(), 1)->first(),
            'top_hour' => $topHour,
            'channels' => $this->channels($restaurant, $todayStart, now()),
        ];
    }

    private function operationalBetween(Restaurant $restaurant, Carbon $from, Carbon $to)
    {
        return $restaurant->orders()
            ->whereIn('order_type', ['dine_in', 'delivery'])
            ->where('status', '!=', 'cancelled')
            ->whereBetween('created_at', [$from, $to]);
    }

    public function report(Restaurant $restaurant, Carbon $from, Carbon $to): array
    {
        $length = max(1, $from->diffInSeconds($to));
        $prevTo = $from->copy()->subSecond();
        $prevFrom = $prevTo->copy()->subSeconds($length);
        $orders = $this->paidBetween($restaurant, $from, $to)->with('items.product.category')->get();
        $prev = $this->paidBetween($restaurant, $prevFrom, $prevTo)->get();
        $sales = (float) $orders->sum('total');
        $prevSales = (float) $prev->sum('total');
        $count = $orders->count();
        $prevCount = $prev->count();
        $avg = $count ? $sales / $count : 0;
        $prevAvg = $prevCount ? $prevSales / $prevCount : 0;

        return [
            'sales' => $sales, 'sales_pct' => $this->pct($sales, $prevSales),
            'orders' => $count, 'orders_pct' => $this->pct($count, $prevCount),
            'avg' => $avg, 'avg_pct' => $this->pct($avg, $prevAvg),
            'top_products' => $this->topProducts($restaurant, $from, $to, 8),
            'categories' => $this->categories($orders),
            'hours' => $this->hours($orders),
            'channels' => $this->channels($restaurant, $from, $to),
            'prep' => $this->prepStats($restaurant, $from, $to),
        ];
    }

    private function paidBetween(Restaurant $restaurant, Carbon $from, Carbon $to)
    {
        return $restaurant->orders()->where('status', 'paid')->whereBetween('paid_at', [$from, $to]);
    }

    private function pct(float|int $current, float|int $previous): float
    {
        if ((float) $previous === 0.0) {
            return $current > 0 ? 100.0 : 0.0;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }

    private function topProducts(Restaurant $r, Carbon $from, Carbon $to, int $limit): Collection
    {
        $base = OrderItem::query()->whereHas('order', fn ($q) => $q->where('restaurant_id', $r->id)->where('status', 'paid')->whereBetween('paid_at', [$from, $to]));
        $total = max(1, (int) (clone $base)->sum('quantity'));
        $rows = (clone $base)->selectRaw('product_name, SUM(quantity) qty, SUM(subtotal) revenue')->groupBy('product_name')->orderByDesc('qty')->limit($limit)->get();

        return $rows->map(fn ($x) => (object) ['name' => $x->product_name, 'qty' => (int) $x->qty, 'revenue' => (float) $x->revenue, 'pct' => round($x->qty / $total * 100, 1)]);
    }

    private function hours(Collection $orders): Collection
    {
        return $orders->groupBy(fn ($o) => $o->paid_at?->format('H') ?? '00')->map(fn ($g, $h) => (object) ['hour' => (int) $h, 'count' => $g->count(), 'pct' => round($g->count() / max(1, $orders->count()) * 100, 1)])->sortByDesc('count')->take(5)->values();
    }

    private function categories(Collection $orders): Collection
    {
        $items = $orders->flatMap->items;
        $groups = $items->groupBy(fn ($i) => $i->product?->category?->name ?? 'Otros')->map(fn ($g, $n) => (object) ['name' => $n, 'revenue' => (float) $g->sum('subtotal')]);
        $total = max(1, (float) $groups->sum('revenue'));

        return $groups->map(fn ($x) => (object) ['name' => $x->name, 'revenue' => $x->revenue, 'pct' => round($x->revenue / $total * 100, 1)])->sortByDesc('revenue')->values();
    }

    private function channels(Restaurant $r, Carbon $from, Carbon $to): array
    {
        $rows = Visit::query()->whereHas('smartLink', fn ($q) => $q->where('restaurant_id', $r->id))->whereBetween('visited_at', [$from, $to])->selectRaw('source, COUNT(*) c')->groupBy('source')->pluck('c', 'source');
        $nfc = (int) ($rows['nfc'] ?? 0);
        $qr = (int) ($rows['qr'] ?? 0);
        $scanTotal = $nfc + $qr;

        return ['nfc' => $scanTotal ? round($nfc / $scanTotal * 100, 1) : 0, 'qr' => $scanTotal ? round($qr / $scanTotal * 100, 1) : 0, 'direct' => (int) ($rows['direct'] ?? 0)];
    }

    private function prepStats(Restaurant $r, Carbon $from, Carbon $to): array
    {
        $orders = $r->orders()->whereNotNull('preparing_at')->whereNotNull('ready_at')->whereBetween('created_at', [$from, $to])->get();
        $mins = $orders->map(fn ($o) => $o->preparing_at->diffInMinutes($o->ready_at));
        $onTime = $orders->filter(fn ($o) => $o->estimated_minutes && $o->preparing_at->diffInMinutes($o->ready_at) <= $o->estimated_minutes)->count();

        return ['average' => $mins->count() ? round($mins->avg(),1) : 0, 'on_time_pct' => $orders->count() ? round($onTime / $orders->count() * 100,1) : 0];
    }
}
