<?php

namespace App\Http\Controllers\Webhooks;

use App\Services\AI\WhatsAppAiResponder;
use App\Services\AI\WhatsAppConfirmationReminderService;
use App\Services\AI\WhatsAppConversationManager;
use App\Services\AI\WhatsAppConversationStore;
use App\Services\WhatsApp\Incoming\EvolutionApiAdapter;
use App\Services\WhatsApp\Incoming\IncomingMessage;
use App\Services\WhatsApp\Incoming\RestaurantResolver;
use App\Services\WhatsAppNotificationService;
use App\Support\PublicUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class EvolutionWebhookController
{
    public function __invoke(
        Request $request,
        string $instance,
        RestaurantResolver $resolver,
        WhatsAppAiResponder $responder,
        WhatsAppConversationManager $conversations,
        WhatsAppConversationStore $store,
        WhatsAppNotificationService $whatsapp,
        WhatsAppConfirmationReminderService $reminders,
    ): JsonResponse {
        // El webhook puede entrar desde Docker (host.docker.internal). Todos los
        // enlaces que se envían al cliente deben usar la URL pública (APP_URL).
        PublicUrl::forceAppUrl();

        $payload = $request->isJson() ? (array) $request->json()->all() : $request->all();
        $payloadInstance = $this->payloadInstance($payload);

        Log::info('Evolution webhook: evento recibido', [
            'route_instance' => $instance,
            'payload_instance' => $payloadInstance,
            'event' => $payload['event'] ?? $payload['type'] ?? null,
            'message_type' => data_get($payload, 'data.messageType'),
            'from_me' => data_get($payload, 'data.key.fromMe'),
        ]);

        $adapter = new EvolutionApiAdapter;

        if (! $adapter->supports($payload)) {
            Log::info('Evolution webhook: evento ignorado', [
                'route_instance' => $instance,
                'reason' => 'non_message_event',
            ]);

            return response()->json(['ok' => true, 'ignored' => 'non_message_event']);
        }

        $message = $adapter->normalize($payload);

        if ($message === null) {
            Log::info('Evolution webhook: evento ignorado', [
                'route_instance' => $instance,
                'reason' => 'non_text_empty_or_group',
                'message_type' => data_get($payload, 'data.messageType'),
                'remote_jid' => data_get($payload, 'data.key.remoteJid'),
                'remote_jid_alt' => data_get($payload, 'data.key.remoteJidAlt'),
            ]);

            return response()->json(['ok' => true, 'ignored' => 'non_text_or_empty']);
        }

        $fromMe = $message->fromMe || $this->payloadFromMe($payload);

        Log::info('Evolution webhook: mensaje normalizado', [
            'route_instance' => $instance,
            'payload_instance' => $payloadInstance,
            'message_instance' => $message->instance,
            'from_me' => $fromMe,
            'remote_jid' => $message->remoteJid,
            'phone' => $message->phone,
            'destination_jid' => $message->destinationJid,
            'message_type' => $message->messageType,
            'message_id' => $message->messageId,
            'text' => Str::limit($message->text, 200),
        ]);

        if ($fromMe) {
            Log::info('Evolution webhook: mensaje saliente detectado', [
                'route_instance' => $instance,
                'message_id' => $message->messageId,
                'remote_jid' => $message->remoteJid,
            ]);
        }

        $recipient = $this->recipient($message, $fromMe);

        if ($recipient === '') {
            Log::warning('Evolution webhook: no se pudo determinar el destinatario', [
                'route_instance' => $instance,
                'remote_jid' => $message->remoteJid,
                'remote_jid_alt' => data_get($payload, 'data.key.remoteJidAlt'),
                'sender_pn' => data_get($payload, 'data.key.senderPn'),
                'participant' => data_get($payload, 'data.key.participant'),
                'participant_alt' => data_get($payload, 'data.key.participantAlt'),
                'sender_lid' => data_get($payload, 'data.key.senderLid'),
                'addressed_to' => data_get($payload, 'data.key.addressedTo'),
                'destination_jid' => $message->destinationJid,
            ]);

            return response()->json(['ok' => true, 'ignored' => 'no_recipient']);
        }

        Log::info('Evolution webhook: destinatario resuelto', [
            'route_instance' => $instance,
            'recipient' => $recipient,
            'recipient_type' => $this->recipientType($recipient),
        ]);

        $candidates = array_values(array_unique(array_filter(
            [$instance, $payloadInstance, $message->instance],
            static fn ($value) => is_string($value) && trim($value) !== ''
        )));

        $restaurant = null;
        $resolvedInstance = null;

        foreach ($candidates as $candidate) {
            $restaurant = $resolver->findByInstance('evolution', $candidate);

            if ($restaurant !== null) {
                $resolvedInstance = $candidate;

                break;
            }
        }

        if ($restaurant === null) {
            Log::warning('Evolution webhook: no se encontró restaurante para la instancia', [
                'route_instance' => $instance,
                'payload_instance' => $payloadInstance,
                'candidates' => $candidates,
            ]);

            return response()->json(['ok' => false, 'error' => 'unknown_instance'], 404);
        }

        Log::info('Evolution webhook: restaurante resuelto', [
            'route_instance' => $instance,
            'resolved_instance' => $resolvedInstance,
            'restaurant_id' => $restaurant->id,
            'restaurant_provider' => $restaurant->whatsapp_provider,
        ]);

        if ($fromMe) {
            $isBotMessage = $store->isBotMessage($restaurant->id, $message->messageId);

            if ($isBotMessage) {
                Log::info('Evolution webhook: mensaje saliente del bot ignorado', [
                    'restaurant_id' => $restaurant->id,
                    'message_id' => $message->messageId,
                ]);

                return response()->json(['ok' => true, 'ignored' => 'from_me_bot']);
            }

            $takeoverRecipients = $this->takeoverRecipients($payload, $message, $recipient);

            $humanTakeoverUntil = null;

            foreach ($takeoverRecipients as $takeoverRecipient) {
                $reminders->cancel($restaurant->id, $takeoverRecipient);
                $until = $store->markHumanTakeover($restaurant->id, $takeoverRecipient);
                $humanTakeoverUntil ??= $until;
            }

            $paymentSynced = false;

            foreach ($takeoverRecipients as $takeoverRecipient) {
                if ($conversations->syncHumanPaymentConfirmation($restaurant, $takeoverRecipient, $message->text)) {
                    $paymentSynced = true;

                    break;
                }
            }

            Log::info('Evolution webhook: intervención humana detectada', [
                'restaurant_id' => $restaurant->id,
                'recipients' => $takeoverRecipients,
                'message_id' => $message->messageId,
                'human_takeover_until' => $humanTakeoverUntil,
                'payment_synced' => $paymentSynced,
            ]);

            return response()->json([
                'ok' => true,
                'ignored' => 'from_me',
                'human_takeover' => true,
                'human_takeover_until' => $humanTakeoverUntil,
                'payment_synced' => $paymentSynced,
            ]);
        }

        // Cualquier respuesta del cliente cancela el recordatorio pendiente;
        // si el nuevo turno vuelve a mostrar el resumen, se programa uno nuevo.
        $reminders->cancel($restaurant->id, $recipient);

        if ($store->inHumanTakeover($restaurant->id, $recipient)) {
            Log::info('Evolution webhook: asistente pausado por intervención humana', [
                'restaurant_id' => $restaurant->id,
                'recipient' => $recipient,
                'until' => $store->humanTakeoverUntil($restaurant->id, $recipient)?->toIso8601String(),
            ]);

            return response()->json(['ok' => true, 'ignored' => 'human_takeover_active']);
        }

        if (! $restaurant->whatsappBotEnabled()) {
            $expiredTrial = $restaurant->planSlug() === 'piloto' && $restaurant->trialExpired();
            $reason = $expiredTrial ? 'trial_expired' : 'plan_bot_disabled';

            Log::info('Evolution webhook: bot de IA no disponible para el plan o prueba', [
                'restaurant_id' => $restaurant->id,
                'plan_id' => $restaurant->plan_id,
                'reason' => $reason,
            ]);

            return response()->json([
                'ok' => true,
                'ignored' => $reason,
                'restaurant_id' => $restaurant->id,
            ]);
        }

        $reply = $responder->respond($restaurant, $message->text, $recipient, [
            'message_type' => $message->messageType,
            'message_id' => $message->messageId,
            'media' => $message->media,
            'location' => $message->location,
            'raw' => $message->raw,
            'recipient_jid' => $message->remoteJid,
            'resolved_phone' => $message->phone,
            'push_name' => $message->pushName,
        ]);

        $eventInstance = $payloadInstance ?? $message->instance;

        Log::info('Evolution webhook: respuesta preparada', [
            'restaurant_id' => $restaurant->id,
            'event_instance' => $eventInstance,
            'provider' => $reply['provider'] ?? null,
            'model' => $reply['model'] ?? null,
            'used_ai' => $reply['used_ai'],
            'elapsed_ms' => $reply['elapsed_ms'] ?? null,
            'text_length' => mb_strlen($reply['text']),
            'text_preview' => Str::limit($reply['text'], 200),
        ]);

        $send = $whatsapp->send($restaurant, $recipient, $reply['text'], [
            'event' => 'ai_whatsapp_reply',
            'restaurant_id' => $restaurant->id,
            'channel' => 'whatsapp',
            'event_instance' => $eventInstance,
            'used_ai' => $reply['used_ai'],
            'message_id' => $message->messageId,
        ]);

        $replied = (bool) ($send['success'] ?? false);

        if ($replied) {
            Log::info('Evolution webhook: respuesta enviada por WhatsApp', [
                'restaurant_id' => $restaurant->id,
                'instance' => $resolvedInstance,
                'driver' => $send['driver'] ?? null,
                'status' => $send['status'] ?? null,
                'message_id' => $send['message_id'] ?? null,
                'to' => $recipient,
            ]);

            try {
                $reminder = $reminders->scheduleIfAwaitingConfirmation($restaurant, $recipient);

                if ($reminder !== null) {
                    Log::info('Evolution webhook: recordatorio de confirmación programado', [
                        'restaurant_id' => $restaurant->id,
                        'recipient' => $recipient,
                        'remind_at' => $reminder->remind_at?->toIso8601String(),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('Evolution webhook: no se pudo programar el recordatorio de confirmación.', [
                    'restaurant_id' => $restaurant->id,
                    'recipient' => $recipient,
                    'error' => $e->getMessage(),
                ]);
            }
        } else {
            Log::error('Evolution webhook: falló el envío por WhatsApp', [
                'restaurant_id' => $restaurant->id,
                'instance' => $resolvedInstance,
                'error_code' => $send['error_code'] ?? null,
                'error' => $send['error'] ?? null,
                'attempts' => $send['attempts'] ?? [],
            ]);
        }

        return response()->json([
            'ok' => true,
            'restaurant_id' => $restaurant->id,
            'instance' => $resolvedInstance,
            'replied' => $replied,
            'used_ai' => $reply['used_ai'],
            'provider' => $reply['provider'] ?? null,
            'model' => $reply['model'] ?? null,
            'elapsed_ms' => $reply['elapsed_ms'] ?? null,
            'order_id' => $reply['order_id'] ?? null,
            'order_number' => $reply['order_number'] ?? null,
        ]);
    }

    private function recipient(IncomingMessage $message, ?bool $fromMe = null): string
    {
        $fromMe ??= $message->fromMe;

        // En mensajes salientes el remitente es el restaurante; el destinatario
        // real es la conversación (remoteJid), no senderPn.
        if ($fromMe) {
            $jid = strtolower(trim((string) $message->remoteJid));

            if ($this->isSendableJid($jid)) {
                if (str_ends_with($jid, '@s.whatsapp.net') || str_ends_with($jid, '@c.us')) {
                    $digits = preg_replace('/\D+/', '', preg_replace('/@.*/', '', $jid) ?? '') ?? '';

                    if ($digits !== '') {
                        return $digits;
                    }
                }

                return $jid;
            }

            $digits = preg_replace('/\D+/', '', preg_replace('/@.*/', '', $jid) ?? '') ?? '';

            return $digits !== '' ? $digits : '';
        }

        $phone = preg_replace('/\D+/', '', $message->phone) ?? '';

        if ($phone !== '') {
            return $phone;
        }

        $jid = strtolower(trim((string) ($message->destinationJid ?? $message->remoteJid ?? '')));

        return $this->isSendableJid($jid) ? $jid : '';
    }

    private function takeoverRecipients(array $payload, IncomingMessage $message, string $primary): array
    {
        $candidates = [
            $primary,
            $message->remoteJid,
            $message->destinationJid,
            $message->phone,
            data_get($payload, 'data.key.remoteJid'),
            data_get($payload, 'data.key.remoteJidAlt'),
            data_get($payload, 'data.key.senderPn'),
            data_get($payload, 'data.key.participant'),
            data_get($payload, 'data.key.participantAlt'),
            data_get($payload, 'data.key.senderLid'),
            data_get($payload, 'data.key.addressedTo'),
            data_get($payload, 'key.remoteJid'),
            data_get($payload, 'key.remoteJidAlt'),
            data_get($payload, 'key.senderPn'),
            data_get($payload, 'key.participant'),
            data_get($payload, 'key.participantAlt'),
            data_get($payload, 'key.senderLid'),
            data_get($payload, 'key.addressedTo'),
        ];

        $recipients = [];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            $candidate = strtolower(trim($candidate));
            $candidate = preg_replace('/:\d+@/', '@', $candidate) ?? $candidate;

            if (str_contains($candidate, '@')) {
                if (! preg_match('/^\d+@(?:lid|s\.whatsapp\.net|c\.us)$/', $candidate)) {
                    continue;
                }

                $recipients[] = $candidate;

                $digits = preg_replace('/\D+/', '', preg_replace('/@.*/', '', $candidate) ?? '') ?? '';

                if ($digits !== '') {
                    $this->appendPhoneRecipients($recipients, $digits);
                }

                continue;
            }

            $digits = preg_replace('/\D+/', '', $candidate) ?? '';

            if ($digits !== '') {
                $this->appendPhoneRecipients($recipients, $digits);
            }
        }

        return array_values(array_unique(array_filter($recipients)));
    }

    private function appendPhoneRecipients(array &$recipients, string $digits): void
    {
        if ($digits === '') {
            return;
        }

        $recipients[] = $digits;

        if (strlen($digits) > 10) {
            $recipients[] = substr($digits, -10);
        }
    }

    private function isSendableJid(string $jid): bool
    {
        return (bool) preg_match('/^\d+@(?:lid|s\.whatsapp\.net|c\.us)$/', $jid);
    }

    private function recipientType(string $recipient): string
    {
        $recipient = strtolower(trim($recipient));

        if (str_ends_with($recipient, '@lid')) {
            return 'lid';
        }

        return str_contains($recipient, '@') ? 'jid' : 'phone';
    }

    private function payloadFromMe(array $payload): bool
    {
        foreach ([
            data_get($payload, 'data.key.fromMe'),
            data_get($payload, 'data.key.from_me'),
            data_get($payload, 'key.fromMe'),
            data_get($payload, 'key.from_me'),
            data_get($payload, 'data.fromMe'),
            data_get($payload, 'data.from_me'),
            $payload['fromMe'] ?? null,
            $payload['from_me'] ?? null,
        ] as $candidate) {
            if ($this->truthy($candidate)) {
                return true;
            }
        }

        return false;
    }

    private function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on', 'si', 'sí'], true);
        }

        return false;
    }

    private function payloadInstance(array $payload): ?string
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        foreach ([
            $payload['instance'] ?? null,
            $payload['instanceName'] ?? null,
            $payload['instance_name'] ?? null,
            $data['instance'] ?? null,
            $data['instanceName'] ?? null,
            $data['instance_name'] ?? null,
        ] as $candidate) {
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                return trim((string) $candidate);
            }
        }

        return null;
    }
}
