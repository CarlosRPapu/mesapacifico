<?php

namespace App\Http\Controllers\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Services\PushNotificationService;
use Illuminate\Http\Request;

class PushController extends Controller
{
    public function __construct(private PushNotificationService $push) {}

    public function publicKey()
    {
        $configured = $this->push->isConfigured();

        return response()->json([
            'configured' => $configured,
            'publicKey' => $configured ? config('webpush.vapid.public_key') : null,
        ]);
    }

    public function status(Request $request)
    {
        return response()->json([
            'ok' => true,
            'status' => $this->push->statusFor($request->user()),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'url:https', 'max:1024'],
            'keys.p256dh' => ['required', 'string', 'max:512'],
            'keys.auth' => ['required', 'string', 'max:512'],
            'contentEncoding' => ['nullable', 'string', 'in:aes128gcm,aesgcm'],
        ]);

        $user = $request->user();

        $subscription = $user->updatePushSubscription(
            $data['endpoint'],
            $data['keys']['p256dh'],
            $data['keys']['auth'],
            $data['contentEncoding'] ?? null,
        );

        $subscription->forceFill([
            'user_id' => $user->id,
            'role' => $user->role,
            'tenant_id' => $user->business_id,
            'last_error' => null,
        ])->save();

        return response()->json([
            'ok' => true,
            'subscription' => $this->subscriptionPayload($subscription->fresh()),
            'status' => $this->push->statusFor($user),
        ]);
    }

    public function destroy(Request $request)
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:1024'],
        ]);

        $request->user()->deletePushSubscription($data['endpoint']);

        return response()->json([
            'ok' => true,
            'status' => $this->push->statusFor($request->user()),
        ]);
    }

    public function test(Request $request)
    {
        $user = $request->user();

        if (! $user->canSendPushTest()) {
            return response()->json([
                'ok' => false,
                'message' => 'No tienes permiso para enviar notificaciones de prueba.',
                'errors' => ['No tienes permiso para enviar notificaciones de prueba.'],
            ], 403);
        }

        if (! $this->push->isConfigured()) {
            return response()->json([
                'ok' => false,
                'message' => 'Las notificaciones push no están configuradas.',
                'errors' => ['Las notificaciones push no están configuradas.'],
                'status' => $this->push->statusFor($user),
            ], 422);
        }

        if (! $user->pushSubscriptions()->exists()) {
            return response()->json([
                'ok' => false,
                'message' => 'Activa los avisos en este dispositivo antes de enviar una prueba.',
                'errors' => ['Activa los avisos en este dispositivo antes de enviar una prueba.'],
                'status' => $this->push->statusFor($user),
            ], 422);
        }

        $result = $this->push->sendTest($user);
        $ok = $result['sent'] > 0 && $result['failed'] === 0 && ! $result['exception'];

        return response()->json([
            'ok' => $ok,
            'sent' => $result['sent'],
            'failed' => $result['failed'],
            'errors' => $result['errors'],
            'message' => $ok
                ? 'Notificación de prueba enviada.'
                : ($result['errors'][0] ?? 'No se pudo enviar la notificación de prueba.'),
            'status' => $this->push->statusFor($user),
        ], $ok ? 200 : 502);
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriptionPayload(?PushSubscription $subscription): array
    {
        if (! $subscription instanceof PushSubscription) {
            return [];
        }

        return [
            'id' => $subscription->id,
            'endpoint' => $subscription->endpoint,
            'role' => $subscription->role,
            'tenant_id' => $subscription->tenant_id,
            'created_at' => $subscription->created_at?->toIso8601String(),
            'last_success_at' => $subscription->last_success_at?->toIso8601String(),
            'last_failure_at' => $subscription->last_failure_at?->toIso8601String(),
            'last_error' => $subscription->last_error,
        ];
    }
}
