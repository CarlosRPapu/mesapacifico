<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Restaurant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Punto único para guardar y asociar comprobantes de pago.
 *
 * Tanto el checkout web (OrderFlowController) como el flujo de WhatsApp
 * (WhatsAppConversationManager) usan este servicio para que el comprobante
 * quede en el mismo disco y en el mismo estado de validación del pedido.
 */
class PaymentProofService
{
    /** Disco privado: el comprobante se sirve siempre por el panel autenticado. */
    public const DISK = 'local';

    /** Estado de validación en el que queda el pedido al recibir un comprobante. */
    public const STATUS_PENDING = 'pending';

    /**
     * Guarda un archivo subido desde el checkout web.
     *
     * @return array{path: string, name: string, source: string}
     */
    public function storeUploadedFile(Restaurant $restaurant, UploadedFile $file): array
    {
        $path = $file->store('payment-proofs/'.$restaurant->id, self::DISK);

        if (! is_string($path) || $path === '') {
            throw new \RuntimeException('No se pudo guardar el comprobante de pago.');
        }

        return [
            'path' => $path,
            'name' => $file->getClientOriginalName(),
            'source' => 'web',
        ];
    }

    /**
     * Guarda un binario recibido por WhatsApp.
     *
     * @return array{path: string, name: string, source: string}
     */
    public function storeBinary(Restaurant $restaurant, string $binary, string $extension, ?string $name = null, string $source = 'whatsapp'): array
    {
        $extension = preg_replace('/[^a-z0-9]+/i', '', $extension) ?: 'jpg';
        $path = 'payment-proofs/'.$restaurant->id.'/'.Str::uuid().'.'.$extension;

        if (! Storage::disk(self::DISK)->put($path, $binary)) {
            throw new \RuntimeException('No se pudo guardar el comprobante de pago.');
        }

        return [
            'path' => $path,
            'name' => $name !== null && trim($name) !== '' ? $name : 'Comprobante de pago',
            'source' => $source,
        ];
    }

    /**
     * Asocia el comprobante a un pedido y lo deja pendiente de validación.
     * Si el pedido ya estaba pagado o reembolsado no se modifica.
     */
    public function attach(Order $order, ?string $path, ?string $name, string $source = 'web', ?string $note = null): Order
    {
        if (in_array((string) $order->payment_status, ['paid', 'refunded'], true)) {
            return $order;
        }

        $restaurant = $order->restaurant ?? Restaurant::query()->find($order->restaurant_id);

        if ($restaurant instanceof Restaurant && ! $restaurant->paymentProofAlertsEnabled()) {
            return $order;
        }

        $updates = ['payment_status' => self::STATUS_PENDING];

        $path = trim((string) $path);

        if ($path !== '') {
            $updates['payment_proof_path'] = $path;
            $updates['payment_proof_name'] = $name !== null && trim($name) !== '' ? $name : null;
        }

        $order->update($updates);

        $order->histories()->create([
            'user_id' => null,
            'status' => $order->status,
            'note' => $note ?? $this->historyNote($source),
        ]);

        return $order;
    }

    public function historyNote(string $source): string
    {
        $channel = strtolower(trim($source)) === 'whatsapp'
            ? 'por WhatsApp'
            : 'desde la web';

        return 'Comprobante recibido '.$channel.'. Queda pendiente de validación.';
    }

    /**
     * Elimina un comprobante que nunca llegó a asociarse a un pedido, por
     * ejemplo cuando un reintento con la misma clave de idempotencia devuelve
     * el pedido ya creado y el archivo subido queda huérfano.
     */
    public function delete(?string $path): void
    {
        $path = trim((string) $path);

        if ($path !== '') {
            Storage::disk(self::DISK)->delete($path);
        }
    }
}
