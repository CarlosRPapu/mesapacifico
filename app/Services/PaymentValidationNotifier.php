<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Restaurant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Avisa por WhatsApp a los números encargados de validar pagos de cada
 * restaurante cuando se crea un pedido con pago pendiente de validación.
 */
class PaymentValidationNotifier
{
    private const KNOWN_METHODS = [
        'transferencia', 'efectivo', 'tarjeta', 'billetera', 'nequi', 'daviplata',
        'bancolombia', 'consignacion', 'consignación',
    ];

    public function __construct(private WhatsAppNotificationService $whatsapp) {}

    public function register(): void
    {
        Order::created(function (Order $order): void {
            if (! $this->enabled()) {
                return;
            }

            if ((string) $order->payment_status !== 'pending') {
                return;
            }

            $this->runAfterCommit(function () use ($order): void {
                try {
                    $this->notify($order);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        });
    }

    /**
     * @return array{sent:int, validators:int, results:array<int, array>}
     */
    public function notify(Order $order): array
    {
        $restaurant = $order->restaurant ?? Restaurant::query()->find($order->restaurant_id);

        if (! $restaurant instanceof Restaurant) {
            return ['sent' => 0, 'validators' => 0, 'results' => []];
        }

        if (! $restaurant->paymentProofAlertsEnabled()) {
            Log::info('PaymentValidationNotifier: alertas de comprobantes no incluidas en el plan o prueba vencida.', [
                'restaurant_id' => $restaurant->id,
                'order_id' => $order->id,
                'plan' => $restaurant->planSlug(),
            ]);

            return ['sent' => 0, 'validators' => 0, 'results' => []];
        }

        $validators = $restaurant->paymentValidators()->where('active', true)->get();

        if ($validators->isEmpty()) {
            return ['sent' => 0, 'validators' => 0, 'results' => []];
        }

        $message = $this->message($order);
        $results = [];
        $sent = 0;

        foreach ($validators as $validator) {
            try {
                $result = $this->whatsapp->send($restaurant, $validator->phone, $message, [
                    'event' => 'payment_validation_required',
                    'restaurant_id' => $restaurant->id,
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'payment_status' => $order->payment_status,
                    'source' => $order->source,
                    'total' => (float) $order->total,
                ]);

                if ((bool) ($result['success'] ?? false)) {
                    $sent++;
                }

                $results[] = ['validator_id' => $validator->id, 'phone' => $validator->phone, 'success' => (bool) ($result['success'] ?? false)];
            } catch (\Throwable $e) {
                report($e);

                Log::warning('PaymentValidationNotifier: no se pudo avisar al número encargado.', [
                    'restaurant_id' => $restaurant->id,
                    'order_id' => $order->id,
                    'validator_id' => $validator->id,
                    'error' => $e->getMessage(),
                ]);

                $results[] = ['validator_id' => $validator->id, 'phone' => $validator->phone, 'success' => false];
            }
        }

        Log::info('PaymentValidationNotifier: alertas de validación de pago procesadas.', [
            'restaurant_id' => $restaurant->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'validators' => $validators->count(),
            'sent' => $sent,
        ]);

        return ['sent' => $sent, 'validators' => $validators->count(), 'results' => $results];
    }

    private function message(Order $order): string
    {
        $code = trim((string) ($order->order_number ?? ''));
        $code = $code !== '' ? $code : '#'.$order->getKey();
        $channel = $this->channelLabel($order);
        $total = number_format((float) $order->total, 2, ',', '.');
        $method = $this->paymentMethod($order);
        $url = url('app/operacion/pedidos/'.$order->id);

        return implode("\n", [
            'Nuevo pedido pendiente de validación de pago',
            'Código: '.$code,
            'Canal: '.$channel,
            'Total: $'.$total,
            'Método de pago: '.$method,
            'Validá el pago y avanzá el pedido: '.$url,
        ]);
    }

    private function channelLabel(Order $order): string
    {
        return strtolower(trim((string) $order->source)) === 'whatsapp' ? 'WhatsApp' : 'Web';
    }

    private function paymentMethod(Order $order): string
    {
        $notes = (string) ($order->notes ?? '');
        $normalized = strtolower($notes);

        if (preg_match('/\bpago\s*:\s*([^\n\.]+)/iu', $notes, $matches) === 1) {
            $segment = strtolower(trim($matches[1]));

            foreach (self::KNOWN_METHODS as $method) {
                if (str_contains($segment, $method)) {
                    return $method;
                }
            }

            if ($segment !== '') {
                return mb_substr($segment, 0, 40);
            }
        }

        foreach (self::KNOWN_METHODS as $method) {
            if (str_contains($normalized, $method)) {
                return $method;
            }
        }

        return 'No especificado';
    }

    private function enabled(): bool
    {
        return (bool) config('services.whatsapp.payment_alerts', true);
    }

    private function runAfterCommit(callable $callback): void
    {
        if (app()->runningUnitTests() || DB::transactionLevel() === 0) {
            $callback();

            return;
        }

        DB::afterCommit($callback);
    }
}
