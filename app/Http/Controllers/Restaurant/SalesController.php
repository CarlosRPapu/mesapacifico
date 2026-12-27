<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\Restaurant;
use App\Services\AnalyticsService;
use App\Services\PaymentMethodsService;
use App\Services\SalesCsvRenderer;
use App\Services\SalesPdfRenderer;
use App\Services\SalesReportService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class SalesController extends Controller
{
    public function index(
        Request $request,
        AnalyticsService $analytics,
        SalesReportService $salesReport,
        PaymentMethodsService $paymentMethods,
    ) {
        [$restaurant, $report, $period, $from, $to] = $this->resolveReport($request, $salesReport);
        $stats = $analytics->report($restaurant, $from, $to);
        $channels = SalesReportService::CHANNELS;
        $paymentOptions = collect($paymentMethods->keys())
            ->mapWithKeys(fn (string $key) => [$key => $paymentMethods->label($key)])
            ->all();
        $maxDaily = $report['daily'] === [] ? 0 : max(array_column($report['daily'], 'total'));
        $labelStep = max(1, (int) ceil(count($report['daily']) / 10));

        return view('restaurant.sales', compact('restaurant', 'stats', 'period', 'from', 'to', 'report', 'channels', 'paymentOptions', 'maxDaily', 'labelStep'));
    }

    public function exportPdf(Request $request, SalesReportService $salesReport, SalesPdfRenderer $renderer): Response
    {
        [, $report] = $this->resolveReport($request, $salesReport);
        $content = $renderer->render($report);

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->filename($report, 'pdf').'"',
            'Content-Length' => (string) strlen($content),
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function exportCsv(Request $request, SalesReportService $salesReport, SalesCsvRenderer $renderer): Response
    {
        [, $report] = $this->resolveReport($request, $salesReport);
        $content = $renderer->render($report);

        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$this->filename($report, 'csv').'"',
            'Content-Length' => (string) strlen($content),
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function resolveReport(Request $request, SalesReportService $salesReport): array
    {
        $restaurant = $request->user()->business?->restaurant;
        abort_unless($restaurant, 404);

        $period = (string) $request->query('period', 'today');
        $period = in_array($period, ['today', 'week', 'month', 'custom'], true) ? $period : 'today';

        if ($period === 'custom') {
            $dates = $request->validate([
                'from' => ['required', 'date'],
                'to' => ['required', 'date', 'after_or_equal:from'],
            ], [
                'from.required' => 'Elige la fecha de inicio. Escríbela para continuar.',
                'from.date' => 'La fecha de inicio no es válida. Elige una fecha del calendario.',
                'to.required' => 'Elige la fecha de fin. Escríbela para continuar.',
                'to.date' => 'La fecha de fin no es válida. Elige una fecha del calendario.',
                'to.after_or_equal' => 'La fecha de fin debe ser igual o posterior a la fecha de inicio. Corrige el rango.',
            ], [
                'from' => 'fecha desde',
                'to' => 'fecha hasta',
            ]);

            $from = Carbon::parse($dates['from'])->startOfDay();
            $to = Carbon::parse($dates['to'])->endOfDay();
        } else {
            [$from, $to] = match ($period) {
                'week' => [now()->startOfWeek(), now()],
                'month' => [now()->startOfMonth(), now()],
                default => [now()->startOfDay(), now()],
            };
        }

        $report = $salesReport->build(
            $restaurant,
            $from,
            $to,
            (string) $request->query('channel', 'all'),
            (string) $request->query('payment_method', 'all'),
            $period,
        );

        return [$restaurant, $report, $period, $from, $to];
    }

    private function filename(array $report, string $extension): string
    {
        $parts = [
            'ventas',
            $report['from']->format('Y-m-d'),
            $report['to']->format('Y-m-d'),
        ];

        if ($report['filters']['channel'] !== 'all') {
            $parts[] = Str::slug($report['filters']['channel']);
        }

        if ($report['filters']['payment_method'] !== 'all') {
            $parts[] = Str::slug(str_replace('_', '-', $report['filters']['payment_method']));
        }

        return implode('-', $parts).'.'.$extension;
    }
}
