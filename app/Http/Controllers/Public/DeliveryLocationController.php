<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Restaurant;
use App\Services\AI\RestaurantAiContextBuilder;
use App\Services\AI\WhatsAppConversationManager;
use App\Services\AI\WhatsAppConversationStore;
use App\Services\WhatsAppNotificationService;
use App\Support\PublicUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Mini mapa público para confirmar la ubicación exacta de un domicilio.
 *
 * Se comparte por WhatsApp mediante una URL firmada que identifica el
 * restaurante y la conversación. Al confirmar el pin se guardan
 * delivery_latitude y delivery_longitude en el borrador o, si el pedido ya
 * fue creado, directamente en el pedido.
 */
class DeliveryLocationController extends Controller
{
    /**
     * Enlace corto "/u/{code}": resuelve el código firmado y muestra el mini
     * mapa sin exponer la URL firmada larga en el chat.
     */
    public function shortShow(Request $request, string $code, WhatsAppConversationStore $store)
    {
        $resolved = PublicUrl::parseLocationShortCode($code);

        abort_if($resolved === null, 404);

        $restaurant = Restaurant::query()->findOrFail($resolved['restaurant_id']);

        $request->query->set('recipient', $resolved['recipient']);

        return $this->show($request, $restaurant, $store);
    }

    /**
     * Envío del pin desde el enlace corto.
     */
    public function shortStore(
        Request $request,
        string $code,
        WhatsAppConversationStore $store,
        WhatsAppConversationManager $conversations,
        RestaurantAiContextBuilder $contextBuilder,
        WhatsAppNotificationService $whatsapp,
    ) {
        $resolved = PublicUrl::parseLocationShortCode($code);

        abort_if($resolved === null, 404);

        $restaurant = Restaurant::query()->findOrFail($resolved['restaurant_id']);

        $request->query->set('recipient', $resolved['recipient']);

        return $this->store($request, $restaurant, $store, $conversations, $contextBuilder, $whatsapp);
    }

    public function show(Request $request, Restaurant $restaurant, WhatsAppConversationStore $store)
    {
        $recipient = trim((string) $request->query('recipient', ''));
        $draft = $recipient !== ''
            ? $store->get($restaurant->id, $recipient)['draft']
            : [];

        $latitude = $draft['delivery_latitude'] ?? $restaurant->latitude;
        $longitude = $draft['delivery_longitude'] ?? $restaurant->longitude;

        return view('public.delivery_location', [
            'restaurant' => $restaurant,
            'recipient' => $recipient,
            'storeUrl' => $request->fullUrl(),
            'defaultLat' => is_numeric($latitude) ? (float) $latitude : null,
            'defaultLng' => is_numeric($longitude) ? (float) $longitude : null,
            'hasConfirmed' => is_numeric($draft['delivery_latitude'] ?? null)
                && is_numeric($draft['delivery_longitude'] ?? null),
            'reference' => (string) ($draft['delivery_reference'] ?? ''),
            'saved' => (bool) session('location_saved', false),
        ]);
    }

    public function store(
        Request $request,
        Restaurant $restaurant,
        WhatsAppConversationStore $store,
        WhatsAppConversationManager $conversations,
        RestaurantAiContextBuilder $contextBuilder,
        WhatsAppNotificationService $whatsapp,
    ) {
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'reference' => ['nullable', 'string', 'max:500'],
        ], [
            'latitude.required' => 'Marca tu ubicación en el mapa antes de confirmar.',
            'latitude.numeric' => 'La ubicación del mapa no es válida. Vuelve a colocar el pin.',
            'latitude.between' => 'La latitud de entrega debe estar entre -90 y 90.',
            'longitude.required' => 'Marca tu ubicación en el mapa antes de confirmar.',
            'longitude.numeric' => 'La ubicación del mapa no es válida. Vuelve a colocar el pin.',
            'longitude.between' => 'La longitud de entrega debe estar entre -180 y 180.',
            'reference.max' => 'La referencia es demasiado larga. Máximo 500 caracteres.',
        ], [
            'latitude' => 'latitud de entrega',
            'longitude' => 'longitud de entrega',
            'reference' => 'referencia',
        ]);

        $recipient = trim((string) $request->query('recipient', ''));

        if ($recipient === '') {
            throw ValidationException::withMessages([
                'recipient' => 'El enlace de ubicación no es válido. Vuelve a abrirlo desde WhatsApp.',
            ]);
        }

        $latitude = (float) $data['latitude'];
        $longitude = (float) $data['longitude'];
        $reference = trim((string) ($data['reference'] ?? ''));

        $state = $store->get($restaurant->id, $recipient);
        $draft = $state['draft'];
        $draft['delivery_latitude'] = $latitude;
        $draft['delivery_longitude'] = $longitude;

        if ($reference !== '') {
            $draft['delivery_reference'] = $reference;
        }

        $state['draft'] = $draft;
        $store->put($restaurant->id, $recipient, $state);

        $order = $this->updateExistingOrder($restaurant, $draft, $latitude, $longitude, $reference);

        $this->advanceAfterLocation(
            $restaurant,
            $recipient,
            $store,
            $conversations,
            $contextBuilder,
            $whatsapp,
        );

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'order_id' => $order?->id,
            ]);
        }

        return redirect()
            ->to($request->fullUrl())
            ->with('location_saved', true);
    }

    /**
     * Al guardar la ubicación desde el enlace, avanza el flujo de WhatsApp
     * enviando el siguiente mensaje (por ejemplo, pide el nombre si falta) sin
     * volver a pedir dirección.
     */
    private function advanceAfterLocation(
        Restaurant $restaurant,
        string $recipient,
        WhatsAppConversationStore $store,
        WhatsAppConversationManager $conversations,
        RestaurantAiContextBuilder $contextBuilder,
        WhatsAppNotificationService $whatsapp,
    ): void {
        try {
            if (! $restaurant->whatsappBotEnabled()) {
                return;
            }

            if ($store->inHumanTakeover($restaurant->id, $recipient)) {
                return;
            }

            $prompt = $conversations->promptAfterLocationSaved(
                $restaurant,
                $recipient,
                $contextBuilder->build($restaurant),
            );

            if (! is_string($prompt) || trim($prompt) === '') {
                return;
            }

            $whatsapp->send($restaurant, $recipient, $prompt, [
                'event' => 'whatsapp_location_saved',
                'restaurant_id' => $restaurant->id,
                'channel' => 'whatsapp',
                'source' => 'location_link',
            ]);
        } catch (\Throwable $e) {
            Log::warning('DeliveryLocationController: no se pudo avanzar el flujo tras guardar la ubicación.', [
                'restaurant_id' => $restaurant->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function updateExistingOrder(
        Restaurant $restaurant,
        array $draft,
        float $latitude,
        float $longitude,
        string $reference,
    ): ?Order {
        $orderId = $draft['last_order']['id'] ?? null;

        if (! is_numeric($orderId)) {
            return null;
        }

        $order = Order::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('order_type', 'delivery')
            ->find((int) $orderId);

        if (! $order instanceof Order) {
            return null;
        }

        $order->update([
            'delivery_latitude' => $latitude,
            'delivery_longitude' => $longitude,
            'delivery_reference' => $reference !== '' ? $reference : $order->delivery_reference,
        ]);

        return $order;
    }
}
