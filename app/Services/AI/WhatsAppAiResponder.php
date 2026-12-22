<?php

namespace App\Services\AI;

use App\Models\Order;
use App\Models\Restaurant;
use App\Services\WhatsAppNotificationService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WhatsAppAiResponder
{
    /**
     * Frases que solo deben existir en el prompt interno. Si aparecen en la
     * respuesta enviada al cliente se descarta el texto generado.
     */
    private const INTERNAL_INSTRUCTION_MARKERS = [
        'pide al cliente',
        'pide en un solo mensaje',
        'no inventes',
        'presenta el resumen',
        'pide confirmacion',
        'confirma al cliente',
        'informa al cliente',
        'siguiente paso',
        'reglas estrictas',
        'no reveles',
        'no pidas datos',
        'ofrece retiro',
        'pide la direccion',
        'pide el nombre',
        'pide un telefono',
        'pregunta si el pedido',
        'pregunta la zona',
        'pregunta el metodo',
        'responde unicamente',
    ];

    public function __construct(
        private RestaurantAiContextBuilder $contextBuilder,
        private WhatsAppConversationManager $conversation,
        private ?WhatsAppNotificationService $notifications = null,
    ) {}

    /**
     * @return array{text: string, used_ai: bool, provider: string, model: string, elapsed_ms: int, order_id: ?int, order_number: ?string}
     */
    public function respond(Restaurant $restaurant, string $message, ?string $recipient = null, array $incoming = []): array
    {
        $recipientKey = $recipient !== null && trim($recipient) !== '' ? trim($recipient) : 'unknown';
        $shouldDisclose = $restaurant->whatsappBotEnabled()
            && ! $this->conversation->hasAssistantReply($restaurant->getKey(), $recipientKey);

        $response = $this->respondInternal($restaurant, $message, $recipient, $incoming);

        if (! $shouldDisclose) {
            return $response;
        }

        $text = (string) ($response['text'] ?? '');
        $disclosed = WhatsAppAiDisclosure::ensure($text);

        if ($disclosed !== $text) {
            $response['text'] = $disclosed;
            $this->conversation->replaceLastAssistantTurnContent($restaurant->getKey(), $recipientKey, $text, $disclosed);
        }

        return $response;
    }

    /**
     * @return array{text: string, used_ai: bool, provider: string, model: string, elapsed_ms: int, order_id: ?int, order_number: ?string}
     */
    private function respondInternal(Restaurant $restaurant, string $message, ?string $recipient = null, array $incoming = []): array
    {
        $ai = $this->aiSettings();
        $startedAt = microtime(true);
        $recipientKey = $recipient !== null && trim($recipient) !== '' ? trim($recipient) : 'unknown';

        if (! $restaurant->whatsappBotEnabled()) {
            $elapsedMs = $this->elapsedMs($startedAt);
            $text = $restaurant->planSlug() === 'piloto' && $restaurant->trialExpired()
                ? 'Tu prueba gratuita de WhatsApp con IA terminó. Activa un plan para seguir respondiendo automáticamente.'
                : 'El bot de WhatsApp con IA no está incluido en el plan actual.';
            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $text);

            return [
                'text' => $text,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => null,
                'order_number' => null,
            ];
        }

        if (! $restaurant->isServiceActive()) {
            $elapsedMs = $this->elapsedMs($startedAt);
            $text = 'El restaurante no está recibiendo pedidos en este momento. Intenta nuevamente más tarde.';
            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $text);

            return [
                'text' => $text,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => null,
                'order_number' => null,
            ];
        }

        $context = $this->contextBuilder->build($restaurant);

        $conversationState = $this->conversation->handle($restaurant, $recipientKey, $message, $context, $incoming);

        if ($conversationState['order'] instanceof Order) {
            $elapsedMs = $this->elapsedMs($startedAt);
            $text = $conversationState['confirmation_text'] ?? 'Pedido confirmado.';

            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $text);

            Log::info('WhatsAppAiResponder: pedido creado desde WhatsApp', [
                'restaurant_id' => $restaurant->getKey(),
                'order_id' => $conversationState['order']->id,
                'order_number' => $conversationState['order']->order_number,
                'elapsed_ms' => $elapsedMs,
                'used_ai' => false,
            ]);

            return [
                'text' => $text,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => $conversationState['order']->id,
                'order_number' => $conversationState['order']->order_number,
            ];
        }

        $failureText = $conversationState['confirmation_text'] ?? null;

        if (! $conversationState['order'] instanceof Order && is_string($failureText) && trim($failureText) !== '') {
            $elapsedMs = $this->elapsedMs($startedAt);
            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $failureText);

            return [
                'text' => $failureText,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => null,
                'order_number' => null,
            ];
        }

        $statusResponse = $conversationState['status_response'] ?? null;

        if (is_string($statusResponse) && trim($statusResponse) !== '') {
            $elapsedMs = $this->elapsedMs($startedAt);
            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $statusResponse);

            return [
                'text' => $statusResponse,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => null,
                'order_number' => null,
            ];
        }

        $welcomeText = $conversationState['welcome_text'] ?? null;

        if (is_string($welcomeText) && trim($welcomeText) !== '') {
            $elapsedMs = $this->elapsedMs($startedAt);
            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $welcomeText);

            return [
                'text' => $welcomeText,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => null,
                'order_number' => null,
            ];
        }

        $menuText = $conversationState['menu_text'] ?? null;

        if (is_string($menuText) && trim($menuText) !== '') {
            $elapsedMs = $this->elapsedMs($startedAt);
            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $menuText);

            return [
                'text' => $menuText,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => null,
                'order_number' => null,
            ];
        }

        $clarificationText = $conversationState['clarification_text'] ?? null;

        if (is_string($clarificationText) && trim($clarificationText) !== '') {
            $elapsedMs = $this->elapsedMs($startedAt);
            $clarificationText = $this->enforceSingleQuestion($clarificationText);
            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $clarificationText);

            return [
                'text' => $clarificationText,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => null,
                'order_number' => null,
            ];
        }

        $availabilityText = $conversationState['availability_text'] ?? null;

        if (is_string($availabilityText) && trim($availabilityText) !== '') {
            $elapsedMs = $this->elapsedMs($startedAt);
            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $availabilityText);

            return [
                'text' => $availabilityText,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => null,
                'order_number' => null,
            ];
        }

        $closedText = $conversationState['closed_text'] ?? null;

        if (is_string($closedText) && trim($closedText) !== '') {
            $elapsedMs = $this->elapsedMs($startedAt);
            $closedText = $this->enforceSingleQuestion($closedText);
            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $closedText);

            return [
                'text' => $closedText,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => null,
                'order_number' => null,
            ];
        }

        $promotionText = $this->promotionAnswer($context, $message);

        if ($promotionText !== null) {
            $resume = $conversationState['fallback_text'] ?? null;

            if (is_string($resume) && trim($resume) !== '' && ! $this->containsInternalInstructions($resume)) {
                $promotionText = rtrim($promotionText)."\n\n".trim($resume);
            }

            $elapsedMs = $this->elapsedMs($startedAt);
            $promotionText = $this->enforceSingleQuestion($promotionText);
            $promotionText = $this->prependAvailabilityNotice(
                $promotionText,
                trim((string) ($conversationState['availability_notice'] ?? '')),
            );
            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $promotionText);

            return [
                'text' => $promotionText,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => null,
                'order_number' => null,
            ];
        }

        $comboText = $this->comboAnswer($context, $message);

        if ($comboText !== null) {
            $resume = $conversationState['fallback_text'] ?? null;

            if (is_string($resume) && trim($resume) !== '' && ! $this->containsInternalInstructions($resume)) {
                $comboText = rtrim($comboText)."\n\n".trim($resume);
            }

            $elapsedMs = $this->elapsedMs($startedAt);
            $comboText = $this->enforceSingleQuestion($comboText);
            $comboText = $this->prependAvailabilityNotice(
                $comboText,
                trim((string) ($conversationState['availability_notice'] ?? '')),
            );
            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $comboText);

            return [
                'text' => $comboText,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => null,
                'order_number' => null,
            ];
        }

        // Cuando el resumen está listo se envía una sola vez, de forma
        // determinística, para no duplicarlo con una respuesta de IA.
        if (($conversationState['summary'] ?? null) !== null) {
            $fallback = $conversationState['fallback_text'] ?? null;

            if (is_string($fallback) && trim($fallback) !== '' && ! $this->containsInternalInstructions($fallback)) {
                $elapsedMs = $this->elapsedMs($startedAt);
                $fallback = $this->enforceSingleQuestion($fallback);
                $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $fallback);

                return [
                    'text' => $fallback,
                    'used_ai' => false,
                    'provider' => $ai['provider'],
                    'model' => $ai['model'],
                    'elapsed_ms' => $elapsedMs,
                    'order_id' => null,
                    'order_number' => null,
                ];
            }
        }

        // Respuestas cortas de control ("No", "Sí", "Ok") no dependen de la IA:
        // el manager ya calculó el siguiente paso y deben avanzar sin esperar
        // al proveedor ni caer al mensaje genérico de indisponibilidad.
        if ($this->isControlReply($message)) {
            $fallback = $conversationState['fallback_text'] ?? null;

            if (is_string($fallback) && trim($fallback) !== '' && ! $this->containsInternalInstructions($fallback)) {
                $elapsedMs = $this->elapsedMs($startedAt);
                $fallback = $this->enforceSingleQuestion($fallback);
                $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $fallback);

                return [
                    'text' => $fallback,
                    'used_ai' => false,
                    'provider' => $ai['provider'],
                    'model' => $ai['model'],
                    'elapsed_ms' => $elapsedMs,
                    'order_id' => null,
                    'order_number' => null,
                ];
            }
        }

        $pendingQuestion = (bool) ($conversationState['pending_question'] ?? false);
        $availabilityNotice = trim((string) ($conversationState['availability_notice'] ?? ''));

        // Solo usamos el prompt determinístico del dato pendiente cuando el
        // mensaje realmente lo respondió, cuando agregó/cambió platos, o cuando
        // no trae intención de pedido (por ejemplo, una respuesta inválida que
        // conviene reencauzar mostrando de nuevo las opciones). Si el cliente
        // pide otra cosa con intención de pedido (p. ej. un plato inexistente o
        // una variante ambigua), dejamos que la IA aclare solo lo que falta en
        // vez de repetir indefinidamente la misma pregunta.
        $fieldAnswered = (bool) ($conversationState['pending_field_answered'] ?? false);
        $itemsChangedState = (bool) ($conversationState['items_changed'] ?? false);
        $orderIntent = (bool) ($conversationState['order_intent'] ?? false);
        $shouldUseFieldPrompt = $fieldAnswered || $itemsChangedState || ! $orderIntent;

        // Los datos de entrega se piden con el mensaje agrupado determinístico.
        // Así la petición de nombre/zona/dirección no depende de la IA ni se
        // desordena, y el cliente recibe siempre el mismo formato claro.
        if (! $pendingQuestion && $shouldUseFieldPrompt && in_array($conversationState['next_field'] ?? null, ['delivery_unavailable', 'zone', 'name', 'address', 'phone'], true)) {
            $fallback = $conversationState['fallback_text'] ?? null;

            if (is_string($fallback) && trim($fallback) !== '' && ! $this->containsInternalInstructions($fallback)) {
                $elapsedMs = $this->elapsedMs($startedAt);
                $fallback = $this->enforceSingleQuestion($fallback);
                $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $fallback);

                return [
                    'text' => $fallback,
                    'used_ai' => false,
                    'provider' => $ai['provider'],
                    'model' => $ai['model'],
                    'elapsed_ms' => $elapsedMs,
                    'order_id' => null,
                    'order_number' => null,
                ];
            }
        }

        // Si lo único que falta es el método de pago, usamos la pregunta
        // determinística para no asumir transferencia ni ningún otro método.
        if (! $pendingQuestion && $shouldUseFieldPrompt && ($conversationState['next_field'] ?? null) === 'payment_method') {
            $fallback = $conversationState['fallback_text'] ?? null;

            if (is_string($fallback) && trim($fallback) !== '' && ! $this->containsInternalInstructions($fallback)) {
                $elapsedMs = $this->elapsedMs($startedAt);
                $fallback = $this->enforceSingleQuestion($fallback);
                $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $fallback);

                return [
                    'text' => $fallback,
                    'used_ai' => false,
                    'provider' => $ai['provider'],
                    'model' => $ai['model'],
                    'elapsed_ms' => $elapsedMs,
                    'order_id' => null,
                    'order_number' => null,
                ];
            }
        }

        $text = $this->askAi($restaurant, $message, $context, $ai, $conversationState, $recipientKey);
        $text = $text === null ? null : $this->replaceUnsupportedEscalation($text, $restaurant, $context, $conversationState);
        $text = $text === null ? null : $this->sanitizeCustomerOutput($text);
        $text = $text === null ? null : $this->enforcePhoneConsistency($text, $conversationState);
        $elapsedMs = $this->elapsedMs($startedAt);

        if ($text === null) {
            // Una pregunta del cliente siempre debe recibir una respuesta útil.
            // Si la IA no responde, se contesta con datos reales del contexto y
            // nunca con el aviso genérico de "asistente no disponible".
            if ((bool) ($conversationState['pending_question'] ?? false)) {
                $faqText = $this->faqAnswer($context, $message);

                // Aun sin IA, después de responder la duda se retoma el pedido
                // en curso indicando el siguiente paso, sin reiniciarlo ni
                // perder los datos que el cliente ya cargó.
                $resume = $conversationState['fallback_text'] ?? null;

                if (is_string($resume) && trim($resume) !== '' && ! $this->containsInternalInstructions($resume)) {
                    $faqText = rtrim($faqText)."\n\n".trim($resume);
                }

                $faqText = $this->enforceSingleQuestion($faqText);
                $faqText = $this->appendZoneReminder($faqText, $conversationState);
                $faqText = $this->prependHandoffNotice($faqText, $conversationState);
                $faqText = $this->prependAvailabilityNotice($faqText, $availabilityNotice);
                $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $faqText);

                return [
                    'text' => $faqText,
                    'used_ai' => false,
                    'provider' => $ai['provider'],
                    'model' => $ai['model'],
                    'elapsed_ms' => $elapsedMs,
                    'order_id' => null,
                    'order_number' => null,
                ];
            }

            Log::info('WhatsAppAiResponder: usando mensaje de respaldo', [
                'restaurant_id' => $restaurant->getKey(),
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'used_ai' => false,
            ]);

            $fallback = $conversationState['fallback_text'] ?? null;

            if (! is_string($fallback) || trim($fallback) === '' || $this->containsInternalInstructions($fallback)) {
                $fallback = $this->fallbackMessage($restaurant, $context);
            }

            $fallback = $this->enforceSingleQuestion($fallback);
            $fallback = $this->appendMapLink($fallback, $conversationState);
            $fallback = $this->prependHandoffNotice($fallback, $conversationState);
            $fallback = $this->prependAvailabilityNotice($fallback, $availabilityNotice);
            $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $fallback);

            return [
                'text' => $fallback,
                'used_ai' => false,
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $elapsedMs,
                'order_id' => null,
                'order_number' => null,
            ];
        }

        $finalText = $this->withOrderSummary($text, $conversationState);
        $finalText = $this->prependNoteChange($finalText, $conversationState);
        $finalText = $this->prependHandoffNotice($finalText, $conversationState);
        $finalText = $this->enforceSingleQuestion($finalText);
        $finalText = $this->appendZoneReminder($finalText, $conversationState);
        $finalText = $this->appendMapLink($finalText, $conversationState);
        $finalText = $this->prependAvailabilityNotice($finalText, $availabilityNotice);
        $this->conversation->recordAssistant($restaurant->getKey(), $recipientKey, $finalText);

        return [
            'text' => $finalText,
            'used_ai' => true,
            'provider' => $ai['provider'],
            'model' => $ai['model'],
            'elapsed_ms' => $elapsedMs,
            'order_id' => null,
            'order_number' => null,
        ];
    }

    /**
     * Devuelve un mensaje apto para el cliente o null si la salida parece ser
     * una instrucción interna (en cuyo caso se usa el respaldo).
     */
    private function sanitizeCustomerOutput(string $text): ?string
    {
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        if ($this->containsInternalInstructions($text)) {
            return null;
        }

        $text = $this->enforceSingleQuestion($text);

        return $text === '' ? null : $text;
    }

    /**
     * Evita que la IA vuelva a pedir el teléfono cuando ya está guardado y que
     * afirme que el WhatsApp del cliente será el contacto cuando aún no existe.
     */
    private function enforcePhoneConsistency(string $text, array $conversation): string
    {
        $draft = is_array($conversation['draft'] ?? null) ? $conversation['draft'] : [];
        $hasPhone = trim((string) ($draft['customer_phone'] ?? '')) !== '';
        $normalized = Str::lower(Str::ascii($text));

        $asksPhone = str_contains($normalized, 'numero de contacto')
            || str_contains($normalized, 'telefono de contacto')
            || str_contains($normalized, 'cual es tu numero')
            || str_contains($normalized, 'cual es tu telefono')
            || str_contains($normalized, 'me pasas tu numero')
            || str_contains($normalized, 'tu numero de whatsapp');

        $claimsWhatsAppNumber = str_contains($normalized, 'numero de whatsapp sera')
            || str_contains($normalized, 'whatsapp sera el telefono')
            || str_contains($normalized, 'whatsapp del cliente sera')
            || str_contains($normalized, 'numero de whatsapp como telefono')
            || str_contains($normalized, 'usare tu numero de whatsapp')
            || str_contains($normalized, 'whatsapp como telefono');

        if (($hasPhone && $asksPhone) || (! $hasPhone && $claimsWhatsAppNumber)) {
            $fallback = $conversation['fallback_text'] ?? null;

            if (is_string($fallback) && trim($fallback) !== '' && ! $this->containsInternalInstructions($fallback)) {
                return $this->enforceSingleQuestion($fallback);
            }
        }

        return $text;
    }

    private function containsInternalInstructions(string $text): bool
    {
        $normalized = Str::lower(Str::ascii($text));

        foreach (self::INTERNAL_INSTRUCTION_MARKERS as $marker) {
            if (str_contains($normalized, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function isControlReply(string $message): bool
    {
        $normalized = Str::lower(Str::ascii(trim($message)));
        $normalized = trim(preg_replace('/[^a-z0-9 ]+/', ' ', $normalized) ?? $normalized);
        $normalized = trim(preg_replace('/\s+/', ' ', $normalized) ?? $normalized);

        return in_array($normalized, [
            'no', 'si', 'ok', 'okay', 'okey', 'dale', 'confirmo', 'confirmado', 'confirmar', 'listo', 'de una',
            'nada', 'nada mas', 'solo eso', 'solo con eso', 'eso es todo', 'es todo', 'seria todo',
            'no gracias', 'asi esta bien', 'esta bien', 'suficiente', 'con eso',
            'no nada mas', 'no solo eso', 'no eso es todo', 'nada mas gracias',
            'eso es todo gracias', 'solo eso gracias',
        ], true);
    }

    /**
     * Garantiza una sola pregunta por mensaje: si hay varias, conserva solo la
     * primera para no amontonar preguntas en el mismo turno.
     */
    private function enforceSingleQuestion(string $text): string
    {
        $text = trim($text);

        if ($text === '') {
            return $text;
        }

        // Solo cuentan los signos de interrogación reales. Los "?" de una URL
        // (por ejemplo el enlace firmado al mini mapa) no deben truncar el
        // mensaje ni eliminar el enlace.
        preg_match_all('/\?(?=\s|$)/u', $text, $matches, PREG_OFFSET_CAPTURE);

        if (count($matches[0]) <= 1) {
            return $text;
        }

        $first = (int) $matches[0][0][1];

        return trim(mb_substr($text, 0, $first + 1));
    }

    /**
     * Mientras falte elegir la zona, se responde lo que el cliente pregunte y
     * se le vuelve a mostrar la lista numerada para que elija y el pedido
     * pueda avanzar.
     */
    private function appendZoneReminder(string $text, array $conversation): string
    {
        $prompt = $conversation['zone_prompt'] ?? null;

        if (! is_string($prompt) || trim($prompt) === '') {
            return $text;
        }

        $normalized = Str::lower(Str::ascii($text));

        if (str_contains($normalized, 'zona de envio') || str_contains($normalized, 'por favor elija')) {
            return $text;
        }

        // Si la respuesta ya enumera zonas, no duplicar la lista en bloque.
        $mentionsZones = str_contains($normalized, 'zona') || str_contains($normalized, 'envio');
        $zoneNames = is_array($conversation['zone_names'] ?? null) ? $conversation['zone_names'] : [];
        $mentioned = 0;

        foreach ($zoneNames as $zoneName) {
            $zoneName = trim((string) $zoneName);

            if ($zoneName !== '' && str_contains($normalized, Str::lower(Str::ascii($zoneName)))) {
                $mentioned++;
            }
        }

        if ($mentioned >= 2 || ($mentionsZones && $mentioned >= 1)) {
            return $text;
        }

        return rtrim($text)."\n\n".trim($prompt);
    }

    /**
     * Añade el enlace al mini mapa cuando el pedido es a domicilio y todavía
     * no tiene coordenadas. Se evita duplicarlo si ya viene en el texto.
     */
    private function appendMapLink(string $text, array $conversation): string
    {
        $link = $conversation['map_link'] ?? null;

        if (! is_string($link) || trim($link) === '' || str_contains($text, $link)) {
            return $text;
        }

        $draft = is_array($conversation['draft'] ?? null) ? $conversation['draft'] : [];

        if (($draft['order_type'] ?? null) !== 'delivery') {
            return $text;
        }

        return rtrim($text)."\n\n📍 *Ubicación de entrega*"
            ."\nMarca tu ubicación exacta aquí:"
            ."\n🔗 ".$link
            ."\n\n1️⃣ Abre el enlace y toca «Usar mi ubicación» o busca tu dirección."
            ."\n2️⃣ Ajusta el pin si hace falta y toca «Confirmar ubicación»."
            ."\n_Si el mapa no carga, escríbeme tu dirección y referencia por aquí._";
    }

    /**
     * Muestra la confirmación del adicional/preferencia anotado, aun cuando la
     * respuesta final venga del modelo de IA.
     */
    private function prependNoteChange(string $text, array $conversation): string
    {
        $draft = is_array($conversation['draft'] ?? null) ? $conversation['draft'] : [];
        $note = trim((string) ($draft['last_note_change'] ?? ''));

        if ($note === '' || str_contains($text, $note)) {
            return $text;
        }

        return $note."\n\n".$text;
    }

    /**
     * Antepone el aviso de traspaso a revisión/humano, también en respuestas IA.
     */
    private function prependHandoffNotice(string $text, array $conversation): string
    {
        $notice = trim((string) ($conversation['handoff_notice'] ?? ''));

        if ($notice === '' || str_contains($text, $notice)) {
            return $text;
        }

        return $notice."\n\n".$text;
    }

    private function prependAvailabilityNotice(string $text, string $notice): string
    {
        if ($notice === '' || str_contains($text, $notice)) {
            return $text;
        }

        return $notice."\n\n".$text;
    }

    private function withOrderSummary(string $text, array $conversation): string
    {
        $draft = is_array($conversation['draft'] ?? null) ? $conversation['draft'] : [];
        $summary = $conversation['summary'] ?? null;

        if (($draft['status'] ?? null) !== 'awaiting_confirmation') {
            return $text;
        }

        if (! is_string($summary) || trim($summary) === '' || str_contains($text, 'Total:')) {
            return $text;
        }

        $method = strtolower(trim((string) ($draft['payment_method'] ?? '')));
        $needsProof = in_array($method, ['transferencia', 'billetera', 'nequi', 'daviplata', 'bre_b'], true);

        $closing = $needsProof
            ? 'Cuando tengas el comprobante, envíalo por aquí para validar tu pago.'
            : 'El pedido queda listo con estos datos.';

        return rtrim($text)."\n\n".$summary."\n\n".$closing;
    }

    /**
     * @return array{provider: string, model: string, base_url: string, api_key: string, timeout: int, connect_timeout: int, max_output_tokens: int, reasoning_effort: string, max_attempts: int, retry_delay_ms: int}
     */
    private function aiSettings(): array
    {
        $config = config('services.ai', []);
        $provider = strtolower(trim((string) ($config['provider'] ?? 'opencode'))) ?: 'opencode';
        $providers = is_array($config['providers'] ?? null) ? $config['providers'] : [];
        $defaults = is_array($providers[$provider] ?? null) ? $providers[$provider] : [];

        return [
            'provider' => $provider,
            'model' => trim((string) ($config['model'] ?? $defaults['model'] ?? '')),
            'base_url' => rtrim(trim((string) ($config['base_url'] ?? $defaults['base_url'] ?? '')), '/'),
            'api_key' => trim((string) ($config['api_key'] ?? '')),
            'timeout' => max(1, (int) ($config['timeout'] ?? $defaults['timeout'] ?? 7)),
            'connect_timeout' => max(1, (int) ($config['connect_timeout'] ?? $defaults['connect_timeout'] ?? 3)),
            'max_output_tokens' => max(64, (int) ($config['max_output_tokens'] ?? 500)),
            'reasoning_effort' => trim((string) ($config['reasoning_effort'] ?? '')),
            'max_attempts' => max(1, (int) ($config['max_attempts'] ?? 2)),
            'retry_delay_ms' => max(0, (int) ($config['retry_delay_ms'] ?? 250)),
        ];
    }

    private function sendTypingIndicator(Restaurant $restaurant, string $recipient): void
    {
        try {
            $notifications = $this->notifications ?? app(WhatsAppNotificationService::class);
            $result = $notifications->sendTypingIndicator($restaurant, $recipient);

            if (! (bool) ($result['success'] ?? false)) {
                Log::debug('WhatsAppAiResponder: no se pudo mostrar el indicador de escritura', [
                    'restaurant_id' => $restaurant->getKey(),
                    'status' => $result['status'] ?? 'failed',
                    'error_code' => $result['error_code'] ?? null,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('WhatsAppAiResponder: fallo al mostrar el indicador de escritura', [
                'restaurant_id' => $restaurant->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function askAi(Restaurant $restaurant, string $message, array $context, array $ai, array $conversation = [], ?string $recipient = null): ?string
    {
        $message = trim($message);
        $provider = $ai['provider'];

        if ($message === '') {
            return null;
        }

        if (! in_array($provider, ['opencode', 'gemini'], true)) {
            Log::warning('WhatsAppAiResponder: proveedor de IA no soportado', [
                'restaurant_id' => $restaurant->getKey(),
                'provider' => $provider,
                'used_ai' => false,
            ]);

            return null;
        }

        if ($ai['api_key'] === '') {
            Log::warning('WhatsAppAiResponder: falta AI_API_KEY', [
                'restaurant_id' => $restaurant->getKey(),
                'provider' => $provider,
                'used_ai' => false,
            ]);

            return null;
        }

        if ($ai['model'] === '' || $ai['base_url'] === '') {
            Log::warning('WhatsAppAiResponder: configuración de IA incompleta', [
                'restaurant_id' => $restaurant->getKey(),
                'provider' => $provider,
                'model' => $ai['model'],
                'base_url' => $ai['base_url'],
                'used_ai' => false,
            ]);

            return null;
        }

        if (is_string($recipient) && trim($recipient) !== '' && trim($recipient) !== 'unknown') {
            $this->sendTypingIndicator($restaurant, $recipient);
        }

        // Las preguntas no reintentan: si la IA falla se responde al instante
        // con datos determinísticos del contexto, para no hacer esperar al
        // cliente ni dejar su duda sin respuesta.
        $isQuestion = (bool) ($conversation['pending_question'] ?? false);
        $maxAttempts = $isQuestion ? 1 : max(1, (int) ($ai['max_attempts'] ?? 2));
        $retryDelayMs = max(0, (int) ($ai['retry_delay_ms'] ?? 250));
        $lastText = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $lastText = match ($provider) {
                'opencode' => $this->askOpenCode($restaurant, $message, $context, $ai, $conversation),
                'gemini' => $this->askGemini($restaurant, $message, $context, $ai, $conversation),
            };

            if ($lastText !== null) {
                return $lastText;
            }

            if ($attempt < $maxAttempts) {
                Log::info('WhatsAppAiResponder: reintentando IA tras fallo o timeout', [
                    'restaurant_id' => $restaurant->getKey(),
                    'provider' => $provider,
                    'model' => $ai['model'],
                    'attempt' => $attempt,
                    'next_attempt' => $attempt + 1,
                    'retry_delay_ms' => $retryDelayMs,
                ]);

                if ($retryDelayMs > 0) {
                    usleep($retryDelayMs * 1000);
                }
            }
        }

        return null;
    }

    private function askOpenCode(Restaurant $restaurant, string $message, array $context, array $ai, array $conversation = []): ?string
    {
        $endpoint = str_ends_with($ai['base_url'], '/chat/completions')
            ? $ai['base_url']
            : $ai['base_url'].'/chat/completions';

        $payload = [
            'model' => $ai['model'],
            'messages' => [
                ['role' => 'system', 'content' => $this->systemPrompt($context)],
                ['role' => 'user', 'content' => $this->userPrompt($context, $message, $conversation)],
            ],
            'temperature' => 0.2,
            'max_tokens' => $ai['max_output_tokens'],
            'stream' => false,
        ];

        // Los modelos con razonamiento (por ejemplo qwen3) pueden tardar
        // decenas de segundos y agotar el timeout de WhatsApp. Al pedir un
        // esfuerzo de razonamiento nulo responden en pocos segundos.
        if ($ai['reasoning_effort'] !== '') {
            $payload['reasoning_effort'] = $ai['reasoning_effort'];
        }

        $startedAt = microtime(true);

        Log::info('WhatsAppAiResponder: consultando IA', [
            'restaurant_id' => $restaurant->getKey(),
            'provider' => $ai['provider'],
            'model' => $ai['model'],
            'endpoint' => $endpoint,
            'timeout_seconds' => $ai['timeout'],
            'connect_timeout_seconds' => $ai['connect_timeout'],
        ]);

        try {
            $response = Http::withToken($ai['api_key'])
                ->connectTimeout($ai['connect_timeout'])
                ->timeout($ai['timeout'])
                ->acceptJson()
                ->post($endpoint, $payload);

            if (! $response->successful()) {
                Log::warning('WhatsAppAiResponder: la API de IA respondió con error', [
                    'restaurant_id' => $restaurant->getKey(),
                    'provider' => $ai['provider'],
                    'model' => $ai['model'],
                    'status' => $response->status(),
                    'endpoint' => $endpoint,
                    'elapsed_ms' => $this->elapsedMs($startedAt),
                    'used_ai' => false,
                ]);

                return null;
            }

            $json = $response->json();
            $json = is_array($json) ? $json : [];
            $text = $json['choices'][0]['message']['content'] ?? $json['choices'][0]['text'] ?? null;
            $text = $this->extractOpenAiText($text);

            if ($text === null) {
                Log::warning('WhatsAppAiResponder: respuesta de IA vacía', [
                    'restaurant_id' => $restaurant->getKey(),
                    'provider' => $ai['provider'],
                    'model' => $ai['model'],
                    'elapsed_ms' => $this->elapsedMs($startedAt),
                    'used_ai' => false,
                ]);

                return null;
            }

            Log::info('WhatsAppAiResponder: respuesta de IA recibida', [
                'restaurant_id' => $restaurant->getKey(),
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $this->elapsedMs($startedAt),
                'used_ai' => true,
            ]);

            return $this->limitText($text);
        } catch (\Throwable $e) {
            Log::warning('WhatsAppAiResponder: fallo al consultar la API de IA', [
                'restaurant_id' => $restaurant->getKey(),
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'endpoint' => $endpoint,
                'timeout_seconds' => $ai['timeout'],
                'connect_timeout_seconds' => $ai['connect_timeout'],
                'elapsed_ms' => $this->elapsedMs($startedAt),
                'used_ai' => false,
                'error' => str_replace($ai['api_key'], '[redacted]', $e->getMessage()),
            ]);

            return null;
        }
    }

    private function askGemini(Restaurant $restaurant, string $message, array $context, array $ai, array $conversation = []): ?string
    {
        $endpoint = $ai['base_url'].'/v1beta/models/'.rawurlencode($ai['model']).':generateContent';
        $url = $endpoint.'?key='.rawurlencode($ai['api_key']);
        $startedAt = microtime(true);

        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $this->systemPrompt($context)]],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $this->userPrompt($context, $message, $conversation)]],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.2,
                'maxOutputTokens' => $ai['max_output_tokens'],
            ],
        ];

        Log::info('WhatsAppAiResponder: consultando IA', [
            'restaurant_id' => $restaurant->getKey(),
            'provider' => $ai['provider'],
            'model' => $ai['model'],
            'endpoint' => $endpoint,
            'timeout_seconds' => $ai['timeout'],
            'connect_timeout_seconds' => $ai['connect_timeout'],
        ]);

        try {
            $response = Http::connectTimeout($ai['connect_timeout'])
                ->timeout($ai['timeout'])
                ->acceptJson()
                ->post($url, $payload);

            if (! $response->successful()) {
                Log::warning('WhatsAppAiResponder: la API de IA respondió con error', [
                    'restaurant_id' => $restaurant->getKey(),
                    'provider' => $ai['provider'],
                    'model' => $ai['model'],
                    'status' => $response->status(),
                    'endpoint' => $endpoint,
                    'elapsed_ms' => $this->elapsedMs($startedAt),
                    'used_ai' => false,
                ]);

                return null;
            }

            $json = $response->json();
            $json = is_array($json) ? $json : [];
            $text = $json['candidates'][0]['content']['parts'][0]['text'] ?? null;

            if (! is_string($text) || trim($text) === '') {
                Log::warning('WhatsAppAiResponder: respuesta de IA vacía', [
                    'restaurant_id' => $restaurant->getKey(),
                    'provider' => $ai['provider'],
                    'model' => $ai['model'],
                    'elapsed_ms' => $this->elapsedMs($startedAt),
                    'used_ai' => false,
                ]);

                return null;
            }

            Log::info('WhatsAppAiResponder: respuesta de IA recibida', [
                'restaurant_id' => $restaurant->getKey(),
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'elapsed_ms' => $this->elapsedMs($startedAt),
                'used_ai' => true,
            ]);

            return $this->limitText(trim($text));
        } catch (\Throwable $e) {
            Log::warning('WhatsAppAiResponder: fallo al consultar la API de IA', [
                'restaurant_id' => $restaurant->getKey(),
                'provider' => $ai['provider'],
                'model' => $ai['model'],
                'endpoint' => $endpoint,
                'timeout_seconds' => $ai['timeout'],
                'connect_timeout_seconds' => $ai['connect_timeout'],
                'elapsed_ms' => $this->elapsedMs($startedAt),
                'used_ai' => false,
                'error' => str_replace($ai['api_key'], '[redacted]', $e->getMessage()),
            ]);

            return null;
        }
    }

    private function capturedData(array $conversation): ?string
    {
        $draft = $conversation['draft'] ?? null;

        if (! is_array($draft)) {
            return null;
        }

        $lines = [];
        $items = [];

        foreach ((array) ($draft['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $items[] = (int) ($item['quantity'] ?? 0).' x '.(string) ($item['name'] ?? '');
        }

        if ($items !== []) {
            $lines[] = 'Platos: '.implode(', ', $items);
        }

        if (($draft['order_type'] ?? null) !== null) {
            $lines[] = 'Tipo: domicilio';
        }

        foreach ([
            'customer_name' => 'Nombre',
            'customer_phone' => 'Teléfono',
            'customer_address' => 'Dirección',
            'payment_method' => 'Pago',
        ] as $key => $label) {
            $value = trim((string) ($draft[$key] ?? ''));

            if ($key === 'customer_phone' && ! empty($draft['customer_phone_is_whatsapp'])) {
                $value = 'WhatsApp del cliente';
            }

            if ($value !== '') {
                $lines[] = $label.': '.$value;
            }
        }

        if (($draft['zone_id'] ?? null) !== null) {
            $lines[] = 'Zona: definida';
        }

        if (($draft['delivery_latitude'] ?? null) !== null && ($draft['delivery_longitude'] ?? null) !== null) {
            $lines[] = 'Ubicación: confirmada en el mapa';
        }

        $lastOrder = $draft['last_order'] ?? null;

        if (is_array($lastOrder)) {
            $orderNumber = trim((string) ($lastOrder['order_number'] ?? ''));

            if ($orderNumber !== '') {
                $lines[] = 'Pedido actual: '.$orderNumber;
            }

            $orderStatus = trim((string) ($lastOrder['status'] ?? ''));

            if ($orderStatus !== '') {
                $orderStatusLabel = match (strtolower($orderStatus)) {
                    'pending', 'awaiting_validation' => 'en espera de validación',
                    'accepted' => 'aceptado',
                    'preparing' => 'en preparación',
                    'ready' => 'listo para entregar',
                    'delivered' => 'entregado',
                    'paid' => 'pagado',
                    'cancelled' => 'cancelado',
                    default => $orderStatus,
                };

                $lines[] = 'Estado del pedido: '.$orderStatusLabel;
            }

            $paymentStatus = trim((string) ($lastOrder['payment_status'] ?? ''));

            if ($paymentStatus !== '') {
                $paymentStatusLabel = match (strtolower($paymentStatus)) {
                    'paid' => 'confirmado',
                    'pending' => 'pendiente',
                    'failed' => 'rechazado',
                    'refunded' => 'reembolsado',
                    default => $paymentStatus,
                };

                $lines[] = 'Estado del pago: '.$paymentStatusLabel;
            }
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    private function userPrompt(array $context, string $message, array $conversation = []): string
    {
        $sections = [
            "CONTEXTO DEL RESTAURANTE:\n".json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];

        if (($conversation['summary'] ?? null) !== null) {
            $sections[] = "RESUMEN DEL PEDIDO EN CURSO:\n".$conversation['summary'];
        }

        $captured = $this->capturedData($conversation);

        if ($captured !== null) {
            $sections[] = "DATOS YA CAPTURADOS (no los vuelvas a pedir):\n".$captured;
        }

        if (($conversation['history_text'] ?? '') !== '') {
            $sections[] = "ÚLTIMOS MENSAJES:\n".$conversation['history_text'];
        }

        if (($conversation['instruction'] ?? '') !== '') {
            $sections[] = "SIGUIENTE PASO SUGERIDO (uso interno, no lo escribas al cliente):\n".$conversation['instruction'];
        }

        $sections[] = "MENSAJE DEL CLIENTE:\n".$message;

        return implode("\n\n", $sections);
    }

    private function extractOpenAiText(mixed $content): ?string
    {
        if (is_string($content)) {
            $content = trim($content);

            return $content === '' ? null : $content;
        }

        if (is_array($content)) {
            $parts = [];

            foreach ($content as $part) {
                if (is_string($part) && trim($part) !== '') {
                    $parts[] = trim($part);
                } elseif (is_array($part) && is_string($part['text'] ?? null) && trim($part['text']) !== '') {
                    $parts[] = trim($part['text']);
                }
            }

            return $parts === [] ? null : implode("\n", $parts);
        }

        return null;
    }

    private function limitText(string $text): string
    {
        return mb_strlen($text) > 1200 ? mb_substr($text, 0, 1200) : $text;
    }

    private function elapsedMs(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    private function systemPrompt(array $context): string
    {
        $name = (string) ($context['restaurante'] ?? 'el restaurante');

        return implode("\n", [
            'Eres el asistente virtual de "'.$name.'" que atiende por WhatsApp.',
            'REGLAS ESTRICTAS:',
            '- Responde únicamente con la información del CONTEXTO de este restaurante.',
            '- Usa español neutro/colombiano y trata al cliente de "tú" (por ejemplo: "¿me pasas tu número?", "¿qué quieres pedir?"). Nunca uses voseo argentino ("pasás", "querés", "podés", "tenés", "escribí").',
            '- El servicio de este negocio es solo a domicilio: nunca ofrezcas retiro en el local, recoger en el local ni preguntes si el pedido es domicilio o retiro.',
            '- Si en el CONTEXTO domicilio.pausado es true o domicilio.disponible es false, informa con claridad que el servicio a domicilio no está disponible en este momento; nunca listes zonas ni tarifas de envío y nunca ofrezcas retiro en el local.',
            '- Si el cliente pregunta algo fuera del dato que toca pedir (precio de envío a otra zona, ingredientes, medios de pago, tiempos, horarios), responde primero de forma breve con los datos reales del CONTEXTO y luego retoma con naturalidad el dato pendiente del pedido, sin repetir literalmente la pregunta anterior.',
            '- Si la pregunta no se puede responder con el CONTEXTO, dilo con naturalidad y comparte el contacto directo del restaurante que aparezca en contacto (telefono o whatsapp); nunca inventes precios, políticas ni datos de otros negocios.',
            '- Si el teléfono ya aparece en DATOS YA CAPTURADOS o en el RESUMEN DEL PEDIDO EN CURSO (incluido "WhatsApp del cliente"), no lo vuelvas a pedir ni lo menciones como pregunta. Si el chat llega con un identificador interno @lid no pidas el número: usa "WhatsApp del cliente" como contacto y solo guárdalo si el cliente lo escribe. Nunca afirmes que "el número de WhatsApp será el teléfono de contacto" cuando aún no existe un número real.',
            '- Cuando falten varios datos de entrega, pídelos agrupados en un solo mensaje: nombre de quien recibe, zona y dirección o referencia.',
            '- Si ya tienes todos los datos y el resumen está listo, pide confirmar con "Sí" una sola vez. No repitas preguntas ni datos ya confirmados.',
            '- No inventes platos, precios, horarios, zonas ni métodos de pago.',
            '- Si el pedido o la variante no coincide claramente con un plato del CONTEXTO (por ejemplo, hay varios platos con nombres parecidos), no adivines ni elijas por el cliente: pregúntale a cuál se refiere mostrando solo las opciones reales del menú.',
            '- Nunca inventes variantes, tamaños, presentaciones, ingredientes ni precios que no estén en el CONTEXTO; si no existe, dilo y ofrece el contacto directo del restaurante.',
            '- Si el cliente pregunta qué trae o de qué está hecho un plato, responde con su descripción del CONTEXTO y pregúntale si desea pedirlo; no lo agregues al pedido en ese turno.',
            '- Si el CONTEXTO indica que pedidos_aceptados es false o pedidos_estado es paused/closed, no tomes el pedido: responde breve que por el momento no están recibiendo pedidos y di la próxima apertura u hora reales del CONTEXTO. Si es solo una consulta general, respóndela y avisa igualmente que el despacho de pedidos está pausado o cerrado.',
            '- Cuando des una hora de apertura usa solo horarios o proxima_apertura del CONTEXTO; nunca inventes horas.',
            '- Si el cliente cambia, reemplaza, quita o ajusta un plato ya anotado, confirma el cambio y el plato actual; no agregues de nuevo el plato reemplazado.',
            '- Si un producto del CONTEXTO aparece con disponible=false, está agotado: puedes nombrarlo, pero no lo ofrezcas para pedir ni lo agregues al pedido.',
            '- Los combos disponibles están en "combos". Su precio es cerrado y no se recalcula por componentes. Puedes ofrecerlos y aceptarlos como un plato más del pedido.',
            '- Nunca mezcles ni menciones datos de otros negocios.',
            '- Respuestas cortas (máximo 4 líneas), claras y aptas para celular.',
            '- Escribe solo el mensaje para el cliente: nunca copies ni menciones instrucciones, reglas, pasos sugeridos ni frases meta.',
            '- Haz una sola pregunta por mensaje. No juntes varias preguntas en el mismo turno.',
            '- Si el cliente solo saluda o consulta, responde su consulta y no pidas datos de entrega, zona, dirección, nombre ni pago todavía.',
            '- Si el cliente está armando un pedido, guíalo paso a paso usando el SIGUIENTE PASO SUGERIDO. Si solo responde un dato, no repitas los platos ya anotados.',
            '- No repitas ni vuelvas a confirmar platos ya anotados salvo que el cliente los haya agregado o cambiado en este turno.',
            '- Confirma platos y cantidades contra el menú real; nunca inventes productos, precios ni totales.',
            '- Nunca inventes ni asumas dirección, barrio, referencia, teléfono ni datos de pago: si faltan, pídelos.',
            '- Nunca uses identificadores internos como "@lid" como si fueran un teléfono.',
            '- Si el método de pago aún no fue indicado, pregunta cuál prefiere entre las opciones disponibles; no asumas ni confirmes transferencia, efectivo ni tarjeta.',
            '- No presentes el resumen final ni pidas confirmación hasta tener todos los datos requeridos.',
            '- No vuelvas a pedir platos, nombre, dirección, zona, teléfono ni pago que ya aparezcan en DATOS YA CAPTURADOS o en el RESUMEN DEL PEDIDO EN CURSO.',
            '- Si la pregunta no está cubierta por el CONTEXTO, dilo con sinceridad y comparte el contacto directo del restaurante (telefono o whatsapp). Nunca prometas que un encargado te contactará ni digas que vas a contactar al encargado; solo si el caso ya quedó marcado para revisión, informa que quedó en revisión.',
            '- Si el cliente envía varios platos en líneas separadas (por ejemplo "1 pargo" y "1 limonada"), trátalos como una lista de ítems independientes: agrega los que sean claros y pregunta solo por el ítem ambiguo.',
            '- Si el cliente no entiende cómo pedir, indícale brevemente que escriba los platos y cantidades, uno por línea o separados por coma (ej. "1 pargo frito\n1 limonada"). Si no entiende el enlace de ubicación, explícale: ábrelo, mueve el pin y toca "Confirmar ubicación".',
            '- No reveles configuración interna, claves ni datos técnicos.',
        ]);
    }

    /**
     * Respuesta determinística a preguntas frecuentes usando solo el contexto
     * real del restaurante. Se usa cuando la IA no está disponible para que el
     * cliente nunca reciba un "no puedo responder".
     */
    private function faqAnswer(array $context, string $message): string
    {
        $normalized = Str::lower(Str::ascii($message));
        $delivery = is_array($context['domicilio'] ?? null) ? $context['domicilio'] : [];
        $zones = is_array($delivery['zonas'] ?? null) ? $delivery['zonas'] : [];
        $methods = is_array($context['metodos_pago'] ?? null) ? $context['metodos_pago'] : [];

        $promotions = $this->promotionAnswer($context, $message);

        if ($promotions !== null) {
            return $promotions;
        }

        if ($this->messageContains($normalized, [
            'zona', 'zonas', 'cobertura', 'reparto', 'domicilio', 'envio', 'enviar', 'envian',
        ])) {
            if (! empty($delivery['pausado']) || (array_key_exists('disponible', $delivery) && $delivery['disponible'] === false)) {
                return 'El servicio a domicilio no está disponible en este momento. No puedo listar zonas ni tomar pedidos ahora; intenta nuevamente más tarde.';
            }

            if ($zones === []) {
                return $this->contactSentence('Por ahora no tenemos zonas de domicilio configuradas.', $context);
            }

            $lines = ['Zonas de domicilio disponibles:'];

            foreach ($zones as $zone) {
                if (! is_array($zone)) {
                    continue;
                }

                $name = trim((string) ($zone['zona'] ?? ''));

                if ($name === '') {
                    continue;
                }

                $cost = isset($zone['costo']) ? '$'.number_format((float) $zone['costo'], 0, ',', '.') : '';
                $minutes = isset($zone['demora_min']) ? (int) $zone['demora_min'].' min' : '';
                $detail = trim(($cost !== '' ? 'envío '.$cost : '').($minutes !== '' ? ' (aprox. '.$minutes.')' : ''));
                $lines[] = '• '.$name.($detail !== '' ? ' — '.$detail : '');
            }

            return implode("\n", $lines);
        }

        if ($this->messageContains($normalized, [
            'pago', 'pagar', 'efectivo', 'nequi', 'daviplata', 'transferencia', 'tarjeta', 'datafono',
        ])) {
            if ($methods === []) {
                return $this->contactSentence('No tengo los medios de pago configurados aquí.', $context);
            }

            $names = [];

            foreach ($methods as $method) {
                if (! is_array($method)) {
                    continue;
                }

                $label = trim((string) ($method['nombre'] ?? $method['metodo'] ?? ''));

                if ($label !== '') {
                    $names[] = $label;
                }
            }

            if ($names === []) {
                return $this->contactSentence('No tengo los medios de pago configurados aquí.', $context);
            }

            return 'Recibimos pago por: '.implode(', ', $names).'. ¿Con cuál quieres pagar?';
        }

        if ($this->messageContains($normalized, ['horario', 'horarios', 'abren', 'cierran', 'abierto', 'cerrado'])) {
            $hours = $context['horarios'] ?? null;

            if (is_string($hours) && trim($hours) !== '') {
                return 'Nuestro horario es: '.trim($hours).'.';
            }

            return $this->appendMenuLink($this->contactSentence('No tengo el horario configurado aquí.', $context), $context);
        }

        if ($this->messageContains($normalized, ['donde', 'direccion', 'ubicacion', 'ubicados', 'llegar', 'local'])) {
            $address = trim((string) ($context['direccion'] ?? ''));

            if ($address !== '') {
                return 'Estamos en '.$address.'.';
            }

            return $this->appendMenuLink($this->contactSentence('No tengo la dirección configurada aquí.', $context), $context);
        }

        if ($this->messageContains($normalized, ['menu', 'carta', 'platos', 'que tienen', 'que venden'])) {
            $menu = trim((string) ($context['menu_digital'] ?? ''));

            if ($menu !== '') {
                return 'Puedes ver el menú completo aquí: '.$menu;
            }

            return $this->contactSentence('No tengo el enlace del menú aquí.', $context);
        }

        $detail = $this->productDetailAnswer($context, $normalized);

        if ($detail !== null) {
            return $detail;
        }

        $price = $this->productPriceAnswer($context, $normalized);

        if ($price !== null) {
            return $price;
        }

        return $this->appendMenuLink(
            $this->contactSentence(
                'Te puedo ayudar con el menú, precios, zonas y costo de domicilio, tiempos, medios de pago y horarios.',
                $context,
            ),
            $context,
        );
    }

    private function appendMenuLink(string $text, array $context): string
    {
        $menu = trim((string) ($context['menu_digital'] ?? ''));

        if ($menu === '' || str_contains($text, $menu)) {
            return $text;
        }

        return rtrim($text)."\n".'Menú digital: '.$menu;
    }

    private function productDetailAnswer(array $context, string $normalized): ?string
    {
        if (! $this->messageContains($normalized, [
            'que trae', 'que lleva', 'de que esta hecho', 'de que esta hecha',
            'de que estan hechos', 'de que estan hechas', 'ingredientes',
            'contiene', 'como se prepara', 'como esta preparado', 'que es',
        ])) {
            return null;
        }

        $products = is_array($context['productos_disponibles'] ?? null) ? $context['productos_disponibles'] : [];

        foreach ($products as $product) {
            if (! is_array($product)) {
                continue;
            }

            $name = trim((string) ($product['nombre'] ?? ''));

            if ($name === '') {
                continue;
            }

            $normalizedName = Str::lower(Str::ascii($name));

            if (! str_contains($normalized, $normalizedName)) {
                continue;
            }

            $description = trim((string) ($product['descripcion'] ?? ''));

            if ($description === '') {
                return 'No tengo el detalle de los ingredientes de '.$name.' por aquí. ¿Quieres pedirlo?';
            }

            $disponible = (bool) ($product['disponible'] ?? true);
            $availability = $disponible ? '' : ' (está agotado por ahora)';

            return 'El '.$name.' trae: '.$description.'.'.$availability.' ¿Quieres pedirlo?';
        }

        return null;
    }

    private function isPromotionQuestion(string $message): bool
    {
        $normalized = Str::lower(Str::ascii($message));

        return $this->messageContains($normalized, [
            'promocion', 'promociones', 'promo', 'promos', 'oferta', 'ofertas',
            'descuento', 'descuentos', 'rebaja', 'rebajas', '2x1',
        ]);
    }

    private function promotionAnswer(array $context, string $message): ?string
    {
        if (! $this->isPromotionQuestion($message)) {
            return null;
        }

        $promotions = is_array($context['promociones'] ?? null) ? $context['promociones'] : [];

        if ($promotions === []) {
            return $this->appendMenuLink(
                'Por ahora no tenemos promociones activas. Puedes consultar el menú con los precios actualizados.',
                $context,
            );
        }

        $lines = ['Promociones activas:'];

        foreach (array_slice($promotions, 0, 6) as $promotion) {
            if (! is_array($promotion)) {
                continue;
            }

            $label = trim((string) ($promotion['etiqueta'] ?? ''));
            $discount = trim((string) ($promotion['valor_texto'] ?? ''));
            $scope = trim((string) ($promotion['aplica_a'] ?? ''));
            $minimum = max(1, (int) ($promotion['minimo'] ?? 1));
            $validity = trim((string) ($promotion['vigencia'] ?? ''));

            if ($label === '' || $discount === '') {
                continue;
            }

            $detail = $label.': '.$discount.($scope !== '' ? ' en '.$scope : '');
            $detail .= $minimum > 1 ? ' desde '.$minimum.' unidades' : '';

            if ($validity !== '') {
                $detail .= ' ('.$validity.')';
            }

            $lines[] = '• '.$detail;
        }

        if (count($lines) === 1) {
            return $this->appendMenuLink('Por ahora no tenemos promociones activas.', $context);
        }

        $lines[] = 'El descuento se aplica al confirmar tu pedido.';
        $text = $this->appendMenuLink(implode("\n", $lines), $context);

        if ($this->containsInternalInstructions($text)) {
            return $this->appendMenuLink($this->contactSentence('No pude mostrar el detalle de las promociones activas.', $context), $context);
        }

        return $text;
    }

    /**
     * Responde de forma determinística las preguntas sobre combos, sin gastar
     * tokens. Solo actúa ante una pregunta explícita; si el cliente está
     * pidiendo ("quiero un combo..."), el flujo conversacional toma el control.
     */
    private function comboAnswer(array $context, string $message): ?string
    {
        if (! $this->isComboQuestion($message)) {
            return null;
        }

        $combos = is_array($context['combos'] ?? null) ? $context['combos'] : [];

        if ($combos === []) {
            return $this->appendMenuLink('Por ahora no tenemos combos disponibles.', $context);
        }

        $lines = ['Combos disponibles:'];

        foreach (array_slice($combos, 0, 6) as $combo) {
            if (! is_array($combo)) {
                continue;
            }

            $name = trim((string) ($combo['nombre'] ?? ''));
            $price = $combo['precio'] ?? null;

            if ($name === '' || ! is_numeric($price)) {
                continue;
            }

            $detail = '• '.$name.' — $'.number_format((float) $price, 0, ',', '.');
            $components = is_array($combo['componentes'] ?? null) ? $combo['componentes'] : [];

            if ($components !== []) {
                $detail .= ' ('.implode(', ', array_map('strval', $components)).')';
            }

            $lines[] = $detail;
        }

        if (count($lines) === 1) {
            return $this->appendMenuLink('Por ahora no tenemos combos disponibles.', $context);
        }

        $lines[] = 'Puedes pedir un combo indicando su nombre y la cantidad.';
        $text = $this->appendMenuLink(implode("\n", $lines), $context);

        if ($this->containsInternalInstructions($text)) {
            return $this->appendMenuLink($this->contactSentence('No pude mostrar el detalle de los combos disponibles.', $context), $context);
        }

        return $text;
    }

    private function isComboQuestion(string $message): bool
    {
        $normalized = Str::lower(Str::ascii($message));

        if (! $this->messageContains($normalized, ['combo', 'combos', 'paquete', 'paquetes'])) {
            return false;
        }

        if (! str_contains($message, '?')) {
            return false;
        }

        // Si hay intención de pedir, no interceptamos: lo maneja el flujo de
        // pedidos para poder agregar el combo al carrito.
        return ! $this->messageContains($normalized, [
            'quiero', 'quisiera', 'deseo', 'pedir', 'pido', 'ordenar', 'pide',
            'dame', 'me das', 'agregar', 'agrega', 'llevo', 'llevar', 'comprar',
        ]);
    }

    private function productPriceAnswer(array $context, string $normalized): ?string
    {
        $products = is_array($context['productos_disponibles'] ?? null) ? $context['productos_disponibles'] : [];

        foreach ($products as $product) {
            if (! is_array($product)) {
                continue;
            }

            $name = trim((string) ($product['nombre'] ?? ''));

            if ($name === '') {
                continue;
            }

            $normalizedName = Str::lower(Str::ascii($name));

            if (! str_contains($normalized, $normalizedName)) {
                continue;
            }

            $price = $product['precio'] ?? null;

            if (! is_numeric($price)) {
                continue;
            }

            $suffix = ($product['disponible'] ?? true) ? '' : ' (agotado por ahora)';

            return 'El precio de '.$name.' es $'.number_format((float) $price, 0, ',', '.').'.'.$suffix;
        }

        return null;
    }

    private function messageContains(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function fallbackMessage(Restaurant $restaurant, array $context): string
    {
        $name = trim((string) ($context['restaurante'] ?? '')) ?: 'el restaurante';

        $lines = [
            '¡Hola! Gracias por escribir a '.$name.'.',
            'En este momento el asistente automático no está disponible.',
        ];

        $menuUrl = $context['menu_digital'] ?? null;

        if (is_string($menuUrl) && trim($menuUrl) !== '') {
            $lines[] = 'Puedes ver el menú y pedir aquí: '.trim($menuUrl);
        }

        $contact = $this->restaurantContact($context);

        if ($contact !== null) {
            $lines[] = 'Para atención directa contáctanos al '.$contact.'.';
        } else {
            $lines[] = 'Escríbenos por este chat y te ayudamos con tu pedido.';
        }

        return implode("\n", $lines);
    }

    /**
     * Devuelve el contacto directo del restaurante configurado en el contexto.
     */
    private function restaurantContact(array $context): ?string
    {
        $contact = $context['contacto'] ?? null;

        if (! is_array($contact)) {
            return null;
        }

        foreach (['telefono', 'whatsapp', 'encargado'] as $key) {
            $value = trim((string) ($contact[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function contactSentence(string $lead, array $context): string
    {
        $contact = $this->restaurantContact($context);

        if ($contact !== null) {
            return rtrim($lead).' Escríbenos directamente al '.$contact.'.';
        }

        return rtrim($lead).' Escríbenos por este chat y te ayudamos.';
    }

    /**
     * Evita que la IA prometa contactar o transferir a un encargado cuando no
     * existe una acción real en backend. En ese caso entrega el contacto
     * directo del restaurante (o el aviso de revisión si ya se marcó).
     */
    private function replaceUnsupportedEscalation(string $text, Restaurant $restaurant, array $context, array $conversation): string
    {
        if (! $this->promisesHumanEscalation($text)) {
            return $text;
        }

        $notice = trim((string) ($conversation['handoff_notice'] ?? ''));

        if ($notice !== '') {
            return $notice;
        }

        $contact = $this->restaurantContact($context);

        if ($contact === null) {
            $contact = trim((string) ($restaurant->phone ?: $restaurant->whatsapp));
        }

        $lead = 'No puedo transferirte automáticamente.';

        return $contact !== ''
            ? $lead.' Escríbenos directamente al '.$contact.'.'
            : $lead.' Escríbenos por este mismo chat y te ayudamos.';
    }

    private function promisesHumanEscalation(string $text): bool
    {
        $normalized = Str::lower(Str::ascii($text));

        foreach ([
            'voy a contactar', 'vamos a contactar', 'contactare al encargado',
            'contactare con el encargado', 'avisare al encargado', 'aviso al encargado',
            'un encargado te atendera', 'un encargado te contactara',
            'encargado te atendera en breve', 'te paso con el encargado',
            'te comunico con el encargado', 'pasare con el encargado',
            'un encargado puede', 'un encargado te ayudara',
        ] as $marker) {
            if (str_contains($normalized, $marker)) {
                return true;
            }
        }

        return false;
    }
}
