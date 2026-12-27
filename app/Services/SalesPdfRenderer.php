<?php

namespace App\Services;

use App\Support\SimplePdf;
use Carbon\CarbonInterface;

class SalesPdfRenderer
{
    private const BG = '#07100f';

    private const PANEL = '#0d1816';

    private const PANEL_2 = '#12211e';

    private const LINE = '#24332f';

    private const TEXT = '#f7f1e7';

    private const MUTED = '#a8b2ae';

    private const TEAL = '#0f8f83';

    private const TEAL_2 = '#0a655e';

    private const TEAL_LIGHT = '#8fe3d8';

    private const GOLD = '#dfc07a';

    private const DANGER = '#ef5d62';

    private const WARN = '#e2a84a';

    private const OK = '#35c77d';

    private const MARGIN = 36.0;

    private const CONTENT_BOTTOM = 790.0;

    private SimplePdf $pdf;

    private array $report = [];

    private float $y = 0.0;

    public function render(array $report): string
    {
        $this->report = $report;
        $this->pdf = new SimplePdf(null, null, 'Reporte de ventas · '.$report['restaurant']['name']);
        $this->startFirstPage();
        $this->renderKpis();

        if (! $report['has_sales']) {
            $this->renderEmptyBanner();
        }

        $this->renderCashAndPayments();
        $this->renderDailyChart();
        $this->renderSlotsAndChannels();
        $this->renderTopProducts();
        $this->renderProjection();
        $this->renderDiagnostics();
        $this->renderRecommendations();
        $this->stampFooters();

        return $this->pdf->output();
    }

    private function startFirstPage(): void
    {
        $this->pdf->addPage();
        $this->pdf->rect(0, 0, $this->pdf->getWidth(), $this->pdf->getHeight(), self::BG);
        $this->pdf->rect(0, 0, $this->pdf->getWidth(), 4, self::TEAL);

        $restaurant = $this->report['restaurant'];
        $this->pdf->circle(55, 44, 16, self::TEAL_2);
        $this->pdf->text($restaurant['initial'], 55, 36, 14, self::TEXT, true, 'center');
        $this->pdf->text($this->pdf->fitText($restaurant['name'], 260, 16, true), 82, 25, 16, self::TEXT, true);
        $this->pdf->text('Ventas de mesapacifico.com', 82, 47, 8.5, self::MUTED);

        $right = $this->pdf->getWidth() - self::MARGIN;
        $this->pdf->text('REPORTE DE VENTAS', $right, 24, 8.2, self::GOLD, true, 'right');
        $this->pdf->text($this->report['range_label'], $right, 37, 12, self::TEXT, true, 'right');
        $filterText = $this->report['filters']['channel_label'].' · '.$this->report['filters']['payment_label'];
        $this->pdf->text($this->pdf->fitText($filterText, 240, 7.8), $right, 56, 7.8, self::MUTED, false, 'right');

        $this->pdf->line(self::MARGIN, 74, $right, 74, self::LINE, 0.7);
        $this->y = 86;
    }

    private function startContentPage(): void
    {
        $this->pdf->addPage();
        $this->pdf->rect(0, 0, $this->pdf->getWidth(), $this->pdf->getHeight(), self::BG);
        $this->pdf->rect(0, 0, $this->pdf->getWidth(), 4, self::TEAL);

        $restaurant = $this->report['restaurant'];
        $this->pdf->circle(48, 24, 10, self::TEAL_2);
        $this->pdf->text($restaurant['initial'], 48, 18, 9, self::TEXT, true, 'center');
        $this->pdf->text($this->pdf->fitText($restaurant['name'], 300, 10, true), 65, 16, 10, self::TEXT, true);
        $right = $this->pdf->getWidth() - self::MARGIN;
        $this->pdf->text('Reporte de ventas · continuación', $right, 17, 8, self::MUTED, false, 'right');
        $this->pdf->line(self::MARGIN, 42, $right, 42, self::LINE, 0.7);
        $this->y = 56;
    }

    private function ensureSpace(float $height, string $continuationTitle = ''): void
    {
        if ($this->y + $height > self::CONTENT_BOTTOM) {
            $this->startContentPage();

            if ($continuationTitle !== '') {
                $this->pdf->text($continuationTitle, self::MARGIN, $this->y, 11, self::TEXT, true);
                $this->y += 18;
            }
        }
    }

    private function renderKpis(): void
    {
        $report = $this->report;
        $gap = 10.0;
        $width = ($this->contentWidth() - ($gap * 3)) / 4;
        $height = 80.0;

        $cards = [
            [
                'label' => 'VENTAS NETAS',
                'value' => $this->money((float) $report['sales']),
                'sub' => $report['previous']['sales'] > 0
                    ? $this->pctText((float) $report['sales_pct']).' vs. periodo anterior'
                    : 'Sin base previa comparable',
                'subColor' => $report['previous']['sales'] > 0 && $report['sales_pct'] < 0 ? self::DANGER : self::TEAL_LIGHT,
            ],
            [
                'label' => 'PEDIDOS COMPLETADOS',
                'value' => number_format((int) $report['completed_count'], 0, ',', '.'),
                'sub' => $report['cancelled_count'].' cancelados · '.$report['pending_count'].' pendientes',
                'subColor' => self::MUTED,
            ],
            [
                'label' => 'TICKET PROMEDIO',
                'value' => $this->money((float) $report['avg']),
                'sub' => $report['previous']['count'] > 0 && $report['previous']['avg'] > 0
                    ? $this->pctText((float) $report['avg_pct']).' vs. periodo anterior'
                    : 'Sin base previa comparable',
                'subColor' => $report['previous']['count'] > 0 && $report['avg_pct'] < 0 ? self::WARN : self::TEAL_LIGHT,
            ],
            [
                'label' => 'PROYECCIÓN DE CIERRE',
                'value' => $this->money((float) $report['projection']['projected']),
                'sub' => $report['projection']['confidence'] === 'initial' ? 'Estimación inicial' : 'Basado en historial real',
                'subColor' => $report['projection']['confidence'] === 'initial' ? self::GOLD : self::TEAL_LIGHT,
            ],
        ];

        foreach ($cards as $index => $card) {
            $x = self::MARGIN + ($index * ($width + $gap));
            $this->panel($x, $this->y, $width, $height);
            $this->pdf->text($card['label'], $x + 12, $this->y + 13, 6.8, self::MUTED, true);
            $this->pdf->text($this->pdf->fitText($card['value'], $width - 24, 14.5, true), $x + 12, $this->y + 31, 14.5, self::TEXT, true);
            $this->pdf->text($this->pdf->fitText($card['sub'], $width - 24, 7), $x + 12, $this->y + 58, 7, $card['subColor']);
        }

        $this->y += $height + 12;
    }

    private function renderEmptyBanner(): void
    {
        $report = $this->report;
        $title = $report['has_data'] ? 'Sin ventas completadas en el rango seleccionado' : 'Sin pedidos en el rango seleccionado';
        $detail = $report['has_data']
            ? 'Hay pedidos pendientes o cancelados, pero no ventas completadas con los filtros actuales.'
            : 'Prueba ampliar las fechas o cambiar los filtros de canal y medio de pago.';

        $height = 58.0;
        $this->ensureSpace($height);
        $this->panel(self::MARGIN, $this->y, $this->contentWidth(), $height, '#17150d');
        $this->pdf->rect(self::MARGIN, $this->y, 4, $height, self::GOLD);
        $this->pdf->circle(self::MARGIN + 24, $this->y + 29, 9, '#3a2f18');
        $this->pdf->text('!', self::MARGIN + 24, $this->y + 23, 11, self::GOLD, true, 'center');
        $this->pdf->text($title, self::MARGIN + 42, $this->y + 12, 10, self::TEXT, true);
        $this->pdf->wrappedText($detail, self::MARGIN + 42, $this->y + 30, $this->contentWidth() - 58, 7.8, self::MUTED);
        $this->y += $height + 14;
    }

    private function renderCashAndPayments(): void
    {
        $height = 144.0;
        $gap = 13.0;
        $width = ($this->contentWidth() - $gap) / 2;
        $this->ensureSpace($height + 6, 'Resumen de caja y pagos');

        $x = self::MARGIN;
        $this->panel($x, $this->y, $width, $height);
        $this->pdf->text('Cuadre de caja y medios', $x + 14, $this->y + 13, 9.5, self::TEXT, true);

        $report = $this->report;
        $cash = $report['cash'];
        $sales = max(0.01, (float) $report['sales']);
        $rows = [
            ['label' => 'Efectivo', 'count' => $cash['cash_count'], 'total' => $cash['cash_total'], 'color' => self::GOLD],
            ['label' => 'Medios digitales', 'count' => $cash['digital_count'], 'total' => $cash['digital_total'], 'color' => self::TEAL],
            ['label' => 'Otros / sin método', 'count' => $cash['other_count'], 'total' => $cash['other_total'], 'color' => self::MUTED],
        ];

        foreach ($rows as $index => $row) {
            $rowTop = $this->y + 42 + ($index * 32);
            $this->pdf->text($row['label'], $x + 14, $rowTop, 8.2, self::TEXT, true);
            $this->pdf->text($row['count'].' pagos', $x + 14, $rowTop + 12, 6.8, self::MUTED);
            $this->pdf->text($this->money((float) $row['total']), $x + $width - 14, $rowTop, 8.8, self::TEXT, true, 'right');
            $barWidth = $width - 28;
            $barTop = $rowTop + 22;
            $this->pdf->rect($x + 14, $barTop, $barWidth, 4.5, '#1a2a27');
            $fillWidth = min($barWidth, max(0.0, ((float) $row['total'] / $sales) * $barWidth));
            if ($fillWidth > 0) {
                $this->pdf->rect($x + 14, $barTop, $fillWidth, 4.5, $row['color']);
            }
        }

        $this->renderPaymentMethodsPanel($x + $width + $gap, $this->y, $width, $height);
        $this->y += $height + 16;
    }

    private function renderPaymentMethodsPanel(float $x, float $top, float $width, float $height): void
    {
        $this->panel($x, $top, $width, $height);
        $this->pdf->text('Medios de pago', $x + 14, $top + 13, 9.5, self::TEXT, true);
        $methods = array_slice($this->report['payment_breakdown'], 0, 5);

        if ($methods === []) {
            $this->pdf->text('Sin pagos registrados en el rango.', $x + 14, $top + 44, 8.2, self::MUTED);

            return;
        }

        foreach ($methods as $index => $method) {
            $rowTop = $top + 39 + ($index * 19);
            $color = match ($method['group']) {
                'cash' => self::GOLD,
                'digital' => self::TEAL,
                default => self::MUTED,
            };
            $this->pdf->circle($x + 18, $rowTop + 5, 2.2, $color);
            $this->pdf->text($this->pdf->fitText($method['label'], $width - 158, 8), $x + 26, $rowTop, 8, self::TEXT);
            $rightText = $method['count'].' pagos · '.$this->money((float) $method['total']).' · '.$method['pct'].'%';
            $this->pdf->text($this->pdf->fitText($rightText, 130, 7), $x + $width - 14, $rowTop + 0.5, 7, self::MUTED, false, 'right');
        }
    }

    private function renderDailyChart(): void
    {
        $height = 208.0;
        $this->ensureSpace($height + 6, 'Ventas por día');
        $x = self::MARGIN;
        $top = $this->y;
        $width = $this->contentWidth();
        $this->panel($x, $top, $width, $height);

        $daily = $this->report['daily'];
        $maxTotal = $daily === [] ? 0.0 : max(array_map(fn (array $row) => (float) $row['total'], $daily));
        $this->pdf->text('Ventas por día', $x + 14, $top + 13, 9.5, self::TEXT, true);
        $meta = $this->report['days'].' día(s) · máximo '.$this->money($maxTotal);
        $this->pdf->text($meta, $x + $width - 14, $top + 15, 7.2, self::MUTED, false, 'right');

        $chartX = $x + 64;
        $chartRight = $x + $width - 18;
        $chartTop = $top + 48;
        $chartBottom = $top + $height - 34;
        $chartWidth = $chartRight - $chartX;
        $chartHeight = $chartBottom - $chartTop;

        for ($grid = 0; $grid <= 2; $grid++) {
            $gridY = $chartTop + ($chartHeight * $grid / 2);
            $this->pdf->line($chartX, $gridY, $chartRight, $gridY, self::LINE, 0.4);
            $value = $maxTotal * (1 - ($grid / 2));
            $this->pdf->text($this->compactMoney($value), $chartX - 8, $gridY - 3.5, 6.5, self::MUTED, false, 'right');
        }

        if ($maxTotal <= 0) {
            $this->pdf->text('Sin ventas registradas en este rango.', $chartX + ($chartWidth / 2), $chartTop + ($chartHeight / 2) - 4, 8.5, self::MUTED, false, 'center');
            $this->y += $height + 16;

            return;
        }

        $count = count($daily);
        $slotWidth = $chartWidth / max(1, $count);
        $barWidth = max(2.4, min(18.0, $slotWidth * 0.62));
        $labelStep = max(1, (int) ceil($count / 12));

        foreach ($daily as $index => $row) {
            $total = (float) $row['total'];
            $barHeight = $total > 0 ? max(2.0, ($total / $maxTotal) * $chartHeight) : 0.0;
            $centerX = $chartX + (($index + 0.5) * $slotWidth);

            if ($barHeight > 0) {
                $barColor = abs($total - $maxTotal) < 0.001 ? self::GOLD : self::TEAL;
                $this->pdf->rect($centerX - ($barWidth / 2), $chartBottom - $barHeight, $barWidth, $barHeight, $barColor);
            }

            if ($index % $labelStep === 0 || $index === $count - 1) {
                $this->pdf->text($row['label'], $centerX, $chartBottom + 7, 6.2, self::MUTED, false, 'center');
            }
        }

        $this->y += $height + 16;
    }

    private function renderSlotsAndChannels(): void
    {
        $height = 112.0;
        $gap = 13.0;
        $width = ($this->contentWidth() - $gap) / 2;
        $this->ensureSpace($height + 6, 'Franjas pico y canales');

        $x = self::MARGIN;
        $top = $this->y;
        $this->panel($x, $top, $width, $height);
        $this->pdf->text('Franjas pico', $x + 14, $top + 13, 9.5, self::TEXT, true);

        $slots = array_slice($this->report['peak_slots'], 0, 2);
        if ($slots === []) {
            $this->pdf->text('Sin pedidos suficientes para calcular franjas pico.', $x + 14, $top + 44, 8.2, self::MUTED);
        } else {
            foreach ($slots as $index => $slot) {
                $rowTop = $top + 41 + ($index * 31);
                $this->pdf->text($slot['label'], $x + 14, $rowTop, 9.5, self::TEXT, true);
                $this->pdf->text($slot['count'].' pedidos', $x + 14, $rowTop + 12, 6.8, self::MUTED);
                $this->pdf->text($slot['pct'].'%', $x + $width - 14, $rowTop, 9.5, self::GOLD, true, 'right');
                $barWidth = $width - 28;
                $this->pdf->rect($x + 14, $rowTop + 22, $barWidth, 4, '#1a2a27');
                $this->pdf->rect($x + 14, $rowTop + 22, min($barWidth, ($slot['pct'] / 100) * $barWidth), 4, self::TEAL);
            }
        }

        $x2 = $x + $width + $gap;
        $this->panel($x2, $top, $width, $height);
        $this->pdf->text('Canales de venta', $x2 + 14, $top + 13, 9.5, self::TEXT, true);
        $channels = $this->report['channels'];
        $hasChannels = collect($channels)->where('total', '>', 0)->isNotEmpty();

        if (! $hasChannels) {
            $this->pdf->text('Sin ventas para comparar canales.', $x2 + 14, $top + 44, 8.2, self::MUTED);
        } else {
            foreach ($channels as $index => $channel) {
                $rowTop = $top + 35 + ($index * 24);
                $this->pdf->text($channel['label'], $x2 + 14, $rowTop, 8.2, self::TEXT, true);
                $right = $channel['count'].' ped. · '.$this->money((float) $channel['total']).' ('.$channel['pct'].'%)';
                $this->pdf->text($this->pdf->fitText($right, $width - 100, 7), $x2 + $width - 14, $rowTop + 0.5, 7, self::MUTED, false, 'right');
                $barWidth = $width - 28;
                $this->pdf->rect($x2 + 14, $rowTop + 13, $barWidth, 4, '#1a2a27');
                if ((float) $channel['total'] > 0) {
                    $this->pdf->rect($x2 + 14, $rowTop + 13, min($barWidth, ($channel['pct'] / 100) * $barWidth), 4, self::TEAL);
                }
            }
        }

        $this->y += $height + 16;
    }

    private function renderTopProducts(): void
    {
        $products = $this->report['top_products'];
        $count = $products->count();
        $height = $count === 0 ? 88.0 : 50.0 + ($count * 19.0) + 6.0;
        $this->ensureSpace($height + 6, 'Productos más vendidos');

        $x = self::MARGIN;
        $top = $this->y;
        $width = $this->contentWidth();
        $this->panel($x, $top, $width, $height);
        $this->pdf->text('Productos más vendidos', $x + 14, $top + 13, 9.5, self::TEXT, true);

        if ($count === 0) {
            $this->pdf->text('Sin productos vendidos en el rango seleccionado.', $x + 14, $top + 44, 8.2, self::MUTED);
            $this->y += $height + 16;

            return;
        }

        $right = $x + $width - 14;
        $headerTop = $top + 33;
        $this->pdf->text('#', $x + 14, $headerTop, 6.8, self::MUTED, true);
        $this->pdf->text('PRODUCTO', $x + 36, $headerTop, 6.8, self::MUTED, true);
        $this->pdf->text('UNID.', $x + 372, $headerTop, 6.8, self::MUTED, true, 'right');
        $this->pdf->text('INGRESOS', $x + 468, $headerTop, 6.8, self::MUTED, true, 'right');
        $this->pdf->text('PART.', $right, $headerTop, 6.8, self::MUTED, true, 'right');
        $this->pdf->line($x + 14, $top + 45, $right, $top + 45, self::LINE, 0.5);

        foreach ($products as $index => $product) {
            $rowTop = $top + 52 + ($index * 19);
            if ($index > 0) {
                $this->pdf->line($x + 14, $rowTop - 4, $right, $rowTop - 4, '#172521', 0.35);
            }
            $this->pdf->text((string) ($index + 1), $x + 14, $rowTop, 7.8, self::MUTED);
            $this->pdf->text($this->pdf->fitText($product->name, 320, 8.4), $x + 36, $rowTop, 8.4, self::TEXT);
            $this->pdf->text((string) $product->qty, $x + 372, $rowTop, 8.4, self::TEXT, true, 'right');
            $this->pdf->text($this->money((float) $product->revenue), $x + 468, $rowTop, 8.2, self::TEXT, false, 'right');
            $this->pdf->text($product->pct.'%', $right, $rowTop, 8.2, self::GOLD, true, 'right');
        }

        $this->y += $height + 16;
    }

    private function renderProjection(): void
    {
        $projection = $this->report['projection'];
        $width = $this->contentWidth();
        $noteLines = array_slice($this->pdf->wrapLines($projection['note'], $width - 28, 7.8), 0, 2);
        $noteHeight = count($noteLines) * 10.5;
        $height = max(114.0, 68.0 + $noteHeight + 28.0);
        $this->ensureSpace($height + 6, 'Proyección de cierre');

        $x = self::MARGIN;
        $top = $this->y;
        $this->panel($x, $top, $width, $height);
        $this->pdf->text($projection['label'], $x + 14, $top + 13, 9.5, self::TEXT, true);

        $badge = $projection['badge'];
        $initial = $projection['confidence'] === 'initial';
        $badgeWidth = $this->pdf->stringWidth($badge, 7, true) + 16;
        $badgeX = $x + $width - 14 - $badgeWidth;
        $this->pdf->rect($badgeX, $top + 11, $badgeWidth, 15, $initial ? '#3a2f18' : '#0f3a35');
        $this->pdf->text($badge, $badgeX + ($badgeWidth / 2), $top + 15, 7, $initial ? self::GOLD : self::TEAL_LIGHT, true, 'center');

        $this->pdf->text('Cierre estimado', $x + 14, $top + 38, 6.8, self::MUTED, true);
        $this->pdf->text($this->pdf->fitText($this->money((float) $projection['projected']), 170, 19, true), $x + 14, $top + 49, 19, $initial ? self::GOLD : self::TEAL_LIGHT, true);

        $this->pdf->text('Promedio diario', $x + 200, $top + 38, 6.8, self::MUTED, true);
        $this->pdf->text($this->money((float) $projection['daily_avg']), $x + 200, $top + 52, 11, self::TEXT, true);

        $this->pdf->text('Días transcurridos / periodo', $x + 318, $top + 38, 6.8, self::MUTED, true);
        $this->pdf->text($projection['elapsed_days'].' / '.$projection['period_days'], $x + 318, $top + 52, 11, self::TEXT, true);

        $this->pdf->text('Días con ventas (30d)', $x + 428, $top + 38, 6.8, self::MUTED, true);
        $this->pdf->text((string) $projection['active_days'], $x + 428, $top + 52, 11, self::TEXT, true);

        foreach ($noteLines as $index => $line) {
            $this->pdf->text($line, $x + 14, $top + 73 + ($index * 10.5), 7.8, self::MUTED);
        }

        $peakDays = collect($projection['peak_days'])->map(fn (array $row) => $row['label'].' ('.$this->money((float) $row['avg']).')')->implode(' · ');
        $peakSlots = implode(' · ', $projection['peak_slots']);
        $peakText = 'Días pico: '.($peakDays !== '' ? $peakDays : 'sin datos').'  |  Franjas pico: '.($peakSlots !== '' ? $peakSlots : 'sin datos');
        $this->pdf->text($this->pdf->fitText($peakText, $width - 28, 7.4), $x + 14, $top + 73 + $noteHeight + 4, 7.4, self::TEXT);

        $this->y += $height + 16;
    }

    private function renderDiagnostics(): void
    {
        $diagnostics = $this->report['diagnostics'];
        if ($diagnostics === []) {
            return;
        }

        $gap = 13.0;
        $width = ($this->contentWidth() - $gap) / 2;
        $height = 118.0;
        $x = self::MARGIN;

        $this->ensureSpace(16 + $height + 6, 'Diagnóstico del negocio');
        $this->pdf->text('Diagnóstico del negocio', $x, $this->y, 11, self::TEXT, true);
        $this->y += 18;

        foreach (array_chunk($diagnostics, 2) as $rowIndex => $pair) {
            $this->ensureSpace($height + 10, 'Diagnóstico del negocio (continuación)');

            foreach ($pair as $column => $item) {
                $cardX = $x + ($column * ($width + $gap));
                [$levelColor, $levelLabel] = $this->levelMeta($item['level']);

                $this->panel($cardX, $this->y, $width, $height);
                $this->pdf->rect($cardX, $this->y, 3.5, $height, $levelColor);
                $this->pdf->circle($cardX + 18, $this->y + 17, 3.3, $levelColor);
                $this->pdf->text($this->pdf->fitText($item['label'], $width - 78, 8.4, true), $cardX + 27, $this->y + 11, 8.4, self::TEXT, true);
                $this->pdf->text($levelLabel, $cardX + $width - 12, $this->y + 11, 7.6, $levelColor, true, 'right');

                $detailLines = array_slice($this->pdf->wrapLines($item['detail'], $width - 28, 8.0), 0, 3);
                foreach ($detailLines as $lineIndex => $line) {
                    $this->pdf->text($line, $cardX + 14, $this->y + 31 + ($lineIndex * 10.5), 8.0, self::TEXT);
                }

                $contextTop = $this->y + 31 + (count($detailLines) * 10.5) + 5;
                $contextLines = array_slice($this->pdf->wrapLines($item['context'], $width - 28, 7.0), 0, 2);
                foreach ($contextLines as $lineIndex => $line) {
                    $this->pdf->text($line, $cardX + 14, $contextTop + ($lineIndex * 9.5), 7.0, self::MUTED);
                }
            }

            $this->y += $height + 12;
        }

        $this->y += 4;
    }

    private function renderRecommendations(): void
    {
        $recommendations = $this->report['recommendations'];
        if ($recommendations === []) {
            return;
        }

        $x = self::MARGIN;
        $width = $this->contentWidth();
        $textWidth = $width - 52;
        $prepared = [];

        foreach ($recommendations as $item) {
            $lines = $this->pdf->wrapLines($item, $textWidth, 8.2);
            $prepared[] = $lines;
        }

        $itemsHeight = 0.0;
        foreach ($prepared as $lines) {
            $itemsHeight += (count($lines) * 11.2) + 7.0;
        }
        $height = 42.0 + $itemsHeight + 6.0;
        $this->ensureSpace($height + 6, 'Recomendaciones accionables');

        $top = $this->y;
        $this->panel($x, $top, $width, $height);
        $this->pdf->text('Recomendaciones accionables', $x + 14, $top + 13, 9.5, self::TEXT, true);

        $cursor = $top + 36;
        foreach ($prepared as $index => $lines) {
            $this->pdf->circle($x + 24, $cursor + 5.5, 6.5, self::TEAL_2);
            $this->pdf->text((string) ($index + 1), $x + 24, $cursor + 1.6, 7.4, self::TEXT, true, 'center');

            foreach ($lines as $lineIndex => $line) {
                $this->pdf->text($line, $x + 38, $cursor + ($lineIndex * 11.2), 8.2, self::TEXT);
            }

            $cursor += (count($lines) * 11.2) + 7.0;
        }

        $this->y += $height + 10;
    }

    private function stampFooters(): void
    {
        $total = $this->pdf->pageCount();
        $generated = $this->report['generated_at'] instanceof CarbonInterface
            ? $this->report['generated_at']->format('d/m/Y H:i')
            : (string) $this->report['generated_at'];
        $left = 'Generado el '.$generated.' · '.$this->report['restaurant']['name'];
        $right = $this->pdf->getWidth() - self::MARGIN;

        for ($index = 0; $index < $total; $index++) {
            $this->pdf->usePage($index);
            $this->pdf->line(self::MARGIN, 801, $right, 801, self::LINE, 0.5);
            $this->pdf->text($this->pdf->fitText($left, 360, 7.2), self::MARGIN, 808, 7.2, self::MUTED);
            $this->pdf->text('Página '.($index + 1).' de '.$total, $right, 808, 7.2, self::MUTED, false, 'right');
        }
    }

    private function panel(float $x, float $top, float $width, float $height, ?string $fill = null): void
    {
        $this->pdf->rect($x, $top, $width, $height, $fill ?? self::PANEL, self::LINE, 0.6);
    }

    private function contentWidth(): float
    {
        return $this->pdf->getWidth() - (self::MARGIN * 2);
    }

    private function money(float $value): string
    {
        $currency = $this->report['restaurant']['currency'] ?? 'COP';
        $prefix = in_array($currency, ['COP', 'USD', 'MXN', 'ARS', 'CLP', 'PEN', 'EUR'], true) ? '$' : $currency.' ';
        $decimals = $currency === 'COP' ? 0 : 2;

        return $prefix.number_format($value, $decimals, ',', '.');
    }

    private function compactMoney(float $value): string
    {
        $currency = $this->report['restaurant']['currency'] ?? 'COP';
        $prefix = in_array($currency, ['COP', 'USD', 'MXN', 'ARS', 'CLP', 'PEN', 'EUR'], true) ? '$' : $currency.' ';

        if (abs($value) >= 1000000) {
            return $prefix.number_format($value / 1000000, 1, ',', '.').'M';
        }

        if (abs($value) >= 1000) {
            return $prefix.number_format($value / 1000, 0, ',', '.').'k';
        }

        return $prefix.number_format($value, 0, ',', '.');
    }

    private function pctText(float $pct): string
    {
        return ($pct > 0 ? '+' : '').number_format($pct, 1, ',', '.').'%';
    }

    private function levelMeta(string $level): array
    {
        return match ($level) {
            'red' => [self::DANGER, 'Alerta'],
            'amber' => [self::WARN, 'Atención'],
            default => [self::OK, 'Bien'],
        };
    }
}
