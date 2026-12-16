<?php

namespace App\Http\Controllers\Webhook;

use App\Models\Restaurant;
use App\Services\WhatsApp\Incoming\IncomingWhatsAppService;
use App\Services\WhatsApp\Incoming\RestaurantResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WhatsAppWebhookController
{
    public function __invoke(Request $request, string $provider, string $restaurant, IncomingWhatsAppService $incoming, RestaurantResolver $resolver): JsonResponse
    {
        $provider = $this->normalizeProvider($provider);
        $restaurantModel = $resolver->resolveById($restaurant);

        return $this->process($request, $provider, $restaurantModel, $incoming);
    }

    public function byInstance(Request $request, string $provider, string $instance, IncomingWhatsAppService $incoming, RestaurantResolver $resolver): JsonResponse
    {
        $provider = $this->normalizeProvider($provider);
        $restaurantModel = $resolver->resolveByInstance($provider, $instance);

        return $this->process($request, $provider, $restaurantModel, $incoming);
    }

    private function process(Request $request, string $provider, Restaurant $restaurant, IncomingWhatsAppService $incoming): JsonResponse
    {
        $payload = $request->isJson() ? (array) $request->json()->all() : $request->all();

        $result = $incoming->handle($provider, $restaurant, $payload);

        return response()->json($result, 200);
    }

    private function normalizeProvider(string $provider): string
    {
        abort_unless(preg_match('/^[a-zA-Z0-9_-]+$/', $provider) === 1, 404);

        return strtolower(trim($provider));
    }
}
