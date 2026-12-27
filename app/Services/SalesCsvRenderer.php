<?php

namespace App\Services;

use Carbon\CarbonInterface;

class SalesCsvRenderer
{
    public function render(array $report): string
    {
        $handle = fopen('php://temp', 'r+');

        $this->row($handle, ['Reporte de ventas', $report['restaurant']['name']]);
        $this->row($handle, ['Rango', $report['range_label']]);
        $this->row($handle, ['Desde', $report['from']->format('Y-m-d H:i')]);
        $this->row($handle, ['Hasta', $report['to']->format('Y-m-d H:i')]);
        $this->row($handle, ['Zona horaria', $report['restaurant']['timezone']]);
        $this->row($handle, ['Generado', $this->date($report['generated_at'])]);
        $this->row($handle, ['Canal', $report['filters']['channel_label']]);
        $this->row($handle, ['Medio de pago', $report['filters']['payment_label']]);
        $this->row($handle, ['Días', (string) $report['days']]);
        $this->blank($handle);

        $this->row($handle, ['Resumen']);
        $this->row($handle, ['Métrica', 'Valor']);
        $this->row($handle, ['Ventas netas', $this->money($report['sales'])]);
        $this->row($handle, ['Pedidos completados', (string) $report['completed_count']]);
        $this->row($handle, ['Pedidos cancelados', (string) $report['cancelled_count']]);
        $this->row($handle, ['Total cancelado', $this->money($report['cancelled_total'])]);
        $this->row($handle, ['Pedidos pendientes', (string) $report['pending_count']]);
        $this->row($handle, ['Total pendiente', $this->money($report['pending_total'])]);
        $this->row($handle, ['Ticket promedio', $this->money($report['avg'])]);
        $this->row($handle, ['Subtotal', $this->money($report['subtotal'])]);
        $this->row($handle, ['Descuentos', $this->money($report['discount_total'])]);
        $this->row($handle, ['Domicilios', $this->money($report['delivery_total'])]);
        $this->row($handle, ['Variación ventas vs. periodo anterior (%)', $this->percent($report['sales_pct'])]);
        $this->row($handle, ['Variación ticket vs. periodo anterior (%)', $this->percent($report['avg_pct'])]);
        $this->row($handle, ['Venta periodo anterior', $this->money($report['previous']['sales'])]);
        $this->row($handle, ['Pedidos periodo anterior', (string) $report['previous']['count']]);
        $this->blank($handle);

        $this->row($handle, ['Cuadre de caja y medios']);
        $this->row($handle, ['Grupo', 'Pagos', 'Total']);
        $this->row($handle, ['Efectivo', (string) $report['cash']['cash_count'], $this->money($report['cash']['cash_total'])]);
        $this->row($handle, ['Medios digitales', (string) $report['cash']['digital_count'], $this->money($report['cash']['digital_total'])]);
        $this->row($handle, ['Otros / sin método', (string) $report['cash']['other_count'], $this->money($report['cash']['other_total'])]);
        $this->blank($handle);

        $this->row($handle, ['Medios de pago']);
        $this->row($handle, ['Método', 'Grupo', 'Pagos', 'Total', 'Participación (%)']);
        foreach ($report['payment_breakdown'] as $method) {
            $this->row($handle, [
                $this->text($method['label']),
                $method['group'] === 'cash' ? 'Efectivo' : ($method['group'] === 'digital' ? 'Digital' : 'Otros'),
                (string) $method['count'],
                $this->money($method['total']),
                $this->percent($method['pct']),
            ]);
        }
        $this->blank($handle);

        $this->row($handle, ['Ventas por día']);
        $this->row($handle, ['Fecha', 'Pedidos', 'Total']);
        foreach ($report['daily'] as $day) {
            $this->row($handle, [$this->text($day['label']), (string) $day['orders'], $this->money($day['total'])]);
        }
        $this->blank($handle);

        $this->row($handle, ['Franjas pico']);
        $this->row($handle, ['Franja', 'Pedidos', 'Participación (%)']);
        foreach ($report['peak_slots'] as $slot) {
            $this->row($handle, [$this->text($slot['label']), (string) $slot['count'], $this->percent($slot['pct'])]);
        }
        $this->blank($handle);

        $this->row($handle, ['Canales de venta']);
        $this->row($handle, ['Canal', 'Pedidos', 'Total', 'Participación (%)']);
        foreach ($report['channels'] as $channel) {
            $this->row($handle, [
                $this->text($channel['label']),
                (string) $channel['count'],
                $this->money($channel['total']),
                $this->percent($channel['pct']),
            ]);
        }
        $this->blank($handle);

        $this->row($handle, ['Productos más vendidos']);
        $this->row($handle, ['Producto', 'Unidades', 'Ingresos', 'Participación (%)']);
        foreach ($report['top_products'] as $product) {
            $this->row($handle, [
                $this->text($product->name),
                (string) $product->qty,
                $this->money($product->revenue),
                $this->percent($product->pct),
            ]);
        }
        $this->blank($handle);

        $this->row($handle, ['Rotación de carta']);
        $this->row($handle, ['Platos agotados', (string) $report['rotation']['sold_out_count']]);
        $this->row($handle, ['Platos sin ventas', (string) $report['rotation']['low_rotation_count']]);
        $this->row($handle, ['Baja rotación (%)', $this->percent($report['rotation']['low_rotation_rate'])]);
        if ($report['rotation']['sold_out'] !== []) {
            $this->row($handle, ['Agotados', $this->text(implode(', ', $report['rotation']['sold_out']))]);
        }
        if ($report['rotation']['low_rotation'] !== []) {
            $this->row($handle, ['Sin ventas', $this->text(implode(', ', $report['rotation']['low_rotation']))]);
        }
        $this->blank($handle);

        $projection = $report['projection'];
        $this->row($handle, ['Proyección de cierre']);
        $this->row($handle, ['Indicador', 'Valor']);
        $this->row($handle, ['Periodo proyectado', $this->text($projection['label'])]);
        $this->row($handle, ['Cierre estimado', $this->money($projection['projected'])]);
        $this->row($handle, ['Promedio diario', $this->money($projection['daily_avg'])]);
        $this->row($handle, ['Días transcurridos', (string) $projection['elapsed_days']]);
        $this->row($handle, ['Días del periodo', (string) $projection['period_days']]);
        $this->row($handle, ['Días con ventas en últimos 30 días', (string) $projection['active_days']]);
        $this->row($handle, ['Confianza', $this->text($projection['badge'])]);
        $this->row($handle, ['Nota', $this->text($projection['note'])]);
        $this->row($handle, ['Días pico', $this->text(collect($projection['peak_days'])->map(fn (array $row) => $row['label'].' ('.$this->money($row['avg']).')')->implode(' · '))]);
        $this->row($handle, ['Franjas pico', $this->text(implode(' · ', $projection['peak_slots']))]);
        $this->blank($handle);

        $this->row($handle, ['Diagnóstico del negocio']);
        $this->row($handle, ['Indicador', 'Nivel', 'Valor', 'Detalle', 'Contexto']);
        foreach ($report['diagnostics'] as $diagnostic) {
            $this->row($handle, [
                $this->text($diagnostic['label']),
                $this->levelLabel($diagnostic['level']),
                $this->percent($diagnostic['value']),
                $this->text($diagnostic['detail']),
                $this->text($diagnostic['context']),
            ]);
        }
        $this->blank($handle);

        $this->row($handle, ['Recomendaciones accionables']);
        $this->row($handle, ['#', 'Recomendación']);
        foreach ($report['recommendations'] as $index => $recommendation) {
            $this->row($handle, [(string) ($index + 1), $this->text($recommendation)]);
        }
        $this->blank($handle);

        $this->row($handle, ['Detalle de pedidos']);
        $this->row($handle, ['Código', 'Fecha y hora', 'Canal', 'Medio de pago', 'Estado', 'Subtotal', 'Domicilio', 'Descuento', 'Total']);
        foreach ($report['orders_detail'] as $order) {
            $this->row($handle, [
                $this->text($order['code']),
                $this->date($order['datetime']),
                $this->text($order['channel_label']),
                $this->text($order['payment_label']),
                $this->text($order['status_label']),
                $this->money($order['subtotal']),
                $this->money($order['delivery_fee']),
                $this->money($order['discount_total']),
                $this->money($order['total']),
            ]);
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        $content = $content === false ? '' : $content;
        $content = preg_replace('/\r\n|\n/', "\r\n", $content) ?? $content;

        return "\xEF\xBB\xBF".$content;
    }

    private function row($handle, array $cells): void
    {
        fputcsv($handle, $cells, ';', '"', '');
    }

    private function blank($handle): void
    {
        fwrite($handle, "\n");
    }

    private function text(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    private function money(float|int $value): string
    {
        return number_format((float) $value, 2, ',', '.');
    }

    private function percent(float|int $value): string
    {
        return number_format((float) $value, 1, ',', '.').'%';
    }

    private function date(CarbonInterface|string|null $value): string
    {
        if ($value instanceof CarbonInterface) {
            return $value->format('Y-m-d H:i');
        }

        return (string) $value;
    }

    private function levelLabel(string $level): string
    {
        return match ($level) {
            'red' => 'Alerta',
            'amber' => 'Atención',
            default => 'Bien',
        };
    }
}
