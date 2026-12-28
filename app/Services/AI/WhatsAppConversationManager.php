<?php

namespace App\Services\AI;

use App\Models\Combo;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\TenantEvent;
use App\Models\Zone;
use App\Services\Geocoding\NominatimGeocoder;
use App\Services\OrderCreationService;
use App\Services\OrderPricingService;
use App\Services\PaymentMethodsService;
use App\Services\PaymentProofService;
use App\Services\WhatsAppNotificationService;
use App\Support\ChatMessageNormalizer;
use App\Support\CustomerName;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Guía conversacional de pedidos por WhatsApp.
 *
 * Mantiene un borrador estructurado (productos reales, cantidades, entrega,
 * datos del cliente y pago) y, cuando el cliente confirma, crea el pedido con
 * el mismo servicio de negocio que usa la web.
 */
class WhatsAppConversationManager
{
    private const MAX_QUANTITY = 20;

    private const DELIVERY_KEYWORDS = [
        'domicilio', 'delivery', 'envio', 'enviar', 'a mi casa', 'a casa', 'reparto',
    ];

    private const PICKUP_KEYWORDS = [
        'retiro', 'retirar', 'recoger', 'recojo', 'paso a buscar', 'paso por', 'para llevar', 'pa llevar', 'local', 'mesa',
    ];

    /**
     * Frases que indican retiro sin ambigüedad. "Local" y "mesa" sueltos
     * pueden aparecer en una dirección y no deben cambiar el tipo de pedido.
     */
    private const EXPLICIT_PICKUP_KEYWORDS = [
        'retiro', 'retirar', 'recoger', 'recojo', 'paso a buscar', 'paso por', 'para llevar', 'pa llevar',
        'para mesa', 'en mesa', 'en el local', 'para local', 'en local',
    ];

    private const ORDER_INTENT_KEYWORDS = [
        'quiero', 'quisiera', 'deseo', 'pedir', 'pedido', 'ordenar', 'orden', 'agregar', 'agrega',
        'anadir', 'dame', 'me das', 'comprar', 'llevo', 'reservar', 'aparta',
    ];

    private const CANCEL_KEYWORDS = [
        'cancelar', 'cancela', 'cancelar pedido', 'olvidalo', 'olvidar', 'ya no quiero', 'anular',
    ];

    /**
     * Prefijos que piden sumar otra unidad de un plato ya conocido: "más jugo
     * natural", "otro jugo", "agrega 2 jugos". Deben procesarse como ítems y no
     * como respuesta al dato que se está pidiendo (nombre, dirección, etc.).
     */
    private const ADDITIVE_ITEM_KEYWORDS = [
        'mas', 'otro', 'otra', 'otros', 'otras', 'adicional', 'adicionales',
        'tambien', 'agrega', 'agregar', 'sumale', 'sumar', 'anade', 'anadir',
    ];

    private const STATUS_QUERY_KEYWORDS = [
        'estado', 'estatus', 'seguimiento', 'tracking', 'como va', 'como va mi pedido',
        'en que va', 'donde esta', 'donde va', 'situacion', 'consultar pedido',
        'cuanto falta', 'cuanto tarda', 'cuanto demora', 'ya salio', 'ya lo enviaron',
        'ya llego', 'esta por llegar', 'falta mucho',
    ];

    /** Verbos que modifican platos ya cargados en el borrador. */
    private const ITEM_REMOVAL_PATTERN = '/\b(quita|quitar|saca|sacar|elimina|eliminar|borra|borrar|sin)\b/u';

    private const ITEM_QUANTITY_PATTERN = '/\b(cambia|cambiar|cambialo|cambiala|pon|poner|deja|dejar|actualiza|actualizar|modifica|modificar|reemplaza|reemplazar|sustituye|sustituir|que sea|que sean)\b/u';

    private const STATUS_LABELS = [
        'pending' => 'en espera de validación por el restaurante',
        'accepted' => 'aceptado',
        'preparing' => 'en preparación',
        'ready' => 'listo para entregar',
        'delivered' => 'entregado',
        'paid' => 'pagado',
        'cancelled' => 'cancelado',
    ];

    private const CONFIRMATION_KEYWORDS = [
        'si', 'confirmo', 'confirmado', 'confirmar', 'dale', 'de una', 'listo', 'ok', 'okay', 'okey',
        'perfecto', 'claro', 'hagale', 'asi esta bien', 'esta bien', 'envialo', 'enviar pedido',
        'confirmar pedido', 'hacer el pedido',
    ];

    /**
     * Respuestas cortas de control que no necesitan pasar por la IA: el flujo
     * ya sabe cuál es el siguiente dato y debe avanzar aunque el proveedor falle.
     */
    private const CONTROL_REPLY_KEYWORDS = [
        'no', 'si', 'ok', 'okay', 'okey', 'dale', 'confirmo', 'confirmado', 'confirmar', 'listo', 'de una',
        'nada', 'nada mas', 'solo eso', 'solo con eso', 'eso es todo', 'es todo', 'seria todo',
        'no gracias', 'asi esta bien', 'esta bien', 'suficiente', 'con eso',
        'no nada mas', 'no solo eso', 'no eso es todo', 'nada mas gracias',
        'eso es todo gracias', 'solo eso gracias',
    ];

    /**
     * Respuestas que significan "no quiero agregar más platos" cuando ya hay
     * productos en el carrito. Deben conservar el pedido y avanzar.
     */
    private const NO_MORE_ITEMS_KEYWORDS = [
        'no', 'nada', 'nada mas', 'solo eso', 'solo con eso', 'eso es todo', 'es todo',
        'seria todo', 'no gracias', 'listo', 'ya', 'asi esta bien', 'esta bien',
        'suficiente', 'con eso', 'no nada mas', 'no solo eso', 'no eso es todo',
        'nada mas gracias', 'eso es todo gracias', 'solo eso gracias',
    ];

    private const NUMBER_WORDS = [
        'un' => 1, 'una' => 1, 'uno' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5,
        'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10, 'once' => 11,
        'doce' => 12, 'trece' => 13, 'catorce' => 14, 'quince' => 15,
    ];

    /**
     * Palabras sin valor distintivo al resolver una aclaración de plato:
     * permiten que "el frito" o "a la plancha" se comparen solo por lo que
     * realmente diferencia a una opción de otra.
     */
    private const CLARIFICATION_STOPWORDS = [
        'el', 'la', 'los', 'las', 'un', 'una', 'unos', 'unas', 'de', 'del', 'al',
        'a', 'con', 'y', 'e', 'o', 'u', 'en', 'para', 'por', 'que', 'me', 'mi',
        'quiero', 'quisiera', 'dame', 'favor', 'opcion', 'numero', 'num',
        'plato', 'platos', 'variante', 'esa', 'ese', 'eso', 'esta', 'este',
    ];

    /**
     * Palabras de acompañamiento que no identifican por sí solas un plato.
     * Evitan que "pargo frito con arroz" sume "Arroz marinero" al pedido.
     */
    private const GENERIC_SIDE_WORDS = [
        'arroz', 'patacon', 'patacones', 'toston', 'tostones', 'papa', 'papas', 'ensalada',
        'jugo', 'jugos', 'limonada', 'limonadas', 'torta', 'postre', 'sopa', 'caldo',
        'arepa', 'arepas', 'yuca', 'platano', 'platanos', 'maduro', 'maduros', 'tajada', 'tajadas',
        'queso', 'huevo', 'huevos', 'pan', 'salsa', 'crema', 'gaseosa', 'bebida', 'agua',
        'guarnicion', 'guarniciones', 'acompanamiento', 'acompanamientos', 'verdura', 'verduras',
        'vegetales', 'frijol', 'frijoles', 'lentejas', 'maiz', 'mazorca', 'aguacate',
        'chicharron', 'chicharrones', 'morcilla', 'chorizo', 'costilla', 'costillas',
        'cebolla', 'tomate', 'lechuga', 'limon', 'papas a la francesa',
    ];

    /** Conectores que introducen un acompañamiento: "pargo con arroz y ensalada". */
    private const COMPLEMENT_CONNECTORS = [
        'con', 'y', 'e', 'mas', 'ademas', 'acompanado', 'acompanada', 'acompanados', 'acompanadas',
    ];

    public function __construct(
        private WhatsAppConversationStore $store,
        private OrderCreationService $orders,
        private PaymentMethodsService $payments,
        private WhatsAppIdentityResolver $identities,
        private NominatimGeocoder $geocoder,
        private PaymentProofService $paymentProofs,
        private OrderPricingService $pricing,
    ) {}

    /**
     * @return array{
     *     draft: array,
     *     instruction: string,
     *     summary: ?string,
     *     fallback_text: ?string,
     *     closed_text: ?string,
     *     order: ?Order,
     *     confirmation_text: ?string,
     *     active: bool,
     *     next_field: ?string,
     *     welcome_text: ?string,
     *     menu_text: ?string,
     *     history_text: string,
     *     turns: array
     * }
     */
    public function handle(Restaurant $restaurant, string $recipient, string $message, array $context = [], array $incoming = []): array
    {
        $state = $this->store->get($restaurant->id, $recipient);
        $draft = $state['draft'];

        // Este canal opera solo a domicilio. Convertimos borradores antiguos
        // que hubieran quedado como retiro/mesa para que el resumen y el cierre
        // siempre sean de domicilio.
        if (($draft['order_type'] ?? null) === OrderCreationService::ORDER_TYPE_DINE_IN) {
            $draft['order_type'] = OrderCreationService::ORDER_TYPE_DELIVERY;
        }

        $draft['last_item_change'] = null;
        $draft['last_note_change'] = null;
        $paymentProofRequestedBefore = ! empty($draft['payment_proof_requested']);
        $text = trim($message);

        // Ubicación capturada de forma directa: locationMessage / liveLocation
        // o un enlace/coordenadas de Google Maps en el texto. Cuando llega una
        // ubicación, el texto no se interpreta como dirección, nombre ni plato.
        $incomingLocation = $this->coordinatesFromIncoming($incoming);
        $textCoordinates = $incomingLocation === null ? $this->coordinatesFromText($text) : null;
        $incomingCoordinates = $incomingLocation ?? $textCoordinates;
        $hasIncomingCoordinates = $incomingCoordinates !== null;
        $parsedText = $hasIncomingCoordinates ? '' : $text;
        $normalized = $this->normalize($parsedText);
        $isQuestion = $this->looksLikeQuestion($normalized, $text)
            && ! $this->isConfirmation($normalized)
            && ! $this->isControlReply($normalized)
            && (! $this->hasOrderIntent($normalized) || $this->looksLikeProductDetailQuestion($normalized));
        $noMoreItems = $draft['items'] !== [] && $this->isNoMoreItemsReply($normalized);
        $isFirstContact = $this->isFirstContact($state, $draft);
        $incomingMedia = is_array($incoming['media'] ?? null) ? $incoming['media'] : [];
        $messageType = $incoming['message_type'] ?? null;

        $addressBefore = trim((string) ($draft['customer_address'] ?? ''));
        $products = $this->products($restaurant);
        $combos = $this->combos($restaurant);
        $allProducts = $this->menuProducts($restaurant);
        $zones = $this->zones($restaurant);
        $paymentMethods = $this->paymentMethods($context, $restaurant);
        $paymentProofsEnabled = $restaurant->paymentProofAlertsEnabled();
        $draft['payment_proofs_enabled'] = $paymentProofsEnabled;

        // Identidad persistente: el teléfono resuelto por Evolution (@s.whatsapp.net,
        // senderPn) o el guardado previamente para un JID @lid se usa como dato de
        // contacto por defecto, sin volver a pedirlo.
        $identity = $this->identities->resolve($restaurant, $recipient, $incoming);
        $shouldPersonalizeDraft = $this->hasOrderIntent($normalized)
            || $draft['items'] !== []
            || $draft['order_type'] !== null;

        if ($shouldPersonalizeDraft) {
            $this->applyIdentityDefaults($draft, $identity);
            $this->applyWhatsAppContactFallback($draft, $recipient);
        }

        $itemsSignatureBefore = $this->itemsSignature($draft['items']);

        // Una imagen/documento mientras se espera el comprobante ES el
        // comprobante, sin importar el caption ("Alarma desactivada", etc.).
        $missingBefore = $this->missingFields($draft, $restaurant, $zones, $paymentMethods);

        // "Un pargo frito?" trae signo de interrogación, pero es la respuesta a
        // "¿qué platos quieres?". Si el mensaje nombra un plato real con
        // cantidad/orden, debe agregarse igual y no tratarse solo como duda.
        if ($isQuestion && $this->questionMentionsOrderItem($normalized, $products, $this->firstMissingField($missingBefore))) {
            $isQuestion = false;
        }

        $isReceiptMedia = $paymentProofsEnabled
            && $incomingMedia !== []
            && $this->requiresPaymentProof($draft)
            && $missingBefore === []
            && ! $this->isCompleted($draft);

        $statusResponse = $this->statusQueryResponse($restaurant, $normalized, $draft, $recipient);

        if ($statusResponse !== null) {
            $state['turns'][] = [
                'role' => 'user',
                'content' => $text,
                'at' => now()->toIso8601String(),
            ];
            $state['turns'] = array_slice($state['turns'], -24);
            $this->store->put($restaurant->id, $recipient, $state);

            return [
                'draft' => $draft,
                'instruction' => 'Informa al cliente el estado actual de su pedido.',
                'summary' => null,
                'fallback_text' => $statusResponse,
                'order' => null,
                'confirmation_text' => null,
                'status_response' => $statusResponse,
                'welcome_text' => null,
                'active' => false,
                'next_field' => null,
                'history_text' => $this->historyText($state['turns']),
                'turns' => $state['turns'],
            ];
        }

        // Comprobante enviado después de crear el pedido (ej. tras decir "ya
        // transferí"): se asocia al último pedido del cliente para que aparezca
        // en el panel y pueda validarse, sin crear órdenes nuevas.
        if ($paymentProofsEnabled && $incomingMedia !== [] && ! $isReceiptMedia) {
            $attachedOrder = $this->attachProofToLastOrder($restaurant, $draft, $incomingMedia, $incoming);

            if ($attachedOrder instanceof Order) {
                $state['draft'] = $draft;
                $state['turns'][] = [
                    'role' => 'user',
                    'content' => $text,
                    'at' => now()->toIso8601String(),
                ];
                $state['turns'] = array_slice($state['turns'], -24);
                $this->store->put($restaurant->id, $recipient, $state);

                $ack = 'Recibimos tu comprobante. Tu pedido '.$attachedOrder->order_number.' queda en revisión de pago.';

                return [
                    'draft' => $draft,
                    'instruction' => '',
                    'summary' => null,
                    'fallback_text' => null,
                    'closed_text' => null,
                    'order' => null,
                    'confirmation_text' => $ack,
                    'status_response' => null,
                    'welcome_text' => null,
                    'menu_text' => null,
                    'availability_text' => null,
                    'availability_notice' => null,
                    'handoff_notice' => null,
                    'active' => false,
                    'next_field' => null,
                    'zone_prompt' => null,
                    'zone_names' => [],
                    'pending_question' => false,
                    'map_link' => null,
                    'history_text' => $this->historyText($state['turns']),
                    'turns' => $state['turns'],
                ];
            }
        }

        // Después de crear el pedido, un "ok", "gracias" o "pago confirmado"
        // no debe reabrir el resumen ni volver a pedir validación.
        if ($this->isCompleted($draft) && ! $this->hasOrderIntent($normalized) && ! $this->hasCancelIntent($normalized)) {
            $closedText = $this->closedOrderText($draft, $parsedText, $normalized);

            if ($closedText !== null) {
                $state['turns'][] = [
                    'role' => 'user',
                    'content' => $text,
                    'at' => now()->toIso8601String(),
                ];
                $state['turns'] = array_slice($state['turns'], -24);
                $this->store->put($restaurant->id, $recipient, $state);

                return [
                    'draft' => $draft,
                    'instruction' => '',
                    'summary' => null,
                    'fallback_text' => null,
                    'closed_text' => $closedText,
                    'order' => null,
                    'confirmation_text' => null,
                    'status_response' => null,
                    'welcome_text' => null,
                    'active' => false,
                    'next_field' => null,
                    'history_text' => $this->historyText($state['turns']),
                    'turns' => $state['turns'],
                ];
            }
        }

        $pendingField = null;

        // Disponibilidad del restaurante: pausa rápida, estado cerrado o
        // fuera de horario. Un pedido no debe avanzar ni crear órdenes
        // huérfanas; una consulta general sí se responde pero con aviso.
        $availability = $restaurant->ordersAvailability();
        $ordersAvailable = ($availability['state'] ?? 'open') === 'open';
        $availabilityNotice = $ordersAvailable ? null : (string) ($availability['notice'] ?? '');
        $generalInquiry = $isQuestion
            || ChatMessageNormalizer::isMenuRequest($normalized)
            || ($isFirstContact && ! $this->hasOrderIntent($normalized) && $draft['items'] === []);

        if (! $ordersAvailable && ! $generalInquiry && ! $this->hasCancelIntent($normalized)) {
            $availabilityText = (string) ($availability['message'] ?? 'Por el momento no estamos recibiendo pedidos.');

            // Aunque no se reciban pedidos, una solicitud humana o fuera de lo
            // común se marca para revisión y se avisa al encargado.
            $earlyHandoffReason = $this->handoffReason($normalized);

            if ($earlyHandoffReason !== null) {
                $earlyHandoff = $this->applyHandoff($restaurant, $draft, $earlyHandoffReason, $text);

                if ($earlyHandoff !== null) {
                    $availabilityText = $earlyHandoff."\n".$availabilityText;
                }
            }

            $state['draft'] = $draft;
            $state['turns'][] = [
                'role' => 'user',
                'content' => $text,
                'at' => now()->toIso8601String(),
            ];
            $state['turns'] = array_slice($state['turns'], -24);
            $this->store->put($restaurant->id, $recipient, $state);

            return [
                'draft' => $draft,
                'instruction' => '',
                'summary' => null,
                'fallback_text' => null,
                'closed_text' => null,
                'order' => null,
                'confirmation_text' => null,
                'status_response' => null,
                'welcome_text' => null,
                'menu_text' => null,
                'availability_text' => $availabilityText,
                'availability_notice' => null,
                'handoff_notice' => null,
                'active' => $this->isActiveDraft($draft) && ! $this->isCompleted($draft),
                'next_field' => null,
                'zone_prompt' => null,
                'zone_names' => [],
                'pending_question' => false,
                'map_link' => null,
                'history_text' => $this->historyText($state['turns']),
                'turns' => $state['turns'],
            ];
        }

        // Ayuda breve para clientes que no entienden cómo pedir o cómo usar el
        // enlace de ubicación. No muta el borrador ni pierde el pedido en curso.
        if ($this->isHelpRequest($normalized) && ! $this->hasCancelIntent($normalized)) {
            $helpText = $this->helpText($draft);

            $state['draft'] = $draft;
            $state['turns'][] = [
                'role' => 'user',
                'content' => $text,
                'at' => now()->toIso8601String(),
            ];
            $state['turns'] = array_slice($state['turns'], -24);
            $this->store->put($restaurant->id, $recipient, $state);

            return [
                'draft' => $draft,
                'instruction' => '',
                'summary' => null,
                'fallback_text' => $helpText,
                'closed_text' => null,
                'order' => null,
                'confirmation_text' => null,
                'status_response' => $helpText,
                'welcome_text' => null,
                'menu_text' => null,
                'availability_text' => null,
                'availability_notice' => null,
                'handoff_notice' => null,
                'active' => $this->isActiveDraft($draft) && ! $this->isCompleted($draft),
                'next_field' => null,
                'zone_prompt' => null,
                'zone_names' => [],
                'pending_question' => false,
                'map_link' => null,
                'history_text' => $this->historyText($state['turns']),
                'turns' => $state['turns'],
            ];
        }

        // Petición explícita de humano (o solicitud fuera de lo común): se
        // marca el pedido para revisión y se avisa al encargado sin bloquear el
        // resto del flujo.
        $handoffNotice = null;
        $handoffReason = $this->handoffReason($normalized);

        if ($handoffReason !== null && ! $this->hasCancelIntent($normalized)) {
            $handoffNotice = $this->applyHandoff($restaurant, $draft, $handoffReason, $text);
        }

        // Un nombre de plato suelto después de elegir el primero no se agrega
        // en silencio: se confirma antes de tocarlo. El cliente pudo escribir
        // solo el nombre sin indicar si quería otra unidad o si era un dato
        // del flujo.
        $pendingItemResponse = $this->handlePendingItemConfirmation(
            $restaurant,
            $recipient,
            $state,
            $draft,
            $text,
            $normalized,
            $products,
            $isReceiptMedia,
        );

        if ($pendingItemResponse !== null) {
            return $pendingItemResponse;
        }

        // Pedidos escritos en varias líneas ("1 pargo\n1 limonada"): cada
        // línea es un ítem independiente. Los ítems claros se agregan y solo
        // se pide aclarar el que resulte ambiguo, conservando el resto.
        $multilineParsed = false;
        $resolvedClarificationId = null;
        $pendingFieldBeforeMessage = $this->firstMissingField($missingBefore);

        if (
            empty($draft['pending_clarification'])
            && ! $isReceiptMedia
            && ! $isQuestion
            && ! $this->hasCancelIntent($normalized)
            && ! $this->hasItemEditIntent($normalized)
            && ($draft['last_order'] === null || ! $this->hasOrderIntent($normalized))
        ) {
            $orderLines = $this->multilineOrderLines($parsedText, $products, $combos);
            $multilineEntries = $orderLines === []
                ? []
                : $this->multilineOrderEntries($orderLines, $products, $combos, $pendingFieldBeforeMessage, $draft);

            if ($multilineEntries !== []) {
                $addedAny = false;
                $ambiguousEntry = null;

                foreach ($multilineEntries as $entry) {
                    if ($entry['candidates'] !== []) {
                        $ambiguousEntry ??= $entry;

                        continue;
                    }

                    $signatureBefore = $this->itemsSignature($draft['items']);
                    $this->applyItems($draft, $entry['normalized'], $products, $restaurant, true);
                    $this->applyCombos($draft, $entry['normalized'], $combos, $restaurant, true);

                    if ($this->itemsSignature($draft['items']) !== $signatureBefore) {
                        $addedAny = true;
                    }
                }

                if ($addedAny) {
                    $draft['order_type'] = OrderCreationService::ORDER_TYPE_DELIVERY;
                    $draft['idempotency_key'] ??= 'wa-ai-'.$restaurant->id.'-'.Str::uuid();
                }

                if ($ambiguousEntry !== null) {
                    $draft['pending_clarification'] = array_map(
                        static fn (Product $product): array => ['id' => (int) $product->id, 'name' => (string) $product->name],
                        $ambiguousEntry['candidates'],
                    );
                    $draft['clarification_attempts'] = 0;

                    $reply = $this->clarificationText($ambiguousEntry['candidates']);

                    if ($addedAny) {
                        $reply = "Anoté los demás productos.\n".$reply;
                    }

                    return $this->clarificationResponse(
                        $restaurant,
                        $recipient,
                        $state,
                        $draft,
                        $text,
                        $reply,
                        $handoffNotice,
                    );
                }

                $multilineParsed = true;
                $pendingField = $pendingFieldBeforeMessage;
            }
        }

        if (! $multilineParsed) {
            // Ambigüedad de plato o variante. Si ya hay una aclaración pendiente,
            // primero intentamos resolverla contra las opciones que se ofrecieron
            // (número, ordinal, abreviatura o parte distintiva del nombre). Solo si
            // no logra emparejarse con una única opción se vuelve a preguntar. Si
            // no hay pendiente, se detecta una nueva ambigüedad sobre el menú.
            $pendingClarification = is_array($draft['pending_clarification'] ?? null)
                ? $draft['pending_clarification']
                : [];

            $isClarificationAnswer = $pendingClarification !== []
                && ! $isQuestion
                && ! $isReceiptMedia
                && ! $this->hasCancelIntent($normalized);

            if ($isClarificationAnswer) {
                $resolved = $this->resolvePendingClarification($normalized, $pendingClarification, $products);

                if ($resolved !== null) {
                    // La respuesta apunta sin ambigüedad a una de las opciones:
                    // se agrega el plato correcto y se limpia la aclaración.
                    $this->addItem($draft, $resolved['product'], $resolved['quantity']);
                    $draft['pending_clarification'] = null;
                    $draft['clarification_attempts'] = 0;
                    $draft['idempotency_key'] ??= 'wa-ai-'.$restaurant->id.'-'.Str::uuid();
                    $resolvedClarificationId = (int) $resolved['product']->id;
                } else {
                    $pendingProducts = $this->pendingClarificationProducts($pendingClarification, $products);

                    if ($pendingProducts === []) {
                        // La aclaración quedó obsoleta (el plato ya no existe).
                        $draft['pending_clarification'] = null;
                        $draft['clarification_attempts'] = 0;
                    } else {
                        $attempts = (int) ($draft['clarification_attempts'] ?? 0) + 1;
                        $draft['clarification_attempts'] = $attempts;

                        if ($attempts >= 2) {
                            // El cliente insiste sin aclarar: se pasa al encargado.
                            $escalated = $this->applyHandoff($restaurant, $draft, 'No se logró aclarar el plato solicitado.', $text);
                            $draft['pending_clarification'] = null;
                            $draft['clarification_attempts'] = 0;

                            return $this->clarificationResponse(
                                $restaurant,
                                $recipient,
                                $state,
                                $draft,
                                $text,
                                $escalated ?? 'Dejo tu caso en revisión en el restaurante.',
                                null,
                                false,
                            );
                        }

                        // Sigue ambigua o no coincide con las opciones: se repite
                        // la misma pregunta con las mismas opciones.
                        return $this->clarificationResponse(
                            $restaurant,
                            $recipient,
                            $state,
                            $draft,
                            $text,
                            $this->clarificationText($pendingProducts),
                            $handoffNotice,
                        );
                    }
                }
            }

            if ($resolvedClarificationId === null) {
                // Ambigüedad de plato o variante: preguntar cuál corresponde antes
                // de agregar algo que no está claro, sin inventar ni reiniciar.
                $clarificationCandidates = $this->clarificationCandidates($normalized, $products, $missingBefore, $isQuestion, $isReceiptMedia);

                if ($clarificationCandidates !== []) {
                    $attempts = (int) ($draft['clarification_attempts'] ?? 0);

                    if ($attempts >= 2) {
                        // El cliente insiste sin aclarar: se pasa al encargado.
                        $escalated = $this->applyHandoff($restaurant, $draft, 'No se logró aclarar el plato solicitado.', $text);
                        $draft['pending_clarification'] = null;
                        $draft['clarification_attempts'] = 0;

                        return $this->clarificationResponse(
                            $restaurant,
                            $recipient,
                            $state,
                            $draft,
                            $text,
                            $escalated ?? 'Dejo tu caso en revisión en el restaurante.',
                            null,
                            false,
                        );
                    }

                    $draft['clarification_attempts'] = 0;
                    $draft['pending_clarification'] = array_map(
                        static fn (Product $product): array => ['id' => (int) $product->id, 'name' => (string) $product->name],
                        $clarificationCandidates,
                    );

                    return $this->clarificationResponse(
                        $restaurant,
                        $recipient,
                        $state,
                        $draft,
                        $text,
                        $this->clarificationText($clarificationCandidates),
                        $handoffNotice,
                    );
                }

                // Sin ambigüedad, se limpia cualquier aclaración previa.
                $draft['clarification_attempts'] = 0;
                $draft['pending_clarification'] = null;
            }

            // El cliente ya tiene platos en el borrador y escribe únicamente el
            // nombre de otro plato, sin cantidad ni conector claro ("torta de
            // chocolate"). No se agrega ni se avanza: se pide confirmación.
            if (
                $resolvedClarificationId === null
                && $draft['items'] !== []
                && ! $isReceiptMedia
                && ! $isQuestion
                && ! $noMoreItems
                && ! $this->hasCancelIntent($normalized)
                && ! $this->hasItemEditIntent($normalized)
            ) {
                $bareProduct = $this->bareProductNameMatch($normalized, $products);

                if ($bareProduct !== null) {
                    $draft['pending_item_confirmation'] = [
                        'product_id' => (int) $bareProduct->id,
                        'name' => (string) $bareProduct->name,
                        'quantity' => 1,
                    ];

                    return $this->clarificationResponse(
                        $restaurant,
                        $recipient,
                        $state,
                        $draft,
                        $text,
                        $this->itemConfirmationText($bareProduct),
                        $handoffNotice,
                        false,
                    );
                }
            }
        }

        if ($isReceiptMedia) {
            // El caption de la imagen/documento no debe interpretarse como
            // plato, dirección, nombre ni como cancelación: lo que importa es
            // que llegó el comprobante.
        } elseif ($this->hasCancelIntent($normalized)) {
            $draft = $this->store->emptyDraft();
            $draft['last_error'] = 'Pedido cancelado por el cliente.';
        } else {
            if ($draft['last_order'] !== null && $this->hasOrderIntent($normalized)) {
                $draft = $this->store->emptyDraft();
            }

            if ($draft['idempotency_key'] === null && $this->hasOrderIntent($normalized)) {
                $draft['idempotency_key'] = 'wa-ai-'.$restaurant->id.'-'.Str::uuid();
            }

            $pendingField = $this->firstMissingField(
                $this->missingFields($draft, $restaurant, $zones, $paymentMethods)
            );

            // Si el cliente pide quitar o cambiar un plato del borrador, debe
            // procesarse como edición y no como una respuesta al siguiente dato.
            $itemEditIntent = $draft['items'] !== [] && $this->hasItemEditIntent($normalized);

            // Si el cliente está respondiendo al dato que se le acaba de pedir,
            // actualizamos ese campo con su respuesta y reconocemos solo datos
            // explícitos del mismo turno. No se vuelve a detectar platos, así
            // una dirección no se interpreta como un producto nuevo.
            if ($multilineParsed) {
                // Los ítems de cada línea ya se procesaron arriba; solo se
                // sincroniza el tipo de entrega y los datos explícitos.
                $this->applyOrderType($draft, $normalized, $restaurant, $zones);
                $this->applyPayment($draft, $normalized, $paymentMethods);
                $this->applyNotes($draft, $normalized, $products);
            } elseif ($noMoreItems) {
                // El cliente ya no quiere agregar más platos: conservamos el
                // carrito y avanzamos al tipo de entrega o a los datos que
                // falten, sin reiniciar ni volver a pedir el menú.
            } elseif ($isQuestion) {
                // Pregunta intermedia: no mutamos el borrador. La IA responde
                // con el contexto del restaurante y retoma el pedido.
            } elseif ($resolvedClarificationId === null && ! $itemEditIntent && $this->isCustomerField($pendingField) && $this->isDirectAnswer($normalized, $pendingField) && ! $this->requestsMoreItems($normalized, $products)) {
                if ($this->isDeliveryDetailsContext($draft, $pendingField)) {
                    $this->applyDeliveryDetails($draft, $parsedText, $normalized, $recipient, $zones, $pendingField, $products);
                    $this->applyPayment($draft, $normalized, $paymentMethods);
                    $this->applyNotes($draft, $normalized, $products);
                    $this->applyOrderType($draft, $normalized, $restaurant, $zones, true);
                } else {
                    $this->applyPendingAnswer($draft, $pendingField, $parsedText, $normalized, $recipient, $zones, $paymentMethods, $products);
                    $this->applyCustomer($draft, $normalized, $recipient);
                    $this->applyPayment($draft, $normalized, $paymentMethods);
                    $this->applyNotes($draft, $normalized, $products);
                    $this->applyOrderType($draft, $normalized, $restaurant, $zones, true);
                }
            } else {
                $editedProductIds = $this->applyItemEdits($draft, $normalized, $products);

                if ($resolvedClarificationId !== null) {
                    $editedProductIds[] = $resolvedClarificationId;
                }

                $this->applyItems($draft, $normalized, $products, $restaurant, $pendingField === 'items', $editedProductIds);
                $this->applyCombos($draft, $normalized, $combos, $restaurant, $pendingField === 'items');
                $this->applyOrderType($draft, $normalized, $restaurant, $zones);
                $this->applyCustomer($draft, $normalized, $recipient);
                $this->applyPayment($draft, $normalized, $paymentMethods);
                $this->applyNotes($draft, $normalized, $products);
            }

            // El cliente siempre puede corregir un dato ya guardado ("me llamo
            // Pedro", "cambia la dirección a ...", "mi teléfono es ...").
            if (! $isQuestion) {
                $this->applyExplicitCorrections($draft, $parsedText, $normalized, $zones, $products);
            }

            if ($draft['idempotency_key'] === null && $draft['items'] !== []) {
                $draft['idempotency_key'] = 'wa-ai-'.$restaurant->id.'-'.Str::uuid();
            }
        }

        // Guarda las coordenadas directas aunque el mensaje haya provocado un
        // reinicio del borrador. Nunca sobrescribe con valores inválidos.
        if ($hasIncomingCoordinates) {
            $draft['delivery_latitude'] = $incomingCoordinates['latitude'];
            $draft['delivery_longitude'] = $incomingCoordinates['longitude'];

            if (trim((string) ($draft['delivery_reference'] ?? '')) === '') {
                $draft['delivery_reference'] = $incomingLocation !== null
                    ? 'Ubicación compartida por WhatsApp'
                    : 'Ubicación desde enlace de Google Maps';
            }

            // Un pin de ubicación debe resolver la zona y la referencia sin
            // obligar al cliente a escribirla ni a elegirla manualmente.
            $this->autoDetectZoneFromCoordinates($restaurant, $draft, $zones, $incomingLocation !== null);
        }

        $this->applyZone($draft, $normalized, $zones, $pendingField === 'zone');

        // Autocompletado de ubicación desde una referencia textual. Si el
        // cliente envió un pin (locationMessage/liveLocationMessage) ya se
        // guardó arriba y se respeta con prioridad exacta.
        $this->applyLocationAutocomplete(
            $restaurant,
            $draft,
            $parsedText,
            $normalized,
            $zones,
            $addressBefore,
            $hasIncomingCoordinates,
            $isQuestion,
            $pendingField,
        );

        // Si ya hay coordenadas guardadas (pin, enlace de mapas o mini mapa),
        // la dirección queda satisfecha: la usamos como referencia para no
        // volver a pedir ubicación ni dirección.
        $this->ensureAddressFromSavedLocation($draft);

        if ($this->hasOrderIntent($normalized) || $draft['items'] !== [] || $draft['order_type'] !== null) {
            $this->applyIdentityDefaults($draft, $identity);
            $this->applyWhatsAppContactFallback($draft, $recipient);
        }

        $this->rememberIdentity($restaurant, $identity, $draft);

        $itemsChanged = $this->itemsSignature($draft['items']) !== $itemsSignatureBefore;

        if ($draft['items'] !== [] || $draft['order_type'] !== null) {
            $draft['order_type'] = OrderCreationService::ORDER_TYPE_DELIVERY;
        }

        $this->recalculate($draft, $restaurant, $products, $zones, $combos);

        $missing = $this->missingFields($draft, $restaurant, $zones, $paymentMethods);
        $draft['status'] = $this->status($draft, $missing);
        $draft['awaiting_name'] = $this->firstMissingField($missing) === 'name';

        $availabilityText = null;

        if (! $isReceiptMedia) {
            $availabilityText = $this->availabilityBlockText($draft, $normalized, $allProducts, $pendingField, $itemsChanged, $isQuestion, $combos);
        }

        // Registra el comprobante recibido por imagen/documento. Si la descarga
        // del binario falla, queda como pendiente de revisión y el pedido se
        // crea igual: el comprobante nunca debe tumbar el cierre del pedido.
        if ($isReceiptMedia) {
            $draft['payment_proof'] = $this->registerPaymentProof($draft, $incomingMedia, $incoming, $restaurant);
            $draft['payment_proof_requested'] = true;
        }

        // El cliente pidió efectivo pero el restaurante no lo recibe: no se
        // crea el pedido y se le ofrece la alternativa real de pago.
        $cashUnavailable = $draft['items'] !== []
            && ! empty($draft['cash_requested'])
            && ! $this->paymentMethodEnabled('efectivo', $paymentMethods);

        $order = null;
        $confirmationText = null;
        $requiresPaymentProof = $paymentProofsEnabled && $this->requiresPaymentProof($draft);
        $paymentReported = $this->reportsPaymentProof($normalized, $draft);
        $confirmationGiven = $this->isConfirmation($normalized);
        $pendingFieldBefore = $this->firstMissingField($missingBefore);
        $pendingFieldAnswered = $pendingFieldBefore !== null
            && ! in_array($pendingFieldBefore, $missing, true);
        $choiceRequired = ! empty($draft['confirmation_choice_required']);
        $choiceYes = $choiceRequired && $this->isConfirmationChoiceYes($normalized, $confirmationGiven);
        $choiceNo = $choiceRequired && ! $choiceYes && $this->isConfirmationChoiceNo($normalized);
        $choicePending = false;

        if ($choiceYes) {
            $draft['confirmation_choice_required'] = false;
            $confirmationGiven = true;
        } elseif ($choiceNo) {
            $draft['confirmation_choice_required'] = false;
            $confirmationGiven = false;
            $confirmationText = 'Entendido, no envié el pedido. Dime qué quieres cambiar y lo corregimos antes de confirmar.';
        } elseif ($choiceRequired) {
            if ($itemsChanged || $pendingFieldAnswered || $this->hasCancelIntent($normalized)) {
                $draft['confirmation_choice_required'] = false;
            } else {
                $choicePending = true;
                $confirmationGiven = false;
                $confirmationText = $this->confirmationChoicePrompt();
            }
        } elseif (
            ! $isQuestion
            && ! $isReceiptMedia
            && ! $requiresPaymentProof
            && $missing === []
            && ! $this->isCompleted($draft)
            && ! $itemsChanged
            && ! $pendingFieldAnswered
            && ! $this->hasCancelIntent($normalized)
            && ChatMessageNormalizer::isUncertain($normalized)
        ) {
            $draft['confirmation_choice_required'] = true;
            $confirmationGiven = false;
            $confirmationText = $this->confirmationChoicePrompt();
        }

        // Antes de crear el pedido definitivo se muestra un resumen breve y se
        // pide una confirmaci��n expl��cita ("S��"). Aplica a los cierres que no
        // dependen de un comprobante de pago (p. ej. efectivo o retiro).
        if (! $requiresPaymentProof && $missing === [] && ! $this->isCompleted($draft)) {
            $draft['confirmation_required'] = true;
        }

        $canCreateOrder = ! $isQuestion
            && $availabilityText === null
            && $ordersAvailable
            && $missing === []
            && ! $this->isCompleted($draft)
            && ! $cashUnavailable
            && ! $choicePending
            && ! $choiceNo
            && ($requiresPaymentProof
                ? ($paymentProofRequestedBefore && $paymentReported)
                : $confirmationGiven);

        if ($requiresPaymentProof && $missing === [] && ! $this->isCompleted($draft)) {
            $draft['payment_proof_requested'] = true;
        }

        if ($canCreateOrder) {
            $orderPayload = $this->orderCreationPayload($restaurant, $draft);

            try {
                $order = $this->createOrder($restaurant, $draft, $orderPayload);
                $confirmationText = $this->confirmationText($order, $draft);
                $draft = $this->completedDraft($order);
            } catch (ValidationException $e) {
                $draft['last_error'] = collect($e->errors())->flatten()->filter()->implode(' ');
                Log::error('WhatsApp: el pedido fue rechazado por validación al cerrar el pago.', [
                    'restaurant_id' => $restaurant->id,
                    'payment_method' => $draft['payment_method'] ?? null,
                    'message_type' => $messageType,
                    'incoming_media' => $incomingMedia,
                    'draft_order' => $draft,
                    'order_payload' => $orderPayload,
                    'exception' => $e,
                ]);
                $confirmationText = 'No se pudo crear el pedido: '.$draft['last_error'];
            } catch (\Throwable $e) {
                report($e);
                Log::error('WhatsApp: fallo inesperado al crear el pedido.', [
                    'restaurant_id' => $restaurant->id,
                    'payment_method' => $draft['payment_method'] ?? null,
                    'message_type' => $messageType,
                    'incoming_media' => $incomingMedia,
                    'draft_order' => $draft,
                    'order_payload' => $orderPayload,
                    'exception_class' => $e::class,
                    'exception_message' => $e->getMessage(),
                    'exception_trace' => $e->getTraceAsString(),
                    'exception' => $e,
                ]);
                $draft['last_error'] = 'No se pudo crear el pedido. Inténtalo de nuevo.';
                $confirmationText = $draft['last_error'];
            }
        }

        if ($cashUnavailable) {
            $confirmationText = $this->cashUnavailableText($context, $paymentMethods, $restaurant);
        }

        // La intención de pago en efectivo solo aplica al turno que la expresó.
        $draft['cash_requested'] = false;

        $mapLink = $this->mapLinkForDraft($restaurant, $recipient, $draft, $missing);

        if ($mapLink !== null) {
            // No repetir el mismo enlace en turnos posteriores.
            $draft['location_link_sent'] = true;
        }

        $instruction = $order instanceof Order
            ? 'Confirma al cliente que su pedido quedó registrado y comparte el número y el detalle.'
            : $this->nextInstruction($draft, $restaurant, $zones, $paymentMethods, $missing, $mapLink, $isQuestion);

        // Solo se arma el resumen final cuando ya están todos los datos reales.
        // Mientras falten campos, no se expone un resumen que pueda dar a
        // entender que el pedido está listo o que se asumieron datos.
        $summary = $missing === [] ? $this->summary($draft, $restaurant, $context, $mapLink) : null;

        $active = $this->isActiveDraft($draft) && ! $this->isCompleted($draft);

        // Permite al responder distinguir si el mensaje realmente respondió el
        // dato que estaba pendiente. Si no lo respondió y trae intención de
        // pedido, la conversación no debe quedarse repitiendo el mismo prompt:
        // debe dejar que la IA aclare o responda.
        $welcomeText = null;
        $isGreeting = $this->isGreeting($normalized);

        if (
            ($isFirstContact || $isGreeting)
            && ! $hasIncomingCoordinates
            && (bool) config('services.ai.first_contact_greeting', true)
            && ! $this->isActiveDraft($draft)
            && ! $this->hasOrderIntent($normalized)
            && ! $this->looksLikeProductDetailQuestion($normalized)
            && ! $this->hasCancelIntent($normalized)
            && $draft['items'] === []
        ) {
            $welcomeText = $this->welcomeText($restaurant, $context);
        }

        $menuText = null;

        if (
            $welcomeText === null
            && ! $isReceiptMedia
            && $draft['items'] === []
            && ! $this->isActiveDraft($draft)
            && ! $this->isCompleted($draft)
            && $this->wantsMenuOrder($normalized)
        ) {
            $menuText = $this->menuText($this->menuProducts($restaurant), $combos, $this->restaurantContactPhone($restaurant));
        }

        $state['draft'] = $draft;
        $state['turns'][] = [
            'role' => 'user',
            'content' => $text,
            'at' => now()->toIso8601String(),
        ];
        $state['turns'] = array_slice($state['turns'], -24);
        $this->store->put($restaurant->id, $recipient, $state);

        $fallbackText = $active || ($this->isControlReply($normalized) && ! $this->isCompleted($draft))
            ? $this->fallbackText($draft, $summary, $zones, $paymentMethods, $missing, $itemsChanged, $mapLink, $confirmationGiven)
            : null;

        if ($handoffNotice !== null) {
            $fallbackText = $fallbackText === null ? null : $handoffNotice."\n".$fallbackText;
            $welcomeText = $welcomeText === null ? null : $handoffNotice."\n".$welcomeText;
            $menuText = $menuText === null ? null : $handoffNotice."\n".$menuText;
            $availabilityText = $availabilityText === null ? null : $handoffNotice."\n".$availabilityText;
        }

        if ($availabilityNotice !== null) {
            $fallbackText = $this->prependAvailabilityNotice($fallbackText, $availabilityNotice);
            $welcomeText = $this->prependAvailabilityNotice($welcomeText, $availabilityNotice);
            $menuText = $this->prependAvailabilityNotice($menuText, $availabilityNotice);
            $availabilityText = $this->prependAvailabilityNotice($availabilityText, $availabilityNotice);
        }

        $zonePrompt = $this->zoneSelectionBlock($missing, $zones);

        return [
            'draft' => $draft,
            'instruction' => $instruction,
            'summary' => $summary,
            'fallback_text' => $fallbackText,
            'closed_text' => null,
            'order' => $order,
            'confirmation_text' => $confirmationText,
            'status_response' => null,
            'welcome_text' => $welcomeText,
            'menu_text' => $menuText,
            'availability_text' => $availabilityText,
            'availability_notice' => $availabilityNotice,
            'handoff_notice' => $handoffNotice,
            'active' => $active,
            'next_field' => $active ? $this->firstMissingField($missing) : null,
            'zone_prompt' => $zonePrompt,
            'zone_names' => $zonePrompt === null ? [] : array_values(array_filter(array_map(
                static fn ($zone): string => trim((string) $zone->name),
                $zones
            ))),
            'pending_question' => $isQuestion,
            'pending_field_before' => $pendingFieldBefore,
            'pending_field_answered' => $pendingFieldAnswered,
            'needs_human' => (bool) ($draft['needs_human'] ?? false),
            'order_intent' => $this->hasOrderIntent($normalized),
            'items_changed' => $itemsChanged,
            'map_link' => $mapLink,
            'history_text' => $this->historyText($state['turns']),
            'turns' => $state['turns'],
        ];
    }

    public function recordAssistant(int $restaurantId, string $recipient, string $text): void
    {
        if (trim($text) === '') {
            return;
        }

        $this->store->appendTurn($restaurantId, $recipient, 'assistant', trim($text));
    }

    public function hasAssistantReply(int $restaurantId, string $recipient): bool
    {
        $state = $this->store->get($restaurantId, $recipient);

        foreach ($state['turns'] ?? [] as $turn) {
            if (($turn['role'] ?? null) === 'assistant' && trim((string) ($turn['content'] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    public function replaceLastAssistantTurnContent(int $restaurantId, string $recipient, string $expected, string $replacement): void
    {
        $state = $this->store->get($restaurantId, $recipient);
        $turns = $state['turns'] ?? [];

        for ($index = count($turns) - 1; $index >= 0; $index--) {
            if (($turns[$index]['role'] ?? null) !== 'assistant') {
                continue;
            }

            if (trim((string) ($turns[$index]['content'] ?? '')) !== trim($expected)) {
                return;
            }

            $turns[$index]['content'] = trim($replacement);
            $state['turns'] = $turns;
            $this->store->put($restaurantId, $recipient, $state);

            return;
        }
    }

    /**
     * Genera el siguiente mensaje del flujo cuando la ubicación ya quedó
     * guardada desde el enlace. No vuelve a pedir dirección y, si falta, pide el
     * nombre. No registra un turno de usuario porque no hubo un mensaje entrante.
     */
    public function promptAfterLocationSaved(Restaurant $restaurant, string $recipient, array $context = []): ?string
    {
        $state = $this->store->get($restaurant->id, $recipient);
        $draft = $state['draft'];

        if (($draft['items'] ?? []) === []) {
            return null;
        }

        $this->ensureAddressFromSavedLocation($draft);

        $products = $this->products($restaurant);
        $combos = $this->combos($restaurant);
        $zones = $this->zones($restaurant);
        $paymentMethods = $this->paymentMethods($context, $restaurant);

        $this->recalculate($draft, $restaurant, $products, $zones, $combos);

        $missing = $this->missingFields($draft, $restaurant, $zones, $paymentMethods);
        $draft['status'] = $this->status($draft, $missing);

        $state['draft'] = $draft;
        $this->store->put($restaurant->id, $recipient, $state);

        if ($missing === []) {
            return null;
        }

        $mapLink = $this->mapLinkForDraft($restaurant, $recipient, $draft, $missing);
        $text = $this->fallbackText($draft, null, $zones, $paymentMethods, $missing, false, $mapLink, false);

        return trim($text) === '' ? null : $text;
    }

    /**
     * Cuando hay coordenadas guardadas no hace falta dirección escrita: se usa
     * la referencia del mapa (o una etiqueta clara) para completar el pedido.
     */
    private function ensureAddressFromSavedLocation(array &$draft): void
    {
        if (($draft['order_type'] ?? null) !== OrderCreationService::ORDER_TYPE_DELIVERY) {
            return;
        }

        if (! $this->hasDeliveryCoordinates($draft)) {
            return;
        }

        if (trim((string) ($draft['customer_address'] ?? '')) !== '') {
            return;
        }

        $reference = trim((string) ($draft['delivery_reference'] ?? ''));

        $draft['customer_address'] = $reference !== '' ? $reference : 'Ubicación compartida por el cliente';
        $draft['customer_address_auto'] = true;
    }

    /**
     * Sincroniza una confirmación de pago hecha por el vendedor para que el
     * asistente no contradiga el estado real al retomar la conversación.
     */
    public function syncHumanPaymentConfirmation(Restaurant $restaurant, string $recipient, string $message): bool
    {
        if (! $this->indicatesPaymentConfirmation($message)) {
            return false;
        }

        $state = $this->store->get($restaurant->id, $recipient);
        $draft = $state['draft'];
        $order = null;
        $orderId = $draft['last_order']['id'] ?? null;

        if (is_numeric($orderId)) {
            $order = Order::query()
                ->where('restaurant_id', $restaurant->id)
                ->find((int) $orderId);
        }

        if ($order === null) {
            $phone = preg_replace('/\D+/', '', $recipient) ?? '';

            if ($phone !== '') {
                $order = Order::query()
                    ->where('restaurant_id', $restaurant->id)
                    ->where('customer_phone', $phone)
                    ->latest('id')
                    ->first();
            }
        }

        $hasDraftContext = $order instanceof Order
            || (is_array($draft['items'] ?? null) && $draft['items'] !== [])
            || ! empty($draft['last_order'])
            || ! empty($draft['payment_method']);

        if (! $hasDraftContext) {
            return false;
        }

        $draft['payment_confirmed'] = true;

        if ($order instanceof Order) {
            $updates = ['payment_status' => 'paid'];

            if ($order->paid_at === null) {
                $updates['paid_at'] = now();
            }

            $order->update($updates);

            $draft['last_order'] = array_merge((array) ($draft['last_order'] ?? []), [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'payment_status' => $order->payment_status,
            ]);
        }

        $state['draft'] = $draft;
        $this->store->put($restaurant->id, $recipient, $state);

        return true;
    }

    private function isFirstContact(array $state, array $draft): bool
    {
        return ($state['turns'] ?? []) === []
            && ! $this->isActiveDraft($draft)
            && ! $this->isCompleted($draft);
    }

    private function statusQueryResponse(Restaurant $restaurant, string $normalized, array $draft, string $recipient = ''): ?string
    {
        $explicit = false;
        $reference = $this->extractOrderReference($normalized, $draft, $explicit);

        // Sin código en el mensaje: si es una consulta de estado, buscamos el
        // pedido activo más reciente del mismo teléfono. Así el cliente no
        // necesita recordar ni escribir el número de pedido.
        if ($reference === null) {
            if (! $this->containsAny($normalized, self::STATUS_QUERY_KEYWORDS)) {
                return null;
            }

            $phone = $this->phoneFromRecipient($recipient);

            if ($phone === null) {
                return null;
            }

            $order = $this->latestActiveOrderForPhone($restaurant, $phone);

            if (! $order instanceof Order) {
                // Si hay un borrador en curso, dejamos que el flujo normal
                // siga pidiendo los datos que falten.
                return $this->isActiveDraft($draft)
                    ? null
                    : 'No encontré un pedido activo asociado a este número.';
            }

            return $this->statusText($order);
        }

        $order = Order::query()
            ->with(['items', 'zone', 'table'])
            ->where('restaurant_id', $restaurant->id)
            ->where(function ($query) use ($reference) {
                $query->where('tracking_token', $reference)
                    ->orWhere('order_number', $reference)
                    ->orWhere('order_number', strtoupper($reference));
            })
            ->latest()
            ->first();

        if (! $order instanceof Order) {
            if ($explicit) {
                return 'No encontré un pedido con el código '.$reference.' en este restaurante.';
            }

            // La referencia vino de la memoria de la conversación pero el
            // pedido ya no está disponible; probamos por teléfono.
            $phone = $this->phoneFromRecipient($recipient);

            if ($phone !== null) {
                $order = $this->latestActiveOrderForPhone($restaurant, $phone);

                if ($order instanceof Order) {
                    return $this->statusText($order);
                }
            }

            return null;
        }

        return $this->statusText($order);
    }

    private function latestActiveOrderForPhone(Restaurant $restaurant, string $phone): ?Order
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            return null;
        }

        $variants = [];
        $aliases = [$digits];

        if (strlen($digits) > 10) {
            $aliases[] = substr($digits, -10);
        }

        foreach ($aliases as $alias) {
            $variants[] = $alias;
            $variants[] = '+'.$alias;
            $variants[] = $alias.'@s.whatsapp.net';
            $variants[] = $alias.'@c.us';
        }

        return Order::query()
            ->with(['items', 'zone', 'table'])
            ->where('restaurant_id', $restaurant->id)
            ->whereNotIn('status', ['cancelled', 'delivered', 'completed'])
            ->whereIn('customer_phone', array_values(array_unique($variants)))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    private function extractOrderReference(string $normalized, array $draft, bool &$explicit = false): ?string
    {
        $explicit = false;

        if (preg_match('/\b(p\d{6}-[a-z0-9]{5})\b/i', $normalized, $match) === 1) {
            $explicit = true;

            return strtoupper($match[1]);
        }

        if (preg_match('/\b([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\b/i', $normalized, $match) === 1) {
            $explicit = true;

            return strtolower($match[1]);
        }

        if (preg_match('/\b(?:pedido|codigo|referencia)\s+([a-z0-9-]{5,40})\b/i', $normalized, $match) === 1) {
            $candidate = trim($match[1]);

            if (
                preg_match('/\d/', $candidate) === 1
                && ! in_array($candidate, ['del', 'de', 'la', 'el', 'en', 'esta', 'estado'], true)
            ) {
                $explicit = true;

                return $candidate;
            }
        }

        if ($this->containsAny($normalized, self::STATUS_QUERY_KEYWORDS)) {
            $lastOrder = is_array($draft['last_order'] ?? null) ? $draft['last_order'] : [];
            $reference = trim((string) ($lastOrder['order_number'] ?? $lastOrder['tracking_token'] ?? ''));

            if ($reference !== '') {
                return $reference;
            }
        }

        return null;
    }

    private function statusText(Order $order): string
    {
        $lines = [
            'Pedido '.$order->order_number,
            'Estado: '.ucfirst($this->statusLabel((string) $order->status)),
        ];

        $items = $order->items
            ->map(fn ($item) => $item->quantity.' x '.$item->product_name)
            ->implode(', ');

        if ($items !== '') {
            $lines[] = 'Detalle: '.$items;
        }

        $lines[] = 'Total: '.$this->formatMoney((float) $order->total);

        if (trim((string) $order->payment_status) !== '') {
            $lines[] = 'Pago: '.$this->paymentStatusLabel((string) $order->payment_status);
        }

        if ($order->estimated_minutes !== null) {
            $lines[] = 'Tiempo estimado: '.$order->estimated_minutes.' min';
        }

        try {
            $lines[] = 'Seguimiento: '.url('/pedido/'.$order->order_number);
        } catch (\Throwable $e) {
        }

        return implode("\n", $lines);
    }

    private function statusLabel(string $status): string
    {
        $key = strtolower(trim($status));

        return self::STATUS_LABELS[$key] ?? $key;
    }

    private function paymentStatusLabel(string $status): string
    {
        return match (strtolower(trim($status))) {
            'paid' => 'confirmado',
            'pending' => 'pendiente',
            'failed' => 'rechazado',
            'refunded' => 'reembolsado',
            default => trim($status),
        };
    }

    private function welcomeText(Restaurant $restaurant, array $context): string
    {
        $name = trim((string) ($context['restaurante'] ?? ''));

        if ($name === '') {
            $restaurant->loadMissing('business');
            $name = trim((string) ($restaurant->business?->name ?? ''));
        }

        if ($name === '') {
            $name = 'el restaurante';
        }

        $menuUrl = $context['menu_digital'] ?? null;
        $ordersAccepted = ($context['pedidos_aceptados'] ?? true) !== false;

        $lines = [
            '¡Hola! 👋 Soy un asistente virtual con inteligencia artificial (IA) de *'.$name.'*. 🌊',
            'Mis respuestas son automáticas.',
            '',
            '¿Cómo te gustaría continuar?',
            '',
            '━━━━━━━━━━━━',
        ];

        if (is_string($menuUrl) && trim($menuUrl) !== '') {
            $lines[] = '📖 *1)* Ver el menú digital completo';
            $lines[] = trim($menuUrl);
        } else {
            $lines[] = '📖 *1)* Ver el menú digital completo';
            $lines[] = 'En la página del restaurante.';
        }

        $lines[] = '';
        $lines[] = '━━━━━━━━━━━━';
        $lines[] = '';

        // No prometer que se puede pedir cuando el restaurante está cerrado o
        // con los pedidos pausados: solo se ofrece revisar el menú.
        if (! $ordersAccepted) {
            $lines[] = '⏸️ Ahora mismo no estamos recibiendo pedidos.';
            $lines[] = 'Puedes ir viendo el menú y escribirnos más tarde.';

            return implode("\n", $lines);
        }

        $lines[] = '💬 *2)* Armar tu pedido aquí mismo por chat';
        $lines[] = '_Ej: 1 pargo frito + 1 limonada (uno por línea)._';
        $lines[] = '';
        $lines[] = '━━━━━━━━━━━━';
        $lines[] = '👉 _Responde *1* o *2* para empezar._';

        return implode("\n", $lines);
    }

    private function wantsMenuOrder(string $normalized): bool
    {
        $normalized = trim(preg_replace('/[()]+/', ' ', $normalized) ?? $normalized);
        $normalized = trim(preg_replace('/\s+/', ' ', $normalized) ?? $normalized);

        if ($normalized === '') {
            return false;
        }

        if (in_array($normalized, [
            '2',
            'opcion 2',
            'opcion numero 2',
            'numero 2',
            'tomar pedido',
            'tomar mi pedido',
            'tomar tu pedido',
            'tomar el pedido',
            'hacer pedido',
            'hacer mi pedido',
            'hacer el pedido',
            'pedir aqui',
            'pedir por aqui',
            'ordenar aqui',
        ], true)) {
            return true;
        }

        return $this->containsAny($normalized, [
            'tomar tu pedido',
            'tomar mi pedido',
            'tomar el pedido',
            'pedir por aqui',
            'hacer el pedido aqui',
            'ordenar aqui',
        ]);
    }

    private function menuText(array $products, array $combos = [], ?string $contact = null): string
    {
        if ($products === [] && $combos === []) {
            return trim((string) $contact) !== ''
                ? 'En este momento no hay platos disponibles. Contáctanos al '.$contact.'.'
                : 'En este momento no hay platos disponibles. Escríbenos por este chat y te ayudamos.';
        }

        $lines = ['*🍽️ Menú disponible*', '━━━━━━━━━━━━'];
        $divider = '────────────';

        $availableCombos = array_filter($combos, fn ($combo): bool => $combo instanceof Combo && $combo->isOrderable());

        if ($availableCombos !== []) {
            $lines[] = '';
            $lines[] = '*Combos y combinaciones*';
            $lines[] = $divider;

            foreach ($availableCombos as $combo) {
                $lines[] = '• '.$combo->name.' — *'.$this->formatMoney((float) $combo->price).'*';
            }
        }

        $sections = [];

        foreach ($products as $product) {
            $category = $product->category;
            $label = trim((string) ($category?->name ?? ''));

            if ($label === '') {
                $label = 'Otros';
            } else {
                $label = mb_strtoupper(mb_substr($label, 0, 1)).mb_substr($label, 1);
            }

            if (! isset($sections[$label])) {
                $sections[$label] = [
                    'label' => $label,
                    'rank' => $this->menuSectionRank($label),
                    'order' => (int) ($category?->sort_order ?? PHP_INT_MAX),
                    'products' => [],
                ];
            }

            $sections[$label]['products'][] = $product;
        }

        uasort($sections, function (array $a, array $b): int {
            return $a['rank'] <=> $b['rank']
                ?: $a['order'] <=> $b['order']
                ?: strcasecmp($a['label'], $b['label']);
        });

        foreach ($sections as $section) {
            $lines[] = '';
            $lines[] = '*'.$section['label'].'*';
            $lines[] = $divider;
            $lines[] = '';

            foreach ($section['products'] as $product) {
                $line = '• '.$product->name.' — *'.$this->formatMoney((float) $product->price).'*';

                if ($this->productIsSoldOut($product)) {
                    $line .= ' (AGOTADO)';
                }

                $lines[] = $line;
            }
        }

        $lines[] = '';
        $lines[] = '━━━━━━━━━━━━';
        $lines[] = '*🍽️ ¿Qué deseas pedir y en qué cantidad?*';
        $lines[] = '_Ej: 1 encocado de camarón y 1 limonada natural_';
        $lines[] = '_Si son varios productos, escríbelos uno por línea._';

        return implode("\n", $lines);
    }

    private function menuSectionRank(string $label): int
    {
        $normalized = $this->normalize($label);

        if (str_contains($normalized, 'combo') || str_contains($normalized, 'combinacion')) {
            return 0;
        }

        if (preg_match('/postre|dulce|torta|helado|reposteria/', $normalized) === 1) {
            return 4;
        }

        if (preg_match('/bebida|jugo|limonada|refresco|gaseosa|cafe|batido|coctel|cerveza|agua/', $normalized) === 1) {
            return 3;
        }

        return 2;
    }

    private function productIsSoldOut(Product $product): bool
    {
        return ! $product->is_available
            || $product->is_sold_out
            || ($product->stock !== null && (int) $product->stock <= 0);
    }

    /**
     * Devuelve un aviso determinístico cuando el cliente intenta pedir un plato
     * agotado o una cantidad mayor al stock disponible, para no crear el pedido
     * con datos inválidos.
     *
     * @param  array<int, Product>  $allProducts
     */
    private function availabilityBlockText(array $draft, string $normalized, array $allProducts, ?string $pendingField, bool $itemsChanged, bool $isQuestion, array $combos = []): ?string
    {
        $stockIssue = $this->stockIssueText($draft, $allProducts, $combos);

        if ($stockIssue !== null) {
            return $stockIssue;
        }

        if ($itemsChanged) {
            return null;
        }

        if ($pendingField !== 'items' && ! $this->hasOrderIntent($normalized) && ! $isQuestion && ! $this->hasItemEditIntent($normalized)) {
            return null;
        }

        $product = $this->mentionedUnavailableProduct($normalized, $allProducts);

        if ($product === null) {
            return null;
        }

        return 'El plato '.$product->name.' está agotado por ahora. ¿Quieres elegir otro del menú?';
    }

    /**
     * @param  array<int, Product>  $allProducts
     */
    private function stockIssueText(array $draft, array $allProducts, array $combos = []): ?string
    {
        if ($draft['items'] === []) {
            return null;
        }

        $byId = [];

        foreach ($allProducts as $product) {
            $byId[(int) $product->id] = $product;
        }

        foreach ($draft['items'] as $item) {
            $comboId = (int) ($item['combo_id'] ?? 0);
            $itemQuantity = max(1, (int) ($item['quantity'] ?? 1));

            if ($comboId > 0) {
                $combo = $combos[$comboId] ?? null;

                if (! $combo instanceof Combo) {
                    continue;
                }

                if (! $combo->isWithinValidity()) {
                    return 'El combo '.$combo->name.' ya no está disponible. Quítalo del pedido o elige otro.';
                }

                foreach ($combo->items as $component) {
                    $product = $component->product;

                    if (! $product instanceof Product) {
                        return 'El combo '.$combo->name.' tiene un producto que ya no existe. Quítalo del pedido.';
                    }

                    if ($this->productIsSoldOut($product)) {
                        return 'El combo '.$combo->name.' no está disponible porque '.$product->name.' está agotado. Quítalo del pedido o elige otro.';
                    }

                    $required = max(1, (int) $component->quantity) * $itemQuantity;

                    if ($product->stock !== null && $required > (int) $product->stock) {
                        $availableUnits = max(0, (int) $product->stock);

                        return 'El combo '.$combo->name.' requiere '.$required.' de '.$product->name.' y solo quedan '.$availableUnits.'. ¿Ajusto la cantidad?';
                    }
                }

                continue;
            }

            $product = $byId[(int) ($item['product_id'] ?? 0)] ?? null;

            if (! $product instanceof Product) {
                continue;
            }

            if ($this->productIsSoldOut($product)) {
                return 'El plato '.$product->name.' está agotado. Quítalo del pedido o elige otro.';
            }

            if ($product->stock !== null && $itemQuantity > (int) $product->stock) {
                $availableUnits = max(0, (int) $product->stock);

                return 'Solo quedan '.$availableUnits.' de '.$product->name.'. ¿Ajusto la cantidad?';
            }
        }

        return null;
    }

    /**
     * @param  array<int, Product>  $allProducts
     */
    private function mentionedUnavailableProduct(string $normalized, array $allProducts): ?Product
    {
        if ($normalized === '') {
            return null;
        }

        foreach ($allProducts as $product) {
            if (! $this->productIsSoldOut($product)) {
                continue;
            }

            $aliases = $this->aliases([$product])[(int) $product->id] ?? [];

            foreach ($aliases as $alias) {
                if ($alias !== '' && $this->matchPosition($normalized, $alias) !== null) {
                    return $product;
                }
            }
        }

        return null;
    }

    private function applyOrderType(array &$draft, string $normalized, Restaurant $restaurant, array $zones, bool $explicitOnly = false): void
    {
        if ($draft['items'] !== [] || $draft['order_type'] !== null) {
            $draft['order_type'] = OrderCreationService::ORDER_TYPE_DELIVERY;
        }
    }

    /**
     * @param  array<int, Product>  $products
     */
    private function applyItems(array &$draft, string $normalized, array $products, Restaurant $restaurant, bool $awaitingItems = false, array $handledProductIds = []): void
    {
        $allowImplicit = $awaitingItems
            || $this->hasOrderIntent($normalized)
            || $this->isActiveDraft($draft);

        foreach ($this->aliases($products) as $productId => $productAliases) {
            if (in_array((int) $productId, $handledProductIds, true)) {
                continue;
            }

            $matched = null;
            $matchedAlias = null;

            foreach ($productAliases as $alias) {
                $position = $this->matchPosition($normalized, $alias)
                    ?? $this->fuzzyMatchPosition($normalized, $alias);

                if ($position !== null) {
                    $matched = $position;
                    $matchedAlias = $alias;

                    break;
                }
            }

            if ($matched === null) {
                continue;
            }

            // "pargo frito con patacones y arroz": "arroz" es un acompañamiento,
            // no otro plato, y no debe sumar "Arroz marinero" al pedido. Pero un
            // "más jugo" o "otro jugo" sí es una solicitud de otra unidad.
            $fullName = $this->normalize((string) $products[$productId]->name);

            if (! $this->hasAdditiveItemKeyword($normalized) && $this->isGenericComplementAlias((string) $matchedAlias, $fullName, $normalized, $matched)) {
                continue;
            }

            $quantity = $this->quantityBefore($normalized, $matched)
                ?? $this->quantityAfter($normalized, $matched + strlen((string) $matchedAlias));

            if ($quantity === null) {
                if (! $allowImplicit) {
                    continue;
                }

                $quantity = 1;
            }

            $quantity = max(1, min(self::MAX_QUANTITY, $quantity));

            $this->addItem($draft, $products[$productId], $quantity);
        }

        if ($draft['items'] !== [] && ! $this->hasOrderIntent($normalized)) {
            $draft['idempotency_key'] ??= 'wa-ai-'.$restaurant->id.'-'.Str::uuid();
        }
    }

    /**
     * Agrega combos mencionados por el cliente. Igual que los platos, respeta
     * la cantidad ("1 combo familiar", "dos combos") y evita duplicar líneas.
     *
     * @param  array<int, Combo>  $combos
     */
    private function applyCombos(array &$draft, string $normalized, array $combos, Restaurant $restaurant, bool $awaitingItems = false): void
    {
        if ($combos === []) {
            return;
        }

        $allowImplicit = $awaitingItems
            || $this->hasOrderIntent($normalized)
            || $this->isActiveDraft($draft);

        foreach ($this->aliases($combos) as $comboId => $comboAliases) {
            $combo = $combos[$comboId] ?? null;

            if (! $combo instanceof Combo) {
                continue;
            }

            $matched = null;
            $matchedAlias = null;

            foreach ($comboAliases as $alias) {
                $position = $this->matchPosition($normalized, $alias)
                    ?? $this->fuzzyMatchPosition($normalized, $alias);

                if ($position !== null) {
                    $matched = $position;
                    $matchedAlias = $alias;

                    break;
                }
            }

            if ($matched === null) {
                continue;
            }

            $quantity = $this->quantityBefore($normalized, $matched)
                ?? $this->quantityAfter($normalized, $matched + strlen((string) $matchedAlias));

            if ($quantity === null) {
                if (! $allowImplicit) {
                    continue;
                }

                $quantity = 1;
            }

            $this->addComboItem($draft, $combo, max(1, min(self::MAX_QUANTITY, $quantity)));
        }

        if ($draft['items'] !== [] && ! $this->hasOrderIntent($normalized)) {
            $draft['idempotency_key'] ??= 'wa-ai-'.$restaurant->id.'-'.Str::uuid();
        }
    }

    /**
     * Detecta si una coincidencia corresponde a una palabra genérica usada como
     * acompañamiento ("con arroz", "y papas") y no al nombre completo del plato.
     */
    private function isGenericComplementAlias(string $alias, string $fullName, string $normalized, int $position): bool
    {
        $alias = trim($alias);

        if ($alias === '' || str_contains($alias, ' ') || $alias === $fullName) {
            return false;
        }

        // Si el nombre completo del plato también aparece, es una orden real.
        if ($fullName !== '' && $this->matchPosition($normalized, $fullName) !== null) {
            return false;
        }

        $singular = str_ends_with($alias, 's') ? substr($alias, 0, -1) : $alias;

        if (! in_array($alias, self::GENERIC_SIDE_WORDS, true) && ! in_array($singular, self::GENERIC_SIDE_WORDS, true)) {
            return false;
        }

        return $this->isComplementMention($normalized, $position);
    }

    private function isComplementMention(string $normalized, int $position): bool
    {
        $before = rtrim(substr($normalized, 0, $position));

        if ($before === '') {
            return false;
        }

        $words = preg_split('/\s+/', $before);
        $lastWord = is_array($words) && $words !== [] ? (string) end($words) : '';

        return in_array($lastWord, self::COMPLEMENT_CONNECTORS, true);
    }

    private function hasItemEditIntent(string $normalized): bool
    {
        return preg_match(self::ITEM_REMOVAL_PATTERN, $normalized) === 1
            || preg_match(self::ITEM_QUANTITY_PATTERN, $normalized) === 1
            || $this->hasReplacementIntent($normalized)
            || $this->hasOnlyItemIntent($normalized);
    }

    /**
     * ¿El cliente pide otra unidad de un plato que existe en el menú?
     *
     * @param  array<int, Product>  $products
     */
    private function requestsMoreItems(string $normalized, array $products): bool
    {
        if ($products === [] || ! $this->hasAdditiveItemKeyword($normalized)) {
            return false;
        }

        return $this->matchProductInText($normalized, $products) instanceof Product;
    }

    private function hasAdditiveItemKeyword(string $normalized): bool
    {
        return preg_match('/^\s*(mas|otro|otra|otros|otras|adicional(?:es)?|tambien|agrega(?:r)?|sumale|anade|anadir)\b/u', $normalized) === 1;
    }

    private function hasOnlyItemIntent(string $normalized): bool
    {
        return $this->containsAny($normalized, [
            'no solo', 'solo un', 'solo una', 'solo el', 'solo la', 'solo quiero',
            'solo deseo', 'solamente', 'unicamente',
        ]) || preg_match('/\bsolo\b/u', $normalized) === 1;
    }

    private function hasReplacementIntent(string $normalized): bool
    {
        return $this->containsAny($normalized, [
            'no mejor', 'mejor un', 'mejor una', 'te dije', 'quise decir',
            'no era', 'en vez de', 'cambialo', 'cambiala', 'reemplaza', 'reemplazar',
            'sustituye', 'sustituir', 'me equivoque', 'me confundi', 'equivoque',
        ]);
    }

    /**
     * Aplica "quita/cambia" sobre platos ya cargados. Devuelve los IDs
     * procesados para que applyItems no los vuelva a sumar en el mismo turno.
     *
     * @param  array<int, Product>  $products
     * @return array<int, int>
     */
    private function applyItemEdits(array &$draft, string $normalized, array $products): array
    {
        $isRemoval = preg_match(self::ITEM_REMOVAL_PATTERN, $normalized) === 1;
        $isQuantityChange = preg_match(self::ITEM_QUANTITY_PATTERN, $normalized) === 1;

        if (! $isRemoval && ! $isQuantityChange && ! $this->hasReplacementIntent($normalized) && ! $this->hasOnlyItemIntent($normalized)) {
            return [];
        }

        $only = $this->applyOnlyItemCorrection($draft, $normalized, $products);

        if ($only !== []) {
            return $only;
        }

        $replacement = $this->applyItemReplacement($draft, $normalized, $products);

        if ($replacement !== []) {
            return $replacement;
        }

        $handled = [];

        foreach ($this->aliases($products) as $productId => $productAliases) {
            $matched = null;
            $matchedAlias = null;

            foreach ($productAliases as $alias) {
                $position = $this->matchPosition($normalized, $alias);

                if ($position !== null) {
                    $matched = $position;
                    $matchedAlias = $alias;

                    break;
                }
            }

            if ($matched === null) {
                continue;
            }

            $handled[] = (int) $productId;

            if ($isRemoval) {
                $this->removeItem($draft, (int) $productId);

                continue;
            }

            $quantity = $this->quantityForChange($normalized, $matched, (string) $matchedAlias);

            if ($quantity === null) {
                continue;
            }

            $this->setItemQuantity($draft, (int) $productId, $products[$productId], $quantity);
        }

        return $handled;
    }

    /**
     * "No, solo un pargo frito": deja únicamente ese plato en el carrito.
     *
     * @param  array<int, Product>  $products
     * @return array<int, int>
     */
    private function applyOnlyItemCorrection(array &$draft, string $normalized, array $products): array
    {
        if ($draft['items'] === [] || ! $this->hasOnlyItemIntent($normalized)) {
            return [];
        }

        $product = $this->matchProductInText($normalized, $products);

        if (! $product instanceof Product) {
            return [];
        }

        $matchedPosition = null;
        $matchedAlias = '';

        foreach ($this->aliases($products)[(int) $product->id] ?? [] as $alias) {
            $position = $this->matchPosition($normalized, $alias);

            if ($position !== null && ($matchedPosition === null || $position < $matchedPosition)) {
                $matchedPosition = $position;
                $matchedAlias = $alias;
            }
        }

        $quantity = null;

        if ($matchedPosition !== null && $matchedAlias !== '') {
            $quantity = $this->quantityBefore($normalized, $matchedPosition)
                ?? $this->quantityAfter($normalized, $matchedPosition + strlen($matchedAlias));
        }

        $quantity = max(1, min(self::MAX_QUANTITY, $quantity ?? 1));

        $handled = [];

        foreach ($draft['items'] as $item) {
            $productId = (int) ($item['product_id'] ?? 0);

            if ($productId > 0) {
                $handled[] = $productId;
            }
        }

        $draft['items'] = [[
            'product_id' => (int) $product->id,
            'name' => $product->name,
            'quantity' => $quantity,
            'unit_price' => (float) $product->price,
            'subtotal' => $this->money((float) $product->price * $quantity),
        ]];

        $draft['last_item_change'] = 'Dejé solo '.$quantity.' x '.$product->name.'.';

        $handled[] = (int) $product->id;

        return array_values(array_unique($handled));
    }

    /**
     * Reemplaza un plato ya anotado por otro ("cámbialo por ceviche mixto").
     *
     * @param  array<int, Product>  $products
     * @return array<int, int>
     */
    private function applyItemReplacement(array &$draft, string $normalized, array $products): array
    {
        if ($draft['items'] === []) {
            return [];
        }

        $normalized = trim($normalized);
        $oldPart = '';
        $newPart = '';

        if (preg_match('/\bno era\b(.+)\bera\b(.+)$/u', $normalized, $match) === 1) {
            $oldPart = trim($match[1]);
            $newPart = trim($match[2]);
        } elseif (preg_match('/\b(?:por(?!\s+favor\b)|en vez de)\b/u', $normalized) === 1) {
            $parts = preg_split('/\b(?:por(?!\s+favor\b)|en vez de)\b/u', $normalized, 2);
            $oldPart = trim((string) ($parts[0] ?? ''));
            $newPart = trim((string) ($parts[1] ?? ''));
        } else {
            $cue = $this->lastReplacementCue($normalized);

            if ($cue === null) {
                return [];
            }

            $position = mb_strrpos($normalized, $cue);

            if ($position === false) {
                return [];
            }

            $oldPart = trim(mb_substr($normalized, 0, $position));
            $newPart = trim(mb_substr($normalized, $position + mb_strlen($cue)));
        }

        if ($newPart === '') {
            return [];
        }

        $newProduct = $this->matchProductInText($newPart, $products)
            ?? $this->matchProductInText($normalized, $products);

        if (! $newProduct instanceof Product) {
            return [];
        }

        $oldProduct = $this->matchProductInText($oldPart, $products);
        $targetIndex = null;

        if ($oldProduct instanceof Product) {
            foreach ($draft['items'] as $index => $item) {
                if ((int) ($item['product_id'] ?? 0) === (int) $oldProduct->id) {
                    $targetIndex = $index;

                    break;
                }
            }

            if ($targetIndex === null) {
                return [(int) $newProduct->id];
            }
        }

        if ($targetIndex === null) {
            $targetIndex = array_key_last($draft['items']);
        }

        if ($targetIndex === null) {
            return [];
        }

        $oldItem = $draft['items'][$targetIndex];

        if ((int) ($oldItem['product_id'] ?? 0) === (int) $newProduct->id) {
            return [(int) $newProduct->id];
        }

        $quantity = max(1, (int) ($oldItem['quantity'] ?? 1));

        $draft['items'][$targetIndex] = [
            'product_id' => (int) $newProduct->id,
            'name' => $newProduct->name,
            'quantity' => $quantity,
            'unit_price' => (float) $newProduct->price,
            'subtotal' => $this->money((float) $newProduct->price * $quantity),
        ];

        $draft['last_item_change'] = 'Cambié '.$oldItem['name'].' por '.$newProduct->name.'.';

        return [(int) ($oldItem['product_id'] ?? 0), (int) $newProduct->id];
    }

    private function lastReplacementCue(string $normalized): ?string
    {
        $best = null;
        $bestPosition = -1;

        foreach ([
            'no mejor', 'mejor un', 'mejor una', 'te dije que', 'te dije',
            'quise decir', 'no era', 'cambialo', 'cambiala', 'reemplaza',
            'reemplazar', 'sustituye', 'sustituir', 'me equivoque', 'me confundi', 'equivoque',
        ] as $cue) {
            $position = mb_strrpos($normalized, $cue);

            if ($position !== false && $position > $bestPosition) {
                $best = $cue;
                $bestPosition = $position;
            }
        }

        return $best;
    }

    /**
     * @param  array<int, Product>  $products
     */
    private function matchProductInText(string $text, array $products): ?Product
    {
        if ($text === '') {
            return null;
        }

        $best = null;
        $bestLength = 0;

        foreach ($this->aliases($products) as $productId => $productAliases) {
            foreach ($productAliases as $alias) {
                if ($alias === '') {
                    continue;
                }

                if ($this->matchPosition($text, $alias) === null && ! $this->fuzzyContainsPhrase($text, $alias)) {
                    continue;
                }

                if (strlen($alias) > $bestLength) {
                    $best = $products[(int) $productId] ?? null;
                    $bestLength = strlen($alias);
                }
            }
        }

        return $best;
    }

    private function fuzzyContainsPhrase(string $haystack, string $needle, int $maxDistance = 1): bool
    {
        $needleTokens = preg_split('/\s+/', trim($needle)) ?: [];

        if ($needleTokens === []) {
            return false;
        }

        $hayTokens = preg_split('/\s+/', trim($haystack)) ?: [];
        $needleCount = count($needleTokens);

        for ($start = 0; $start <= count($hayTokens) - $needleCount; $start++) {
            $matches = true;

            for ($offset = 0; $offset < $needleCount; $offset++) {
                $candidate = $hayTokens[$start + $offset];
                $expected = $needleTokens[$offset];

                if ($candidate === $expected) {
                    continue;
                }

                if (strlen($expected) < 4) {
                    $matches = false;

                    break;
                }

                if (levenshtein($candidate, $expected) > $maxDistance) {
                    $matches = false;

                    break;
                }
            }

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    private function itemChangeText(array $draft): ?string
    {
        $change = trim((string) ($draft['last_item_change'] ?? ''));

        return $change === '' ? null : $change;
    }

    private function noteChangeText(array $draft): ?string
    {
        $change = trim((string) ($draft['last_note_change'] ?? ''));

        return $change === '' ? null : $change;
    }

    private function removeItem(array &$draft, int $productId): void
    {
        $draft['items'] = array_values(array_filter(
            $draft['items'],
            fn ($item) => (int) ($item['product_id'] ?? 0) !== $productId
        ));
    }

    private function setItemQuantity(array &$draft, int $productId, Product $product, int $quantity): void
    {
        $quantity = max(1, min(self::MAX_QUANTITY, $quantity));

        foreach ($draft['items'] as $index => $item) {
            if ((int) $item['product_id'] !== $productId) {
                continue;
            }

            $draft['items'][$index]['quantity'] = $quantity;
            $draft['items'][$index]['name'] = $product->name;
            $draft['items'][$index]['unit_price'] = (float) $product->price;
            $draft['items'][$index]['subtotal'] = $this->money((float) $product->price * $quantity);

            return;
        }

        $draft['items'][] = [
            'product_id' => (int) $product->id,
            'name' => $product->name,
            'quantity' => $quantity,
            'unit_price' => (float) $product->price,
            'subtotal' => $this->money((float) $product->price * $quantity),
        ];
    }

    private function applyCustomer(array &$draft, string $normalized, string $recipient): void
    {
        $allowImplicit = $this->hasOrderIntent($normalized) || $draft['items'] !== [] || $draft['order_type'] !== null;

        if ($this->messageIndicatesOtherRecipient($normalized)) {
            $this->markRecipientIsOther($draft);
        }

        $currentName = trim((string) ($draft['customer_name'] ?? ''));
        $explicitName = $this->extractName($normalized);

        if ($explicitName !== null && ($currentName === '' || ! empty($draft['customer_name_auto']))) {
            $draft['customer_name'] = $explicitName;
            $draft['customer_name_auto'] = false;
        }

        $currentPhone = trim((string) ($draft['customer_phone'] ?? ''));
        $explicitPhone = $this->extractPhone($normalized);

        if ($explicitPhone !== null && ($currentPhone === '' || ! empty($draft['customer_phone_auto']))) {
            $draft['customer_phone'] = $explicitPhone;
            $draft['customer_phone_auto'] = false;
            $draft['customer_phone_is_whatsapp'] = false;
        } elseif ($currentPhone === '' && $allowImplicit && empty($draft['recipient_is_other'])) {
            // El número de WhatsApp del remitente es el contacto por defecto;
            // solo se pide otro si el pedido es para otra persona.
            $phone = $this->phoneFromRecipient($recipient);

            if ($phone !== null) {
                $draft['customer_phone'] = $phone;
                $draft['customer_phone_auto'] = true;
            }
        }

        $currentAddress = trim((string) ($draft['customer_address'] ?? ''));

        if (
            $draft['order_type'] === OrderCreationService::ORDER_TYPE_DELIVERY
            && ($currentAddress === '' || ! empty($draft['customer_address_auto']))
        ) {
            $address = $this->extractAddress($normalized);

            if ($address !== null) {
                $draft['customer_address'] = $address;
                $draft['customer_address_auto'] = false;
            }
        }
    }

    private function markRecipientIsOther(array &$draft): void
    {
        if (empty($draft['recipient_is_other'])) {
            if (! empty($draft['customer_name_auto'])) {
                $draft['customer_name'] = null;
                $draft['customer_name_auto'] = false;
            }

            if (! empty($draft['customer_phone_auto'])) {
                $draft['customer_phone'] = null;
                $draft['customer_phone_auto'] = false;
                $draft['customer_phone_is_whatsapp'] = false;
            }
        }

        $draft['recipient_is_other'] = true;
        $draft['confirmation_required'] = true;
    }

    private function isCustomerField(?string $field): bool
    {
        return in_array($field, ['name', 'phone', 'address', 'zone', 'payment_method'], true);
    }

    private function isDirectAnswer(string $normalized, string $field): bool
    {
        if ($this->hasOrderIntent($normalized) || $this->isConfirmation($normalized)) {
            return false;
        }

        // Si estaba pendiente la dirección y el cliente decide cambiar a
        // retiro, dejamos que el flujo normal procese ese cambio. Usamos solo
        // frases explícitas: "local 5" puede ser parte de una dirección.
        if ($field === 'address' && $this->containsAny($normalized, self::EXPLICIT_PICKUP_KEYWORDS)) {
            return false;
        }

        return true;
    }

    /**
     * Completa solo el campo que el cliente está respondiendo, sin volver a
     * ejecutar la detección general de platos ni de otros datos.
     *
     * @param  array<int, Zone>  $zones
     */
    private function applyPendingAnswer(array &$draft, string $field, string $text, string $normalized, string $recipient, array $zones, array $paymentMethods = [], array $products = []): void
    {
        if ($this->isControlReply($normalized)) {
            return;
        }

        switch ($field) {
            case 'name':
                if (trim((string) $draft['customer_name']) === '' || ! empty($draft['customer_name_auto'])) {
                    $name = $this->labeledName($text) ?? $this->extractName($normalized);

                    if ($name === null && $this->looksLikeNameAnswer($text, $normalized, $zones, $products)) {
                        $name = $this->plainName($text);
                    }

                    if ($name !== null && ! $this->candidateMatchesProduct($this->normalize($name), $products)) {
                        $draft['customer_name'] = $name;
                        $draft['customer_name_auto'] = false;
                    }
                }

                break;
            case 'phone':
                if (trim((string) $draft['customer_phone']) === '' || ! empty($draft['customer_phone_auto'])) {
                    $phone = $this->extractPhone($normalized);

                    if ($phone === null && empty($draft['recipient_is_other'])) {
                        $phone = $this->phoneFromRecipient($recipient);
                    }

                    if ($phone !== null) {
                        $draft['customer_phone'] = $phone;
                        $draft['customer_phone_auto'] = false;
                        $draft['customer_phone_is_whatsapp'] = false;
                    }
                }

                break;
            case 'address':
                if (trim((string) $draft['customer_address']) === '' || ! empty($draft['customer_address_auto'])) {
                    $address = $this->addressFromAnswer($text, $normalized);

                    if ($address !== null) {
                        $draft['customer_address'] = $address;
                        $draft['customer_address_auto'] = false;
                    }
                }

                break;
            case 'zone':
                $this->applyZone($draft, $normalized, $zones, true);

                break;
            case 'payment_method':
                $this->applyPayment($draft, $normalized, $paymentMethods);

                break;
        }
    }

    /**
     * Rellena nombre y teléfono con la identidad persistente del contacto.
     *
     * @param  array{keys?: array<int, string>, phone?: ?string, push_name?: ?string, name?: ?string}  $identity
     */
    private function applyIdentityDefaults(array &$draft, array $identity): void
    {
        // El nombre se pide siempre explícitamente en el flujo; nunca se toma
        // del pushName ni de mensajes libres del cliente.
        if (! empty($draft['recipient_is_other'])) {
            return;
        }

        if (trim((string) ($draft['customer_phone'] ?? '')) === '' && ! empty($identity['phone'])) {
            $draft['customer_phone'] = (string) $identity['phone'];
            $draft['customer_phone_auto'] = true;
        }
    }

    /**
     * En chats @lid Evolution API no expone un número real. No se exige
     * teléfono: se usa el propio WhatsApp del cliente como contacto y solo se
     * reemplaza si más adelante escribe un celular.
     */
    private function applyWhatsAppContactFallback(array &$draft, string $recipient): void
    {
        if (! empty($draft['recipient_is_other'])) {
            return;
        }

        if (! $this->isLidRecipient($recipient)) {
            return;
        }

        if (trim((string) ($draft['customer_phone'] ?? '')) !== '') {
            return;
        }

        $draft['customer_phone'] = strtolower(trim($recipient));
        $draft['customer_phone_auto'] = true;
        $draft['customer_phone_is_whatsapp'] = true;
    }

    private function isLidRecipient(string $recipient): bool
    {
        return str_ends_with(strtolower(trim($recipient)), '@lid');
    }

    private function displayPhone(array $draft): string
    {
        if (! empty($draft['customer_phone_is_whatsapp'])) {
            return 'WhatsApp del cliente';
        }

        return trim((string) ($draft['customer_phone'] ?? ''));
    }

    /**
     * Guarda el teléfono resuelto/proporcionado en la identidad del JID actual
     * (incluye @lid) para no volver a pedirlo en pedidos futuros.
     */
    private function rememberIdentity(Restaurant $restaurant, array $identity, array $draft): void
    {
        $keys = array_values(array_filter(
            (array) ($identity['keys'] ?? []),
            static fn ($key): bool => is_string($key) && trim($key) !== '',
        ));

        if ($keys === []) {
            return;
        }

        $customerName = trim((string) ($draft['customer_name'] ?? ''));

        $this->identities->remember(
            $restaurant,
            $keys,
            $this->identities->normalizePhone($draft['customer_phone'] ?? null),
            $identity['push_name'] ?? null,
            $this->looksLikeValidName($customerName) ? $customerName : null,
        );
    }

    /**
     * Autocompleta la ubicación a partir de una referencia textual. El pin GPS
     * (locationMessage/liveLocationMessage) siempre tiene prioridad exacta.
     *
     * @param  array<int, Zone>  $zones
     */
    private function applyLocationAutocomplete(
        Restaurant $restaurant,
        array &$draft,
        string $text,
        string $normalized,
        array $zones,
        string $addressBefore,
        bool $hasIncomingCoordinates,
        bool $isQuestion,
        ?string $pendingField,
    ): void {
        if ($hasIncomingCoordinates) {
            return;
        }

        if (($draft['order_type'] ?? null) !== OrderCreationService::ORDER_TYPE_DELIVERY) {
            return;
        }

        if ($draft['items'] === []) {
            return;
        }

        if ($this->hasDeliveryCoordinates($draft)) {
            return;
        }

        if ($isQuestion || $this->isControlReply($normalized) || $this->isConfirmation($normalized)) {
            return;
        }

        if ($this->hasOrderIntent($normalized)) {
            return;
        }

        // Si la respuesta ya dejó una dirección/referencia nueva, se geocodifica
        // de inmediato (conservando comas y frases completas). Esto va antes de
        // descartar nombres sueltos para no perder la referencia recién escrita.
        $address = trim((string) ($draft['customer_address'] ?? ''));

        if ($address !== '' && $address !== $addressBefore) {
            $this->geocodeDraftAddress($restaurant, $draft, $address);

            return;
        }

        if ($address !== '') {
            return;
        }

        // Un nombre suelto ("Carlos Alberto") no es una referencia de ubicación.
        if ($this->looksLikePlainNameSegment($text, $normalized, $zones)) {
            return;
        }

        $zoneMatched = ($draft['zone_id'] ?? null) !== null;
        // Solo se toma como referencia si el texto realmente parece una
        // dirección. Elegir una zona ("Centro", "2") no debe guardarse como
        // dirección del domicilio.
        $looksLikeReference = $this->looksLikeAddressSegment($normalized)
            || $this->containsAnyFuzzy($normalized, [
                'barrio', 'referencia', 'frente', 'esquina', 'torre', 'bloque',
                'apto', 'casa', 'porton', 'urbanizacion', 'conjunto',
            ], 1);

        if (! $zoneMatched || ! $looksLikeReference) {
            return;
        }

        $reference = $this->plainAddress($text);

        if ($reference === null) {
            return;
        }

        $draft['customer_address'] = $reference;
        $draft['delivery_reference'] = $reference;
        $draft['customer_address_auto'] = true;

        $this->geocodeDraftAddress($restaurant, $draft, $reference);
    }

    private function geocodeDraftAddress(Restaurant $restaurant, array &$draft, string $reference): void
    {
        $coordinates = $this->geocoder->geocode($restaurant, $reference);

        if ($coordinates === null) {
            return;
        }

        $draft['delivery_latitude'] = $coordinates['latitude'];
        $draft['delivery_longitude'] = $coordinates['longitude'];

        if (trim((string) ($draft['delivery_reference'] ?? '')) === '') {
            $draft['delivery_reference'] = $reference;
        }

        // La ubicación se autodetectó desde texto: se confirma con un "Sí".
        $draft['confirmation_required'] = true;
    }

    /**
     * Un pin GPS debe resolver la zona de reparto y la referencia de forma
     * silenciosa. Si hay una sola zona se elige directo; si hay varias se
     * intenta una geocodificación inversa para emparejar el nombre de la zona.
     *
     * @param  array<int, Zone>  $zones
     */
    private function autoDetectZoneFromCoordinates(Restaurant $restaurant, array &$draft, array $zones, bool $fromPin): void
    {
        if (($draft['order_type'] ?? null) !== OrderCreationService::ORDER_TYPE_DELIVERY) {
            return;
        }

        if (($draft['zone_id'] ?? null) !== null) {
            return;
        }

        $zones = array_values($zones);

        if ($zones === []) {
            return;
        }

        if (count($zones) === 1) {
            $draft['zone_id'] = $zones[0]->id;

            return;
        }

        if (! $fromPin) {
            return;
        }

        $latitude = $draft['delivery_latitude'] ?? null;
        $longitude = $draft['delivery_longitude'] ?? null;

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return;
        }

        $reference = $this->geocoder->reverse($restaurant, (float) $latitude, (float) $longitude);

        if ($reference === null) {
            return;
        }

        $normalized = $this->normalize($reference);

        foreach ($zones as $zone) {
            if ($this->zoneMatchesText($normalized, $zone)) {
                $draft['zone_id'] = $zone->id;

                break;
            }
        }

        // La referencia legible del pin reemplaza el texto genérico.
        if (trim((string) ($draft['delivery_reference'] ?? '')) === 'Ubicación compartida por WhatsApp') {
            $draft['delivery_reference'] = $reference;
        }
    }

    private function plainName(string $text): ?string
    {
        $name = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        $name = trim($name, " \t\n\r\0\x0B.,;:!¡¿?");

        if ($name === '' || preg_match('/^\d+$/', $name)) {
            return null;
        }

        return Str::limit(Str::title($name), 120, '');
    }

    private function plainAddress(string $text): ?string
    {
        $address = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        $address = trim($address, " \t\n\r\0\x0B.,;:!¡¿?");

        return $address === '' ? null : Str::limit($address, 480, '');
    }

    /**
     * Valida que un texto suelto pueda ser realmente el nombre del cliente y no
     * una dirección, teléfono, zona, medio de pago o plato.
     *
     * @param  array<int, Zone>  $zones
     * @param  array<int, Product>  $products
     */
    private function looksLikeNameAnswer(string $text, string $normalized, array $zones = [], array $products = []): bool
    {
        if ($normalized === '' || preg_match('/\d/', $normalized) === 1) {
            return false;
        }

        if ($this->looksLikeAddressSegment($normalized)
            || $this->looksLikePaymentSegment($normalized)
            || $this->looksLikePhoneSegment($normalized)
            || $this->isControlReply($normalized)
            || $this->isConfirmation($normalized)
            || $this->hasOrderIntent($normalized)
            || $this->isFillerWord($normalized)
            || CustomerName::isRejectedPhrase($normalized)
            || $this->isZoneSegment($normalized, $zones)) {
            return false;
        }

        if ($products !== []) {
            foreach ($this->aliases($products) as $productAliases) {
                foreach ($productAliases as $alias) {
                    if ($alias !== '' && $this->matchPosition($normalized, $alias) !== null) {
                        return false;
                    }
                }
            }
        }

        $words = preg_split('/\s+/', trim($text)) ?: [];
        $count = count($words);

        return $count >= 1 && $count <= 5;
    }

    /**
     * Toma un nombre etiquetado explícitamente ("nombre: Juan", "nombre - Juan").
     */
    private function labeledName(string $text): ?string
    {
        if (preg_match('/\b(?:nombre|a nombre de|me llamo)\s*[:\-]\s*([^,;\n]+)/iu', $text, $match) !== 1) {
            return null;
        }

        return $this->cleanNamePhrase($this->normalize($match[1]));
    }

    private function looksLikeValidName(mixed $name, array $products = []): bool
    {
        if (! CustomerName::isValid($name)) {
            return false;
        }

        $normalized = $this->normalize((string) $name);

        if ($this->looksLikeAddressSegment($normalized)
            || $this->looksLikePaymentSegment($normalized)
            || $this->looksLikePhoneSegment($normalized)
            || $this->candidateMatchesProduct($normalized, $products)) {
            return false;
        }

        return true;
    }

    /**
     * True si el texto coincide con el nombre de un plato (o su alias inicial),
     * para que nunca se guarde un plato como nombre del cliente.
     *
     * @param  array<int, Product>  $products
     */
    private function candidateMatchesProduct(string $normalized, array $products): bool
    {
        if ($normalized === '' || $products === []) {
            return false;
        }

        foreach ($this->aliases($products) as $productAliases) {
            foreach ($productAliases as $alias) {
                if ($alias !== '' && $normalized === $alias) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Detecta correcciones explícitas de datos ya guardados.
     *
     * @return array<int, string>
     */
    private function explicitCorrections(string $normalized): array
    {
        $correctionVerbs = ['cambia', 'cambiar', 'corrige', 'corregir', 'actualiza', 'actualizar', 'mejor dicho', 'equivocado', 'me equivoque', 'me confundi', 'en realidad', 'perdon'];
        $hasCorrectionVerb = $this->containsAny($normalized, $correctionVerbs);

        $fields = [];

        $nameCue = $this->containsAny($normalized, [
            'me llamo', 'mi nombre es', 'nombre es', 'a nombre de', 'el nombre correcto',
            'no me llamo', 'mi nombre no es', 'el nombre no es', 'nombre correcto es',
        ]) || ($hasCorrectionVerb && $this->containsAny($normalized, ['nombre', 'llamo']));

        if ($nameCue) {
            $fields[] = 'name';
        }

        $addressCue = $this->containsAny($normalized, [
            'mi direccion es', 'mi direccion', 'direccion es', 'vivo en', 'mi casa es',
            'entregar en', 'llevar a', 'dirigir a', 'direccion correcta', 'direccion real',
            'no es la direccion', 'no es mi direccion',
        ]) || ($hasCorrectionVerb && $this->containsAny($normalized, ['direccion', 'address', 'domicilio']));

        if ($addressCue) {
            $fields[] = 'address';
        }

        $phoneCue = $this->containsAny($normalized, [
            'mi telefono', 'telefono es', 'mi celular', 'celular es', 'mi numero es', 'numero de contacto',
            'numero correcto', 'telefono correcto', 'celular correcto',
            'no es mi numero', 'no es mi telefono', 'no es mi celular',
        ]) || ($hasCorrectionVerb && $this->containsAny($normalized, ['telefono', 'celular', 'contacto']));

        if ($phoneCue) {
            $fields[] = 'phone';
        }

        $zoneCue = $this->containsAny($normalized, [
            'zona es', 'mi zona', 'zona correcta', 'no es la zona', 'no es mi zona',
            'cambia la zona', 'corrige la zona', 'envialo a', 'enviar a la zona',
        ]) || ($hasCorrectionVerb && $this->containsAny($normalized, ['zona']));

        if ($zoneCue) {
            $fields[] = 'zone';
        }

        $orderTypeCue = $this->containsAny($normalized, [
            'no es domicilio', 'no a domicilio', 'no es delivery', 'no es para llevar',
            'no es retirar', 'no retiro', 'no es recoger', 'en realidad es domicilio',
            'en realidad es retirar', 'en realidad es para llevar', 'no es a domicilio',
        ]) || ($hasCorrectionVerb && $this->containsAny($normalized, ['domicilio', 'delivery', 'retirar', 'recoger', 'llevar']));

        if ($orderTypeCue) {
            $fields[] = 'order_type';
        }

        return array_values(array_unique($fields));
    }

    /**
     * Aplica correcciones explícitas aun cuando el dato ya estaba guardado, para
     * que el cliente pueda cambiar nombre, teléfono o dirección cuando quiera.
     *
     * @param  array<int, Zone>  $zones
     * @param  array<int, Product>  $products
     */
    private function applyExplicitCorrections(array &$draft, string $text, string $normalized, array $zones = [], array $products = []): void
    {
        $corrections = $this->explicitCorrections($normalized);

        if ($corrections === []) {
            return;
        }

        if (in_array('name', $corrections, true)) {
            $name = $this->labeledName($text) ?? $this->extractName($normalized);

            if ($name === null && $this->looksLikeNameAnswer($text, $normalized, $zones, $products)) {
                $name = $this->plainName($text);
            }

            if ($name !== null) {
                $draft['customer_name'] = $name;
                $draft['customer_name_auto'] = false;
            }
        }

        if (in_array('phone', $corrections, true)) {
            $phone = $this->extractPhone($normalized);

            if ($phone !== null) {
                $draft['customer_phone'] = $phone;
                $draft['customer_phone_auto'] = false;
                $draft['customer_phone_is_whatsapp'] = false;
            }
        }

        if (in_array('address', $corrections, true)) {
            $address = $this->addressFromAnswer($text, $normalized);

            if ($address !== null) {
                $draft['customer_address'] = $address;
                $draft['customer_address_auto'] = false;
            }
        }

        if (in_array('order_type', $corrections, true)) {
            $orderType = $this->correctedOrderType($normalized);

            if ($orderType !== null) {
                $draft['order_type'] = $orderType;
            }
        }

        if (in_array('zone', $corrections, true)) {
            $this->applyZone($draft, $normalized, $zones, true, true);
        }
    }

    private function correctedOrderType(string $normalized): ?string
    {
        // El canal solo acepta domicilio; cualquier intento de cambio de
        // modalidad mantiene el pedido como domicilio.
        return OrderCreationService::ORDER_TYPE_DELIVERY;
    }

    private function itemsSignature(array $items): string
    {
        $parts = [];

        foreach ($items as $item) {
            $comboId = (int) ($item['combo_id'] ?? 0);
            $key = $comboId > 0 ? 'c'.$comboId : 'p'.(int) ($item['product_id'] ?? 0);
            $parts[] = $key.'x'.(int) ($item['quantity'] ?? 0);
        }

        sort($parts);

        return implode('|', $parts);
    }

    private function applyPayment(array &$draft, string $normalized, array $paymentMethods = []): void
    {
        $wantsCash = $this->messageIndicatesCash($normalized);

        if ($wantsCash) {
            if ($this->paymentMethodEnabled('efectivo', $paymentMethods)) {
                if ($draft['payment_method'] === null) {
                    $draft['payment_method'] = 'efectivo';
                }

                $draft['cash_requested'] = false;
            } else {
                // El restaurante no recibe efectivo: no completamos el pago con
                // efectivo. Dejamos constancia para explicarle al cliente y
                // ofrecerle los métodos de pago realmente habilitados.
                $draft['cash_requested'] = true;

                if (strtolower(trim((string) ($draft['payment_method'] ?? ''))) === 'efectivo') {
                    $draft['payment_method'] = null;
                }
            }
        } elseif ($draft['payment_method'] === null) {
            $picked = null;

            // Tolerancia a errores de escritura: "neki", "efetivo",
            // "transf", "davi", etc. deben elegir el medio correcto.
            if ($this->containsAnyFuzzy($normalized, ['nequi', 'neki'], 1)) {
                $picked = 'nequi';
            } elseif ($this->containsAnyFuzzy($normalized, ['daviplata'], 1) || preg_match('/\bdavi\b/', $normalized) === 1) {
                $picked = 'daviplata';
            } elseif ($this->containsAny($normalized, ['bre-b', 'bre b', 'breb', 'llave bre', 'llave'])) {
                $picked = 'bre_b';
            } elseif ($this->containsAnyFuzzy($normalized, ['transferencia', 'transferi', 'transferir', 'bancolombia', 'consignacion', 'consignar', 'billetera', 'wallet', 'transf', 'transfer'], 1)) {
                $picked = 'transferencia';
            } elseif ($this->containsAnyFuzzy($normalized, ['tarjeta', 'datafono', 'debito', 'credito'], 1)) {
                $picked = 'tarjeta';
            }

            if ($picked !== null) {
                if ($this->paymentMethodEnabled($picked, $paymentMethods)) {
                    $draft['payment_method'] = $picked;
                } elseif ($this->paymentMethodEnabled('transferencia', $paymentMethods)) {
                    $draft['payment_method'] = 'transferencia';
                } else {
                    $draft['payment_method'] = $picked;
                }
            }
        }

        if ($draft['payment_reference'] === null) {
            $draft['payment_reference'] = $this->extractReference($normalized);
        }

        // Con efectivo en domicilio el cliente puede indicar con cuánto paga
        // para que el restaurante prepare el cambio. Es opcional.
        if (
            strtolower(trim((string) ($draft['payment_method'] ?? ''))) === 'efectivo'
            && trim((string) ($draft['cash_change'] ?? '')) === ''
        ) {
            $cashChange = $this->extractCashChange($normalized);

            if ($cashChange !== null) {
                $draft['cash_change'] = $cashChange;
            }
        }
    }

    private function messageIndicatesCash(string $normalized): bool
    {
        // "cash" se compara exacto: "casa" (muy común en direcciones) está a
        // distancia 1 y no debe interpretarse como pago en efectivo.
        return $this->containsAnyFuzzy($normalized, [
            'efectivo', 'contraentrega', 'contra entrega', 'pago al recibir', 'pago en el local',
        ], 1) || $this->containsAny($normalized, ['cash']);
    }

    /**
     * @param  array<int, string>  $paymentMethods
     */
    private function paymentMethodEnabled(string $method, array $paymentMethods): bool
    {
        // Si el contexto no trae métodos configurados no bloqueamos: preferimos
        // no impedir el pedido cuando no hay información para decidir.
        if ($paymentMethods === []) {
            return true;
        }

        return in_array(strtolower(trim($method)), $paymentMethods, true);
    }

    private function extractCashChange(string $normalized): ?string
    {
        // normalize() borra puntos y comas, así que "50.000" llega como
        // "50 000". Aceptamos miles con espacio y también montos sin separar.
        $amount = '(\d{1,3}(?:[ .,]\d{3})+|\d{3,7})';

        foreach ([
            '/\b(?:pago|abono|pagar|tengo|llego)\s+con\s+\$?\s*'.$amount.'\b/u',
            '/\bcambio\s+de\s+\$?\s*'.$amount.'\b/u',
            '/\bbillete\s+de\s+\$?\s*'.$amount.'\b/u',
            '/\bcon\s+\$?\s*'.$amount.'\b/u',
        ] as $pattern) {
            if (preg_match($pattern, $normalized, $match) === 1) {
                return preg_replace('/\D+/', '', $match[1]) ?: null;
            }
        }

        // Montos abreviados como "50mil", "50 mil" o "50k".
        $multiples = '(\d{1,4})\s*(?:mil|k)\b';

        foreach ([
            '/\b(?:pago|abono|pagar|tengo|llego)\s+con\s+\$?\s*'.$multiples.'/u',
            '/\bcon\s+\$?\s*'.$multiples.'/u',
            '/\b'.$multiples.'/u',
        ] as $pattern) {
            if (preg_match($pattern, $normalized, $match) === 1) {
                return (string) ((int) $match[1] * 1000);
            }
        }

        return null;
    }

    private function requiresPaymentProof(array $draft): bool
    {
        if (($draft['payment_proofs_enabled'] ?? true) === false) {
            return false;
        }

        return in_array(strtolower(trim((string) ($draft['payment_method'] ?? ''))), [
            'transferencia', 'billetera', 'nequi', 'daviplata', 'bre_b',
        ], true);
    }

    private function reportsPaymentProof(string $normalized, array $draft): bool
    {
        if ($this->containsAny($normalized, [
            'no tengo comprobante', 'sin comprobante', 'no envie comprobante', 'no lo envie',
        ])) {
            return false;
        }

        if (! empty($draft['payment_confirmed'])) {
            return true;
        }

        if (is_array($draft['payment_proof'] ?? null) && $draft['payment_proof'] !== []) {
            return true;
        }

        if (trim((string) ($draft['payment_reference'] ?? '')) !== '') {
            return true;
        }

        return $this->containsAny($normalized, [
            'ya transferi', 'ya pague', 'pago realizado', 'pago hecho', 'transferencia realizada',
            'te envie el comprobante', 'adjunto comprobante', 'comprobante enviado',
            'pago confirmado', 'pago validado', 'pago aprobado', 'transferencia confirmada',
            'comprobante de pago',
        ]);
    }

    private function paymentAccountDetails(array $draft, array $context): ?string
    {
        if (! $this->requiresPaymentProof($draft)) {
            return null;
        }

        return $this->accountDetailsForMethod(
            strtolower(trim((string) ($draft['payment_method'] ?? ''))),
            $context
        );
    }

    /**
     * Datos de la cuenta/billetera para un método concreto, usado tanto en el
     * resumen como cuando hay que ofrecer una alternativa a un pago no admitido.
     */
    private function accountDetailsForMethod(string $method, array $context): ?string
    {
        $methods = is_array($context['metodos_pago'] ?? null) ? $context['metodos_pago'] : [];
        $details = null;

        foreach ($methods as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            if (strtolower(trim((string) ($candidate['metodo'] ?? ''))) === $method) {
                $details = $candidate;

                break;
            }
        }

        if ($details === null) {
            foreach ($methods as $candidate) {
                if (! is_array($candidate)) {
                    continue;
                }

                if (
                    ($candidate['llave'] ?? null) !== null
                    || ($candidate['numero'] ?? null) !== null
                    || ($candidate['alias'] ?? null) !== null
                    || ($candidate['cbu_cvu'] ?? null) !== null
                ) {
                    $details = $candidate;

                    break;
                }
            }
        }

        if ($details === null) {
            return null;
        }

        $lines = ['Datos para el pago:'];
        $holder = trim((string) ($details['titular'] ?? ''));
        $entity = trim((string) ($details['entidad'] ?? $details['banco'] ?? $details['billetera'] ?? ''));
        $llave = trim((string) ($details['llave'] ?? $details['alias'] ?? ''));
        $numero = trim((string) ($details['numero'] ?? $details['numero_cuenta'] ?? $details['account_number'] ?? $details['cbu_cvu'] ?? $details['cbu'] ?? $details['cvu'] ?? ''));
        $instruccion = trim((string) ($details['instruccion'] ?? ''));

        if ($holder !== '') {
            $lines[] = 'Titular: '.$holder;
        }

        if ($entity !== '') {
            $lines[] = 'Entidad / Billetera: '.$entity;
        }

        if ($llave !== '') {
            $lines[] = 'Llave / Alias: '.$llave;
        }

        if ($numero !== '') {
            $lines[] = 'Número / Cuenta: '.$numero;
        }

        if ($instruccion !== '') {
            $lines[] = $instruccion;
        }

        return count($lines) > 1 ? implode("\n", $lines) : null;
    }

    /**
     * Explica que el restaurante no recibe efectivo, muestra la alternativa de
     * pago disponible y pregunta si desea continuar por transferencia o cancelar.
     *
     * @param  array<int, string>  $paymentMethods
     */
    private function cashUnavailableText(array $context, array $paymentMethods, ?Restaurant $restaurant = null): string
    {
        $scheduled = $restaurant instanceof Restaurant
            && $restaurant->cashEnabled()
            && $restaurant->cashWindow() !== null;

        $lines = [$scheduled
            ? 'En este horario solo recibimos pagos por transferencia.'
            : 'Este restaurante no recibe pagos en efectivo.'];

        if ($scheduled) {
            $label = $restaurant->cashWindowLabel();

            if ($label !== null) {
                $lines[] = 'El pago en efectivo está disponible '.$label.'.';
            }
        }

        $details = $this->accountDetailsForMethod('transferencia', $context);

        if ($details !== null) {
            $lines[] = $details;
            $lines[] = '¿Quieres continuar pagando por transferencia o prefieres cancelar el pedido?';

            return implode("\n\n", $lines);
        }

        if ($this->paymentMethodEnabled('transferencia', $paymentMethods) || $this->paymentMethodEnabled('billetera', $paymentMethods)) {
            $lines[] = 'Puedes continuar con pago por transferencia.';
            $lines[] = '¿Quieres continuar pagando por transferencia o prefieres cancelar el pedido?';

            return implode("\n\n", $lines);
        }

        $available = $this->paymentMethodsText($paymentMethods);
        $lines[] = $available !== ''
            ? 'Métodos de pago disponibles: '.$available.'.'
            : 'No hay otros métodos de pago configurados.';
        $lines[] = '¿Quieres cancelar el pedido o pagar con otro método?';

        return implode("\n\n", $lines);
    }

    private function applyNotes(array &$draft, string $normalized, array $products = []): void
    {
        $position = $this->matchPosition($normalized, 'nota');

        if ($position !== null) {
            $explicit = trim(substr($normalized, $position + strlen('nota')));

            if ($explicit !== '') {
                $this->rememberNote($draft, $explicit);

                return;
            }
        }

        if (! $this->isActiveDraft($draft)) {
            return;
        }

        // Preferencias/adicionales expresados en medio del flujo se guardan
        // como nota y se confirman sin descartar los datos ya cargados.
        $preference = $this->preferenceNote($normalized, $products);

        if ($preference !== null) {
            $this->rememberNote($draft, $preference);
        }
    }

    private function rememberNote(array &$draft, string $note): void
    {
        $note = trim($note);

        if ($note === '') {
            return;
        }

        $current = trim((string) ($draft['notes'] ?? ''));

        // No re-confirmar ni duplicar una nota idéntica.
        if ($current !== '' && str_contains(Str::lower($current), Str::lower($note))) {
            return;
        }

        $draft['notes'] = Str::limit($current === '' ? $note : $current.'. '.$note, 400, '');
        $draft['last_note_change'] = 'Listo, lo anoté: '.$note.'.';
    }

    private function preferenceNote(string $normalized, array $products = []): ?string
    {
        $normalized = trim($normalized);

        if ($normalized === '') {
            return null;
        }

        // Cues explícitos de adicional, acompañamiento o preferencia.
        $cues = [
            'adicional', 'adicionales', 'extra', 'extras', 'agregado', 'agregados',
            'agregale', 'agregar', 'agrega', 'anademe', 'anade', 'anadir',
            'sumale', 'sumar', 'incluye', 'incluir',
            'acompanado', 'acompanada', 'acompanados', 'acompanadas', 'acompanamiento',
            'para acompanar', 'de acompanamiento', 'como acompanamiento',
            'bien asado', 'bien asada', 'bien frito', 'bien frita', 'bien cocido', 'bien cocida',
            'termino medio', 'termino tres cuartos', 'poco cocido', 'poco cocida',
        ];

        if ($this->containsAny($normalized, $cues)) {
            return $this->cleanPreference($normalized);
        }

        if (str_starts_with($normalized, 'sin ')) {
            return $this->cleanPreference($normalized);
        }

        // "con patacones", "con papas a la francesa", "con maduro" (mensaje aparte).
        if (str_starts_with($normalized, 'con ')) {
            $rest = trim(substr($normalized, 4));

            if ($rest !== '' && $this->looksLikeSidePhrase($rest)) {
                return $this->cleanPreference($normalized);
            }

            return null;
        }

        // Pedido y adicional en el mismo mensaje:
        // "1 pargo frito con patacones y arroz", "pizza más papas".
        if ($this->mentionsOrderedDish($normalized, $products)) {
            $clause = $this->complementClause($normalized, $products);

            if ($clause !== null) {
                return $clause;
            }
        }

        return null;
    }

    /**
     * Extrae el tramo de acompañamiento de un mensaje que también trae el plato
     * ("pargo frito con patacones y arroz" => "con patacones y arroz").
     *
     * @param  array<int, Product>  $products
     */
    private function complementClause(string $normalized, array $products = []): ?string
    {
        if (preg_match('/\b(?:con|mas|ademas)\s+(.+)$/u', $normalized, $match) !== 1) {
            return null;
        }

        $tail = trim($match[1]);

        if ($tail === '' || ! $this->looksLikeSidePhrase($tail)) {
            return null;
        }

        // Si el tramo es en realidad otro plato ("con ceviche mixto") no es nota.
        if ($this->mentionsOrderedDish($tail, $products)) {
            return null;
        }

        if ($this->looksLikePaymentSegment($tail) || $this->looksLikeAddressSegment($tail)) {
            return null;
        }

        return 'con '.$tail;
    }

    /**
     * Indica si el mensaje menciona un plato real (no solo una palabra genérica
     * de acompañamiento como "arroz" o "papas").
     *
     * @param  array<int, Product>  $products
     */
    private function mentionsOrderedDish(string $normalized, array $products = []): bool
    {
        if ($normalized === '') {
            return false;
        }

        foreach ($this->aliases($products) as $productId => $productAliases) {
            $product = $products[$productId] ?? null;
            $fullName = $product instanceof Product ? $this->normalize((string) $product->name) : '';

            foreach ($productAliases as $alias) {
                if ($alias === '' || $this->matchPosition($normalized, $alias) === null) {
                    continue;
                }

                if ($alias === $fullName) {
                    return true;
                }

                $alias = trim($alias);
                $singular = str_ends_with($alias, 's') ? substr($alias, 0, -1) : $alias;

                if (! in_array($alias, self::GENERIC_SIDE_WORDS, true) && ! in_array($singular, self::GENERIC_SIDE_WORDS, true)) {
                    return true;
                }
            }
        }

        return $this->hasOrderIntent($normalized);
    }

    private function looksLikeSidePhrase(string $rest): bool
    {
        $rest = trim($rest);

        if ($rest === '') {
            return false;
        }

        $words = preg_split('/\s+/', $rest) ?: [];

        if (count($words) > 6) {
            return false;
        }

        if ($this->containsAny($rest, self::GENERIC_SIDE_WORDS)) {
            return true;
        }

        if ($this->containsAny($rest, [
            'bien', 'extra', 'termino', 'poco', 'bastante', 'mas', 'sin', 'para compartir',
        ])) {
            return true;
        }

        // Frases cortas ("con patacones") que no parecen otro dato del pedido.
        return count($words) <= 3 && ! $this->containsAny($rest, [
            'direccion', 'telefono', 'nombre', 'zona', 'pago', 'efectivo', 'domicilio',
            'retiro', 'local', 'gusto', 'placer', 'permiso', 'razon',
        ]);
    }

    private function cleanPreference(string $text): string
    {
        $text = preg_replace('/^(?:quiero|quisiera|dame|necesito|me gustaria|por favor)\s+/u', '', $text) ?? $text;
        $text = preg_replace('/^(?:agregale|agregar|agrega|anademe|anade|anadir|sumale|sumar|incluye|incluir)\s+/u', '', $text) ?? $text;
        $text = preg_replace('/^(?:un|una|el|la|los|las)\s+/u', '', $text) ?? $text;

        return trim($text);
    }

    /**
     * Motivo para pasar la conversación a revisión/humano, si aplica.
     */
    private function handoffReason(string $normalized): ?string
    {
        if ($normalized === '') {
            return null;
        }

        if ($this->containsAny($normalized, [
            'hablar con una persona', 'hablar con alguien', 'agente humano', 'persona real',
            'un humano', 'encargado', 'gerente', 'supervisor', 'administrador',
            'queja', 'reclamo', 'servicio al cliente', 'atencion al cliente',
        ])) {
            return 'El cliente pidió hablar con el encargado.';
        }

        if ($this->containsAny($normalized, [
            'descuento', 'rebaja', 'rebajame', 'gratis', 'regalame', 'fiado',
            'sin pagar', 'cortesia', 'precio especial', 'dos por uno', '2x1',
            'promocion especial', 'cambia el precio', 'bajale el precio',
        ])) {
            return Str::limit('Solicitud fuera de lo común: '.$normalized, 160, '');
        }

        return null;
    }

    /**
     * Marca el pedido en revisión, deja una nota con el motivo, registra la
     * solicitud en la sección de pedidos y avisa por WhatsApp al restaurante y
     * a los números encargados (los mismos que validan pagos).
     */
    private function applyHandoff(Restaurant $restaurant, array &$draft, string $reason, ?string $customerMessage = null): ?string
    {
        $reason = trim($reason);

        if ($reason === '') {
            return null;
        }

        $customerMessage = trim((string) ($customerMessage ?? ''));
        $alreadyFlagged = ! empty($draft['needs_review']);

        $draft['needs_review'] = true;
        $draft['needs_human'] = true;
        $draft['review_reason'] = $reason;
        $draft['review_customer_message'] = $customerMessage !== '' ? Str::limit($customerMessage, 300, '') : null;

        if (($draft['status'] ?? null) !== 'completed') {
            $draft['status'] = 'review';
        }

        $currentNotes = trim((string) ($draft['notes'] ?? ''));
        $note = 'Revisión: '.$reason;

        if ($customerMessage !== '') {
            $note .= ' | Mensaje cliente: '.$customerMessage;
        }

        if (! str_contains(Str::lower($currentNotes), Str::lower($reason))) {
            $draft['notes'] = Str::limit($currentNotes === '' ? $note : $currentNotes.'. '.$note, 400, '');
        }

        $notified = false;

        if (! $alreadyFlagged) {
            $this->recordHumanRequestEvent($restaurant, $draft, $reason, $customerMessage);
            $notified = $this->notifyManager($restaurant, $draft, $reason, $customerMessage);
        }

        if ($notified) {
            return 'Dejo tu caso en revisión y aviso al encargado del local.';
        }

        $contact = $this->restaurantContactPhone($restaurant);

        if ($contact !== null) {
            return 'Dejo tu caso en revisión. Para ayuda directa contáctanos al '.$contact.'.';
        }

        return 'Dejo tu caso en revisión en el restaurante.';
    }

    private function recordHumanRequestEvent(Restaurant $restaurant, array $draft, string $reason, string $customerMessage): void
    {
        try {
            $restaurant->loadMissing('business');
            $business = $restaurant->business;

            if ($business === null) {
                return;
            }

            $customer = $this->displayPhone($draft);
            $description = 'Solicitud de atención humana por WhatsApp'
                .($customer !== '' ? ' de '.$customer : '')
                .': '.$reason;

            TenantEvent::record($business, 'whatsapp_human_request', Str::limit($description, 500, ''), [
                'restaurant_id' => $restaurant->id,
                'customer_phone' => $customer,
                'reason' => $reason,
                'message' => $customerMessage,
            ]);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp: no se pudo registrar la solicitud de atención humana en pedidos.', [
                'restaurant_id' => $restaurant->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function notifyManager(Restaurant $restaurant, array $draft, string $reason, string $customerMessage = ''): bool
    {
        try {
            $recipients = $this->handoffNotificationRecipients($restaurant);

            if ($recipients === []) {
                Log::warning('WhatsApp: no hay teléfonos del restaurante o encargados configurados para la alerta.', [
                    'restaurant_id' => $restaurant->id,
                ]);

                return false;
            }

            $customer = $this->displayPhone($draft);
            $lines = [
                '🚨 *Aviso:* un cliente solicita atención humana.',
                'Motivo: '.$reason,
            ];

            if ($customerMessage !== '') {
                $lines[] = 'Mensaje: '.$customerMessage;
            }

            if ($customer !== '') {
                $lines[] = 'Contacto del cliente: '.$customer;
            }

            $lines[] = 'Ver solicitud en Pedidos: '.url('/app/operacion/pedidos');

            $text = implode("\n", $lines);
            $anySent = false;

            foreach ($recipients as $phone) {
                try {
                    $result = app(WhatsAppNotificationService::class)->send($restaurant, $phone, $text, [
                        'event' => 'manager_alert',
                        'restaurant_id' => $restaurant->id,
                        'channel' => 'whatsapp',
                        'source' => 'whatsapp_ai_review',
                    ]);

                    if ((bool) ($result['success'] ?? false) && empty($result['requires_manual_action'])) {
                        $anySent = true;
                    }
                } catch (\Throwable $e) {
                    Log::warning('WhatsApp: no se pudo avisar a un encargado del restaurante.', [
                        'restaurant_id' => $restaurant->id,
                        'phone' => $phone,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return $anySent;
        } catch (\Throwable $e) {
            Log::warning('WhatsApp: no se pudo avisar al encargado.', [
                'restaurant_id' => $restaurant->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Destinos de la alerta: teléfonos del restaurante, encargado configurado
     * y números activos que validan pagos.
     *
     * @return array<int, string>
     */
    private function handoffNotificationRecipients(Restaurant $restaurant): array
    {
        $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];
        $candidates = [];

        foreach (['manager_phone', 'owner_phone', 'admin_phone', 'notification_phone'] as $key) {
            $candidates[] = $config[$key] ?? null;
        }

        $candidates[] = config('services.whatsapp.manager_phone');
        $candidates[] = $restaurant->phone ?? null;

        try {
            foreach ($restaurant->paymentValidators()->where('active', true)->pluck('phone') as $phone) {
                $candidates[] = $phone;
            }
        } catch (\Throwable $e) {
            // La tabla puede no existir en instalaciones muy antiguas.
        }

        $recipients = [];

        foreach ($candidates as $candidate) {
            $value = trim((string) ($candidate ?? ''));

            if ($value === '') {
                continue;
            }

            $digits = preg_replace('/\D+/', '', $value) ?? '';

            if ($digits === '') {
                continue;
            }

            $recipients[$digits] = $value;
        }

        return array_values($recipients);
    }

    private function restaurantContactPhone(Restaurant $restaurant): ?string
    {
        $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];

        foreach ([
            $this->managerPhone($restaurant),
            $restaurant->phone ?? null,
            $restaurant->whatsapp ?? null,
            $config['whatsapp'] ?? null,
        ] as $candidate) {
            $value = trim((string) ($candidate ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function managerPhone(Restaurant $restaurant): ?string
    {
        $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];

        foreach (['manager_phone', 'owner_phone', 'admin_phone', 'notification_phone'] as $key) {
            $value = trim((string) ($config[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        $global = trim((string) config('services.whatsapp.manager_phone', ''));

        return $global !== '' ? $global : null;
    }

    /**
     * @param  array<int, Product>  $products
     * @param  array<int, string>  $missing
     * @return array<int, Product>
     */
    private function clarificationCandidates(string $normalized, array $products, array $missing, bool $isQuestion, bool $isReceiptMedia): array
    {
        if ($isQuestion || $isReceiptMedia || $normalized === '' || $products === []) {
            return [];
        }

        if ($this->isConfirmation($normalized) || $this->isControlReply($normalized)) {
            return [];
        }

        if ($this->hasCancelIntent($normalized)) {
            return [];
        }

        $pendingField = $this->firstMissingField($missing);
        $ordering = $this->hasOrderIntent($normalized)
            || $pendingField === 'items'
            || $this->mentionsQuantity($normalized);

        if (! $ordering) {
            return [];
        }

        return $this->productClarification($normalized, $products);
    }

    /**
     * Devuelve los platos candidatos cuando el texto coincide con varios y no
     * con el nombre completo de uno solo.
     *
     * @param  array<int, Product>  $products
     * @return array<int, Product>
     */
    private function productClarification(string $normalized, array $products): array
    {
        $fullMatches = [];
        $tokenMatches = [];

        foreach ($products as $productId => $product) {
            $name = $this->normalize((string) $product->name);

            if ($name === '') {
                continue;
            }

            if ($this->matchPosition($normalized, $name) !== null) {
                $fullMatches[(int) $productId] = $product;

                continue;
            }

            foreach (preg_split('/\s+/', $name) ?: [] as $word) {
                if (mb_strlen($word) < 4) {
                    continue;
                }

                if (preg_match('/\b'.preg_quote($word, '/').'s?\b/u', $normalized) === 1) {
                    $tokenMatches[(int) $productId] = $product;

                    break;
                }

                $threshold = mb_strlen($word) >= 8 ? 2 : 1;
                $fuzzyMatched = false;

                foreach (preg_split('/\s+/', $normalized) ?: [] as $responseToken) {
                    if (mb_strlen($responseToken) >= 4
                        && abs(mb_strlen($responseToken) - mb_strlen($word)) <= $threshold
                        && levenshtein($responseToken, $word) <= $threshold) {
                        $fuzzyMatched = true;

                        break;
                    }
                }

                if ($fuzzyMatched) {
                    $tokenMatches[(int) $productId] = $product;

                    break;
                }
            }
        }

        // Si el cliente nombró al menos un plato completo, la elección es clara.
        if ($fullMatches !== []) {
            return [];
        }

        $candidates = array_values($tokenMatches);

        return count($candidates) >= 2 ? $candidates : [];
    }

    /**
     * Resuelve la respuesta del cliente a una aclaración pendiente usando solo
     * las opciones que se le ofrecieron. Acepta número/ordinal ("1", "el
     * primero"), abreviaturas y parte distintiva del nombre ("frito", "a la
     * plancha"). Devuelve la opción solo cuando la respuesta apunta sin
     * ambigüedad a una de ellas; si empata o no coincide, devuelve null.
     *
     * @param  array<int, array{id?: int|string, name?: string}>  $pending
     * @param  array<int, Product>  $products
     * @return array{product: Product, quantity: int}|null
     */
    private function resolvePendingClarification(string $normalized, array $pending, array $products): ?array
    {
        if ($normalized === '' || $pending === []) {
            return null;
        }

        $productById = [];

        foreach ($products as $product) {
            $productById[(int) $product->id] = $product;
        }

        $options = [];

        foreach (array_values($pending) as $index => $option) {
            $id = (int) ($option['id'] ?? 0);
            $name = $this->normalize((string) ($option['name'] ?? ''));

            if (isset($productById[$id]) && $name === '') {
                $name = $this->normalize((string) $productById[$id]->name);
            }

            if (! isset($productById[$id]) || $name === '') {
                continue;
            }

            $options[] = [
                'id' => $id,
                'name' => $name,
                'product' => $productById[$id],
                'position' => $index,
            ];
        }

        if ($options === []) {
            return null;
        }

        $index = $this->clarificationIndexSelection($normalized, count($options));

        if ($index !== null && isset($options[$index])) {
            return ['product' => $options[$index]['product'], 'quantity' => 1];
        }

        $bestScore = null;
        $best = [];

        foreach ($options as $option) {
            $score = $this->clarificationNameScore($normalized, $option['name']);

            if ($score === null) {
                continue;
            }

            if ($bestScore === null || $score > $bestScore) {
                $bestScore = $score;
                $best = [$option];
            } elseif ($score === $bestScore) {
                $best[] = $option;
            }
        }

        if (count($best) !== 1) {
            return null;
        }

        return [
            'product' => $best[0]['product'],
            'quantity' => $this->clarificationQuantity($normalized),
        ];
    }

    /**
     * Reconstruye las opciones originales como objetos Product para volver a
     * preguntar exactamente lo mismo.
     *
     * @param  array<int, array{id?: int|string, name?: string}>  $pending
     * @param  array<int, Product>  $products
     * @return array<int, Product>
     */
    private function pendingClarificationProducts(array $pending, array $products): array
    {
        $productById = [];

        foreach ($products as $product) {
            $productById[(int) $product->id] = $product;
        }

        $result = [];

        foreach ($pending as $option) {
            $id = (int) ($option['id'] ?? 0);

            if (isset($productById[$id])) {
                $result[] = $productById[$id];
            }
        }

        return $result;
    }

    /**
     * Selección por número u ordinal ("1", "opción 2", "el primero",
     * "el último"). Devuelve el índice base cero de la opción elegida.
     */
    private function clarificationIndexSelection(string $response, int $count): ?int
    {
        $response = trim($response);

        if ($response === '' || $count < 1) {
            return null;
        }

        if (preg_match('/^(\d{1,2})$/', $response, $match) === 1) {
            $index = (int) $match[1] - 1;

            return $index >= 0 && $index < $count ? $index : null;
        }

        if (preg_match('/\b(?:opcion|numero|num|alternativa)\s*(\d{1,2})\b/', $response, $match) === 1) {
            $index = (int) $match[1] - 1;

            return $index >= 0 && $index < $count ? $index : null;
        }

        $ordinals = [
            'primero' => 0, 'primera' => 0,
            'segundo' => 1, 'segunda' => 1,
            'tercero' => 2, 'tercera' => 2,
            'cuarto' => 3, 'cuarta' => 3,
            'quinto' => 4, 'quinta' => 4,
            'sexto' => 5, 'sexta' => 5,
            'ultimo' => $count - 1, 'ultima' => $count - 1,
        ];

        foreach ($ordinals as $word => $index) {
            if (preg_match('/\b'.$word.'\b/u', $response) === 1) {
                return $index >= 0 && $index < $count ? $index : null;
            }
        }

        if (isset(self::NUMBER_WORDS[$response])) {
            $index = self::NUMBER_WORDS[$response] - 1;

            return $index >= 0 && $index < $count ? $index : null;
        }

        return null;
    }

    /**
     * Puntúa cuánto se parece la respuesta al nombre de una opción. Coincidir
     * de lleno pesa más que una palabra distintiva o una abreviatura.
     */
    private function clarificationNameScore(string $response, string $name): ?int
    {
        if ($response === '' || $name === '') {
            return null;
        }

        if ($response === $name) {
            return 100;
        }

        if (mb_strlen($name) >= 4 && mb_strpos($response, $name) !== false) {
            return 90;
        }

        $responseTokens = $this->clarificationTokens($response);
        $nameTokens = $this->clarificationTokens($name);

        if ($responseTokens === [] || $nameTokens === []) {
            return null;
        }

        $score = 0;

        foreach ($nameTokens as $nameToken) {
            foreach ($responseTokens as $responseToken) {
                if ($responseToken === $nameToken) {
                    $score = max($score, 20);

                    continue;
                }

                if (mb_strlen($responseToken) >= 3
                    && mb_strlen($nameToken) >= 3
                    && (str_starts_with($nameToken, $responseToken) || str_starts_with($responseToken, $nameToken))) {
                    $score = max($score, 10);
                }

                if (mb_strlen($responseToken) >= 4 && mb_strlen($nameToken) >= 4) {
                    $threshold = mb_strlen($nameToken) >= 8 ? 2 : 1;

                    if (abs(mb_strlen($responseToken) - mb_strlen($nameToken)) <= $threshold
                        && levenshtein($responseToken, $nameToken) <= $threshold) {
                        $score = max($score, 15);
                    }
                }
            }
        }

        return $score > 0 ? $score : null;
    }

    /**
     * @return array<int, string>
     */
    private function clarificationTokens(string $text): array
    {
        $tokens = preg_split('/\s+/', trim($text)) ?: [];
        $result = [];

        foreach ($tokens as $token) {
            if ($token === '' || mb_strlen($token) < 3) {
                continue;
            }

            if (in_array($token, self::CLARIFICATION_STOPWORDS, true)) {
                continue;
            }

            $result[] = $token;
        }

        return $result;
    }

    private function clarificationQuantity(string $normalized): int
    {
        if (preg_match('/\b(?:x|por)\s*(\d{1,2})\b/', $normalized, $match) === 1) {
            return max(1, min(self::MAX_QUANTITY, (int) $match[1]));
        }

        if (preg_match('/^\s*(\d{1,2})\b/', $normalized, $match) === 1) {
            return max(1, min(self::MAX_QUANTITY, (int) $match[1]));
        }

        foreach (preg_split('/\s+/', trim($normalized)) ?: [] as $word) {
            if (isset(self::NUMBER_WORDS[$word])) {
                return max(1, min(self::MAX_QUANTITY, self::NUMBER_WORDS[$word]));
            }
        }

        return 1;
    }

    /**
     * @param  array<int, Product>  $candidates
     */
    private function clarificationText(array $candidates): string
    {
        $names = array_map(static fn (Product $product): string => (string) $product->name, $candidates);

        if (count($names) === 2) {
            return 'No estoy seguro. ¿Te refieres a '.$names[0].' o a '.$names[1].'?';
        }

        return 'No estoy seguro de cuál plato quieres. ¿Te refieres a '.$this->humanList($names).'?';
    }

    /**
     * Resuelve la confirmación pendiente de un plato escrito solo por su
     * nombre. Hasta que el cliente confirme, agregue una cantidad o lo niegue,
     * el flujo no avanza.
     *
     * @param  array<string, mixed>  $state
     * @param  array<int, Product>  $products
     * @return array<string, mixed>|null
     */
    private function handlePendingItemConfirmation(
        Restaurant $restaurant,
        string $recipient,
        array $state,
        array &$draft,
        string $text,
        string $normalized,
        array $products,
        bool $isReceiptMedia,
    ): ?array {
        $pending = $draft['pending_item_confirmation'] ?? null;

        if (! is_array($pending) || $pending === [] || $isReceiptMedia) {
            return null;
        }

        if ($this->hasCancelIntent($normalized)) {
            return null;
        }

        $product = $products[(int) ($pending['product_id'] ?? 0)] ?? null;

        if (! $product instanceof Product) {
            $draft['pending_item_confirmation'] = null;

            return null;
        }

        $quantity = $this->pendingItemConfirmationQuantity(
            $normalized,
            max(1, (int) ($pending['quantity'] ?? 1)),
        );

        if ($quantity !== null) {
            $this->addItem($draft, $product, max(1, min(self::MAX_QUANTITY, $quantity)));
            $draft['pending_item_confirmation'] = null;

            return null;
        }

        if ($this->isNegativeItemConfirmation($normalized)) {
            $draft['pending_item_confirmation'] = null;

            return $this->clarificationResponse(
                $restaurant,
                $recipient,
                $state,
                $draft,
                $text,
                'Entendido. No agregué *'.$product->name.'*.',
                null,
                false,
            );
        }

        return $this->clarificationResponse(
            $restaurant,
            $recipient,
            $state,
            $draft,
            $text,
            $this->itemConfirmationText($product),
            null,
            false,
        );
    }

    private function itemConfirmationText(Product $product): string
    {
        return 'Vi que escribiste *'.$product->name.'*, pero necesito confirmar si quieres agregarlo. '
            .'¿Agrego *1 '.$product->name.'* a tu pedido? Responde *Sí*, *No* o la cantidad (ej. *2*).';
    }

    /**
     * Devuelve el plato cuando el mensaje completo es exactamente su nombre (o
     * un alias único), sin cantidad ni conectores.
     *
     * @param  array<int, Product>  $products
     */
    private function bareProductNameMatch(string $normalized, array $products): ?Product
    {
        if ($normalized === '') {
            return null;
        }

        $fuzzyMatches = [];

        foreach ($this->aliases($products) as $productId => $productAliases) {
            if (! isset($products[$productId])) {
                continue;
            }

            foreach ($productAliases as $alias) {
                if ($normalized === $alias) {
                    return $products[$productId];
                }

                if ($this->fuzzyWholeAliasMatch($normalized, $alias)) {
                    $fuzzyMatches[(int) $productId] = $products[$productId];
                }
            }
        }

        return count($fuzzyMatches) === 1 ? reset($fuzzyMatches) : null;
    }

    private function fuzzyWholeAliasMatch(string $normalized, string $alias): bool
    {
        $hayTokens = explode(' ', trim($normalized));
        $needleTokens = explode(' ', trim($alias));

        if (count($hayTokens) !== count($needleTokens) || $needleTokens === ['']) {
            return false;
        }

        foreach ($needleTokens as $index => $expected) {
            $candidate = $hayTokens[$index] ?? '';

            if ($candidate === $expected) {
                continue;
            }

            $expectedLength = strlen($expected);

            if ($expectedLength < 4) {
                return false;
            }

            $threshold = $expectedLength >= 8 ? 2 : 1;

            if (abs(strlen($candidate) - $expectedLength) > $threshold
                || levenshtein($candidate, $expected) > $threshold) {
                return false;
            }
        }

        return true;
    }

    private function isNegativeItemConfirmation(string $normalized): bool
    {
        return ChatMessageNormalizer::isNegative($normalized);
    }

    private function pendingItemConfirmationQuantity(string $normalized, int $default): ?int
    {
        $normalized = trim($normalized);

        if ($normalized === '') {
            return null;
        }

        if ($this->isConfirmation($normalized)) {
            return $default;
        }

        if (str_starts_with($normalized, 'si ')) {
            $rest = trim(substr($normalized, 3));

            if ($rest === '') {
                return $default;
            }

            return $this->standaloneQuantity($rest);
        }

        return $this->standaloneQuantity($normalized);
    }

    private function standaloneQuantity(string $normalized): ?int
    {
        $normalized = trim($normalized);

        if (preg_match('/^(?:x|por)\s*(\d{1,2})$/u', $normalized, $match) === 1) {
            return max(1, min(self::MAX_QUANTITY, (int) $match[1]));
        }

        if (preg_match('/^(\d{1,2})$/u', $normalized, $match) === 1) {
            return max(1, min(self::MAX_QUANTITY, (int) $match[1]));
        }

        if (isset(self::NUMBER_WORDS[$normalized])) {
            return max(1, min(self::MAX_QUANTITY, self::NUMBER_WORDS[$normalized]));
        }

        return null;
    }

    /**
     * @param  array<int, Product>  $candidates
     */
    private function clarificationResponse(
        Restaurant $restaurant,
        string $recipient,
        array $state,
        array $draft,
        string $text,
        string $replyText,
        ?string $handoffNotice = null,
        bool $appendPrompt = true,
    ): array {
        if ($handoffNotice !== null && trim($handoffNotice) !== '') {
            $replyText = $handoffNotice."\n".$replyText;
        }

        if ($appendPrompt) {
            $replyText .= "\nResponde con el nombre del plato para continuar.";
        }

        $state['draft'] = $draft;
        $state['turns'][] = [
            'role' => 'user',
            'content' => $text,
            'at' => now()->toIso8601String(),
        ];
        $state['turns'] = array_slice($state['turns'], -24);
        $this->store->put($restaurant->id, $recipient, $state);

        return [
            'draft' => $draft,
            'instruction' => '',
            'summary' => null,
            'fallback_text' => $replyText,
            'closed_text' => null,
            'order' => null,
            'confirmation_text' => null,
            'status_response' => null,
            'welcome_text' => null,
            'clarification_text' => $replyText,
            'handoff_notice' => null,
            'active' => true,
            'next_field' => null,
            'history_text' => $this->historyText($state['turns']),
            'turns' => $state['turns'],
        ];
    }

    /**
     * @param  array<int, Zone>  $zones
     */
    private function applyZone(array &$draft, string $normalized, array $zones, bool $allowNumberSelection = false, bool $force = false): void
    {
        if ($draft['order_type'] !== OrderCreationService::ORDER_TYPE_DELIVERY) {
            return;
        }

        if ($draft['zone_id'] !== null && ! $force) {
            return;
        }

        $zones = array_values($zones);

        // El cliente puede elegir la zona por su número en la lista enviada.
        if ($allowNumberSelection && $zones !== []) {
            $selection = $this->zoneNumberSelection($normalized, count($zones));

            if ($selection !== null) {
                $draft['zone_id'] = $zones[$selection - 1]->id;

                return;
            }
        }

        foreach ($zones as $zone) {
            if ($this->zoneMatchesText($normalized, $zone)) {
                $draft['zone_id'] = $zone->id;

                return;
            }
        }
    }

    /**
     * Detecta la zona cuando el cliente responde un mensaje agrupado y elige
     * con un número suelto, por ejemplo "Juan, 2, Calle 20". Solo acepta un
     * segmento que sea únicamente el número (o "zona 2"), para no confundirlo
     * con números de la dirección.
     *
     * @param  array<int, Zone>  $zones
     */
    private function applyZoneNumberFromDetails(array &$draft, string $text, array $zones): void
    {
        if (($draft['order_type'] ?? null) !== OrderCreationService::ORDER_TYPE_DELIVERY) {
            return;
        }

        if ($draft['zone_id'] !== null) {
            return;
        }

        $zones = array_values($zones);
        $count = count($zones);

        if ($count < 1) {
            return;
        }

        foreach ($this->detailSegments($text) as $segment) {
            if (preg_match('/^(?:(?:zona|opcion)\s*[:\-]?\s*)?(\d{1,2})$/iu', trim($segment), $match) !== 1) {
                continue;
            }

            $number = (int) $match[1];

            if ($number >= 1 && $number <= $count) {
                $draft['zone_id'] = $zones[$number - 1]->id;

                return;
            }
        }
    }

    private function zoneNumberSelection(string $normalized, int $count): ?int
    {
        if ($count < 1 || preg_match('/^(?:(?:zona|opcion|numero)\s+)?(\d{1,2})$/', trim($normalized), $match) !== 1) {
            return null;
        }

        $number = (int) $match[1];

        return $number >= 1 && $number <= $count ? $number : null;
    }

    private function zoneMatchesText(string $normalized, Zone $zone): bool
    {
        $zoneName = $this->normalize((string) $zone->name);

        if ($zoneName === '' || $normalized === '') {
            return false;
        }

        if ($this->fuzzyMatches($normalized, $zoneName, 1)) {
            return true;
        }

        // "Norte / Urbanización" debe coincidir aunque el cliente escriba
        // "norte", "urbanización" o "norte urbanizacion" sin la barra.
        $zoneKey = preg_replace('/[^a-z0-9]+/', '', $zoneName) ?? '';
        $haystackKey = preg_replace('/[^a-z0-9]+/', '', $normalized) ?? '';

        if ($zoneKey !== '' && $haystackKey !== '' && str_contains($haystackKey, $zoneKey)) {
            return true;
        }

        foreach (preg_split('/[^a-z0-9]+/', $zoneName, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (strlen($word) >= 4 && preg_match('/\b'.preg_quote($word, '/').'\b/', $normalized) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, Product>  $products
     * @param  array<int, Zone>  $zones
     */
    private function recalculate(array &$draft, Restaurant $restaurant, array $products, array $zones, array $combos = []): void
    {
        $items = [];

        foreach ($draft['items'] as $index => $item) {
            $comboId = (int) ($item['combo_id'] ?? 0);

            if ($comboId > 0) {
                $combo = $combos[$comboId] ?? null;

                if (! $combo instanceof Combo) {
                    unset($draft['items'][$index]);

                    continue;
                }

                $items[] = [
                    'combo_id' => (int) $combo->id,
                    'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                ];

                continue;
            }

            $product = $products[(int) ($item['product_id'] ?? 0)] ?? null;

            if ($product === null) {
                unset($draft['items'][$index]);

                continue;
            }

            $items[] = [
                'product_id' => (int) $product->id,
                'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
            ];
        }

        $draft['items'] = array_values($draft['items']);

        if ($items === []) {
            $draft['subtotal'] = 0.0;
            $draft['discount_total'] = 0.0;
            $draft['delivery_fee'] = 0.0;
            $draft['total'] = 0.0;
            $draft['promotion_id'] = null;
            $draft['promotion_label'] = null;
            $draft['promotion_hint'] = null;

            return;
        }

        $deliveryFee = 0.0;

        if ($draft['order_type'] === OrderCreationService::ORDER_TYPE_DELIVERY && $draft['zone_id'] !== null) {
            foreach ($zones as $zone) {
                if ((int) $zone->id === (int) $draft['zone_id']) {
                    $deliveryFee = (float) $zone->delivery_fee;

                    break;
                }
            }
        }

        $pricing = $this->pricing->price($restaurant, $items, $products, $deliveryFee);

        foreach ($pricing['lines'] as $index => $line) {
            if (! isset($draft['items'][$index])) {
                continue;
            }

            $draft['items'][$index]['name'] = $line['product_name'];
            $draft['items'][$index]['unit_price'] = (float) $line['unit_price'];
            $draft['items'][$index]['quantity'] = (int) $line['quantity'];
            $draft['items'][$index]['subtotal'] = $this->money((float) $line['subtotal']);
            $draft['items'][$index]['discount_total'] = $this->money((float) $line['discount_total']);
        }

        $draft['subtotal'] = $this->money((float) $pricing['subtotal']);
        $draft['discount_total'] = $this->money((float) $pricing['discount_total']);
        $draft['delivery_fee'] = $this->money((float) $pricing['delivery_fee']);
        $draft['total'] = $this->money((float) $pricing['total']);
        $draft['promotion_id'] = $pricing['promotion_id'];
        $draft['promotion_label'] = $pricing['promotion_label'];
        $draft['promotion_hint'] = $this->promotionHint($pricing['near_miss'] ?? null);
    }

    private function promotionHint(?array $nearMiss): ?string
    {
        if (! is_array($nearMiss)) {
            return null;
        }

        $label = trim((string) ($nearMiss['label'] ?? ''));
        $remaining = max(1, (int) ($nearMiss['remaining_quantity'] ?? 1));
        $savings = (float) ($nearMiss['estimated_savings'] ?? 0);

        if ($label === '' || $savings <= 0) {
            return null;
        }

        return 'Promo '.$label.': agrega '.$remaining.($remaining === 1 ? ' unidad más' : ' unidades más')
            .' y ahorra hasta '.$this->formatMoney($savings).'.';
    }

    /**
     * @param  array<int, Zone>  $zones
     * @param  array<int, string>  $paymentMethods
     * @return array<int, string>
     */
    private function missingFields(array $draft, Restaurant $restaurant, array $zones, array $paymentMethods): array
    {
        $missing = [];

        if ($draft['items'] === []) {
            $missing[] = 'items';
        }

        if ($restaurant->deliveryPausedNow() || $zones === []) {
            $missing[] = 'delivery_unavailable';

            return $missing;
        }

        if ($draft['items'] !== []) {
            if ($draft['zone_id'] === null) {
                $missing[] = 'zone';
            }

            if (trim((string) $draft['customer_address']) === '' && ! $this->hasDeliveryCoordinates($draft)) {
                $missing[] = 'address';
            }
        }

        if (trim((string) $draft['customer_name']) === '') {
            $missing[] = 'name';
        }

        if (trim((string) $draft['customer_phone']) === '') {
            $missing[] = 'phone';
        }

        if ($paymentMethods !== [] && $draft['payment_method'] === null) {
            $missing[] = 'payment_method';
        }

        return $missing;
    }

    private function status(array $draft, array $missing): string
    {
        if ($this->isCompleted($draft)) {
            return 'completed';
        }

        // Un pedido o conversación marcada para revisión (petición humana,
        // solicitud fuera de lo común o ambigüedad que no se pudo aclarar) queda
        // en estado de revisión sin bloquear el resto del flujo.
        if (! empty($draft['needs_review'])) {
            return 'review';
        }

        if ($draft['items'] === []) {
            return $this->isActiveDraft($draft) ? 'collecting_items' : 'idle';
        }

        return $missing === [] ? 'awaiting_confirmation' : 'collecting_customer';
    }

    /**
     * @param  array<int, Zone>  $zones
     * @param  array<int, string>  $paymentMethods
     * @param  array<int, string>  $missing
     */
    private function nextInstruction(array $draft, Restaurant $restaurant, array $zones, array $paymentMethods, array $missing, ?string $mapLink = null, bool $isQuestion = false): string
    {
        if ($isQuestion) {
            $hint = 'El cliente hizo una pregunta fuera del paso actual. Respóndela de forma breve y clara usando solo los datos reales del CONTEXTO (productos y descripciones, precios, zonas y tarifas de domicilio, tiempos estimados, medios de pago, dirección y horarios). No inventes precios, políticas ni datos que no estén en el contexto; si no aplica al restaurante, dilo con naturalidad.';

            if ($missing === []) {
                return $hint.' Después retoma el pedido sin sonar repetitivo: recuérdale el siguiente paso real (por ejemplo, el comprobante si falta) o invítalo a finalizar.';
            }

            if ($this->firstMissingField($missing) === 'zone' && $zones !== []) {
                return $hint.' Después de responder, vuelve a pedirle que elija la zona de entrega con la lista numerada indicando "Por favor elija escribiendo el número o el nombre", para poder avanzar.';
            }

            return $hint.' Después retoma suavemente el pedido pidiendo '.$this->fieldLabel($this->firstMissingField($missing)).', sin repetir literalmente la pregunta anterior.';
        }

        if ($missing === []) {
            return $this->requiresPaymentProof($draft)
                ? 'Presenta el resumen con los datos reales de la cuenta y pide el comprobante de pago. No pidas una confirmación extra con SI.'
                : 'Presenta el resumen breve con platos, envío, total, zona/dirección, nombre y forma de pago, y pide confirmar con Sí o que indique si quiere cambiar algo.';
        }

        // Si el cliente apenas saluda o consulta, no lo guiamos a pedir datos de
        // entrega, zona, dirección, nombre ni pago todavía.
        if (! $this->isActiveDraft($draft) && $draft['items'] === []) {
            return 'Responde de forma breve y natural a la consulta del cliente. Si muestra interés en pedir, invítalo a indicar los platos y cantidades del menú. No pidas datos de entrega, zona, dirección, nombre ni pago todavía.';
        }

        $firstMissing = $this->firstMissingField($missing);

        return match ($firstMissing) {
            'items' => 'Pide al cliente que indique los platos y cantidades del menú real. No inventes platos ni precios.',
            'delivery_unavailable' => $restaurant->deliveryPausedNow()
                ? 'El servicio a domicilio está pausado en este momento. Informa al cliente que no podemos recibir pedidos ahora, sin ofrecer retiro en el local ni listar zonas o tarifas.'
                : 'No hay zonas de domicilio disponibles. Informa al cliente que no podemos recibir pedidos a domicilio ahora, sin ofrecer retiro en el local ni listar zonas o tarifas.',
            'zone' => 'Pregunta la zona de entrega. Zonas de entrega: '.$this->zonesText($zones).'.',
            'address' => 'Pide la dirección exacta de entrega, incluyendo barrio y una referencia.'
                .($mapLink !== null ? ' Si el cliente no puede compartir ubicación por WhatsApp, comparte este enlace para que marque el punto exacto en el mapa: '.$mapLink : ''),
            'name' => 'Pide el nombre de quien recibe el pedido.',
            'phone' => 'Pide un teléfono de contacto.',
            'payment_method' => 'Pregunta el método de pago. Opciones: '.$this->paymentMethodsText($paymentMethods).'.',
            default => '',
        };
    }

    /**
     * Devuelve solo el siguiente campo pendiente, en el orden natural del pedido,
     * para pedir una cosa por turno.
     *
     * @param  array<int, string>  $missing
     */
    private function firstMissingField(array $missing): ?string
    {
        foreach (['items', 'delivery_unavailable', 'zone', 'address', 'name', 'phone', 'payment_method'] as $field) {
            if (in_array($field, $missing, true)) {
                return $field;
            }
        }

        return $missing[0] ?? null;
    }

    private function fieldLabel(?string $field): string
    {
        return match ($field) {
            'items' => 'los platos y cantidades',
            'delivery_unavailable' => 'la disponibilidad del domicilio',
            'zone' => 'la zona de entrega',
            'name' => 'el nombre de quien recibe',
            'phone' => 'el teléfono de contacto',
            'address' => 'la dirección o referencia de entrega',
            'payment_method' => 'el medio de pago',
            default => 'el siguiente dato del pedido',
        };
    }

    private function summary(array $draft, Restaurant $restaurant, array $context = [], ?string $mapLink = null): ?string
    {
        if ($draft['items'] === []) {
            return null;
        }

        $blocks = [];
        $blocks[] = '*📋 RESUMEN DE TU PEDIDO*';
        $blocks[] = '────────────';

        $productLines = ['*🛒 Productos:*'];

        foreach ($draft['items'] as $item) {
            $productLines[] = '• '.$item['quantity'].' x '.$item['name'].' — '.$this->formatMoney((float) $item['subtotal']);
        }

        $blocks[] = implode("\n", $productLines);

        $totalLines = ['*💰 Totales:*'];
        $totalLines[] = 'Subtotal: '.$this->formatMoney((float) $draft['subtotal']);

        if ((float) ($draft['discount_total'] ?? 0) > 0) {
            $label = trim((string) ($draft['promotion_label'] ?? ''));
            $totalLines[] = 'Descuento'.($label !== '' ? ' ('.$label.')' : '').': -'.$this->formatMoney((float) $draft['discount_total']);
        }

        if ($draft['order_type'] === OrderCreationService::ORDER_TYPE_DELIVERY) {
            $totalLines[] = 'Envío: '.$this->formatMoney((float) $draft['delivery_fee']);
        }

        $totalLines[] = '*Total: '.$this->formatMoney((float) $draft['total']).'*';
        $blocks[] = implode("\n", $totalLines);

        $promotionHint = trim((string) ($draft['promotion_hint'] ?? ''));

        if ($promotionHint !== '') {
            $blocks[] = '*Sugerencia:* '.$promotionHint;
        }

        $deliveryLines = ['*🛵 Datos de entrega:*'];
        $deliveryLines[] = '• Modalidad: domicilio';

        if (trim((string) $draft['customer_name']) !== '') {
            $deliveryLines[] = '• Cliente: '.$draft['customer_name'];
        }

        if (trim((string) $draft['customer_address']) !== '') {
            $deliveryLines[] = '• Dirección/Referencia: '.$draft['customer_address'];
        }

        $displayPhone = $this->displayPhone($draft);

        if ($displayPhone !== '') {
            $deliveryLines[] = '• Teléfono: '.$displayPhone;
        }

        $zoneName = $this->zoneName($draft['zone_id']);

        if ($zoneName !== null) {
            $deliveryLines[] = '• Zona/Envío: '.$zoneName;
        }

        if ($this->hasDeliveryCoordinates($draft)) {
            $deliveryLines[] = '• Ubicación: confirmada en el mapa';
        }

        $blocks[] = implode("\n", $deliveryLines);

        $notes = trim((string) ($draft['notes'] ?? ''));

        if ($notes !== '') {
            $blocks[] = '*Adicional/Nota:* '.$notes;
        }

        $methodKey = strtolower(trim((string) ($draft['payment_method'] ?? '')));

        if ($methodKey !== '') {
            $methodLabel = $this->paymentHeaderLabel($methodKey);
            $paymentLines = ['*💳 Pago por '.$methodLabel.':*'];

            if ($methodKey === 'efectivo') {
                $cash = trim((string) ($draft['cash_change'] ?? ''));

                if ($cash !== '' && is_numeric($cash)) {
                    $cashValue = (float) $cash;
                    $paymentLines[] = 'Paga con: '.$this->formatMoney($cashValue);
                    $change = $cashValue - (float) $draft['total'];

                    if ($change > 0) {
                        $paymentLines[] = 'Cambio aproximado: '.$this->formatMoney($change);
                    }
                }
            } else {
                $accountLines = $this->payments->accountLines($restaurant, $methodKey);

                if ($accountLines === []) {
                    $fallback = $this->accountDetailsForMethod($methodKey, $context);

                    if ($fallback !== null) {
                        $accountLines = array_slice(preg_split("/\n/", $fallback) ?: [], 1);
                    }
                }

                foreach ($accountLines as $line) {
                    $paymentLines[] = $line;
                }

                $paymentLines[] = 'Envía por aquí la foto o captura del comprobante para validar tu pago.';
            }

            $blocks[] = implode("\n", $paymentLines);
        }

        return implode("\n\n", $blocks);
    }

    /**
     * Mensaje de respaldo para el cliente (sin IA).
     *
     * Nunca incluye instrucciones internas. Confirma lo que ya se anotó y hace
     * como máximo una pregunta clara por turno.
     *
     * @param  array<int, Zone>  $zones
     * @param  array<int, string>  $paymentMethods
     * @param  array<int, string>  $missing
     */
    private function fallbackText(array $draft, ?string $summary, array $zones, array $paymentMethods, array $missing, bool $itemsChanged, ?string $mapLink = null, bool $confirmationGiven = false): string
    {
        $noteChange = $this->noteChangeText($draft);

        if ($missing === []) {
            $lines = [];

            if ($noteChange !== null) {
                $lines[] = $noteChange;
            }

            if (is_string($summary) && trim($summary) !== '') {
                $lines[] = $summary;
            }

            if ($this->requiresPaymentProof($draft)) {
                $proofAlreadyAvailable = ! empty($draft['payment_confirmed'])
                    || trim((string) ($draft['payment_reference'] ?? '')) !== ''
                    || (is_array($draft['payment_proof'] ?? null) && $draft['payment_proof'] !== []);

                $lines[] = $proofAlreadyAvailable
                    ? 'Recibimos el comprobante. El pedido queda registrado y a la espera de validación del pago.'
                    : 'Cuando envíes el comprobante por aquí, validamos tu pago.';
            } elseif (! empty($draft['confirmation_required']) && ! $confirmationGiven) {
                $lines[] = "📝 *¿Confirmamos el pedido?*\nAún no lo hemos enviado.\nResponde *Sí* para confirmarlo o indícame si quieres cambiar algo.";
            } else {
                $lines[] = 'Ya tengo todos los datos del pedido. Queda registrado y a la espera de validación del restaurante.';
            }

            return implode("\n\n", $lines);
        }

        $lines = [];

        if ($noteChange !== null) {
            $lines[] = $noteChange;
        }

        // Mientras se están pidiendo datos no mostramos el resumen final:
        // solo confirmamos los platos si cambiaron y hacemos una única pregunta.
        $itemsAck = $this->itemChangeText($draft) ?? ($itemsChanged ? $this->itemsAcknowledgement($draft) : null);

        if ($itemsAck !== null) {
            $lines[] = $itemsAck;
        }

        $nextField = $this->firstMissingField($missing);
        $groupedQuestion = $this->deliveryDetailsQuestion($draft, $missing, $zones, $mapLink);
        $question = $groupedQuestion ?? $this->customerQuestion($nextField, $zones, $paymentMethods);

        if ($question !== null && $question !== '') {
            $lines[] = $question;
        }

        if ($groupedQuestion === null && $nextField === 'address' && $mapLink !== null) {
            $lines[] = "📍 *Ubicación de entrega*\nMarca tu ubicación exacta aquí:";
            $lines[] = '🔗 '.$mapLink;
            $lines[] = "1️⃣ Abre el enlace y toca «Usar mi ubicación» o busca tu dirección.\n2️⃣ Ajusta el pin si hace falta y toca «Confirmar ubicación».";
            $lines[] = '_Si el mapa no carga, escríbeme tu dirección y referencia por aquí._';
        }

        return implode("\n\n", $lines);
    }

    /**
     * Mensaje del siguiente paso de entrega, pidiendo una sola cosa por turno.
     *
     * Paso 1: solo la lista numerada de zonas.
     * Paso 2: confirma la zona elegida y pide solo ubicación/dirección.
     * El nombre y el pago se piden por separado con customerQuestion().
     *
     * @param  array<int, string>  $missing
     * @param  array<int, Zone>  $zones
     */
    private function deliveryDetailsQuestion(array $draft, array $missing, array $zones, ?string $mapLink = null): ?string
    {
        if (($draft['order_type'] ?? null) !== OrderCreationService::ORDER_TYPE_DELIVERY) {
            return null;
        }

        if (in_array('delivery_unavailable', $missing, true)) {
            return null;
        }

        $zones = array_values($zones);

        // Paso 1 — solo zona: lista numerada, sin dirección ni enlaces.
        if (in_array('zone', $missing, true)) {
            if ($zones === []) {
                return null;
            }

            return implode("\n", $this->zoneSelectionLines($zones, false));
        }

        // Paso 2 — solo ubicación/dirección, confirmando la zona elegida.
        if (in_array('address', $missing, true)) {
            $lines = [];
            $zone = $this->selectedZone($draft, $zones);

            if ($zone !== null) {
                $lines[] = '📍 Zona elegida: '.$zone->name.' (envío '.$this->formatMoney((float) $zone->delivery_fee).').';
            }

            if ($mapLink !== null) {
                $lines[] = '';
                $lines[] = '📍 *¿Dónde entregamos?*';
                $lines[] = 'Comparte tu ubicación en este enlace o escríbeme tu dirección y referencia:';
                $lines[] = '🔗 '.$mapLink;
                $lines[] = '';
                $lines[] = '1️⃣ Abre el enlace y toca «Usar mi ubicación» o busca tu dirección.';
                $lines[] = '2️⃣ Ajusta el pin a la puerta exacta si hace falta.';
                $lines[] = '3️⃣ Toca «Confirmar ubicación» y vuelve a WhatsApp.';
                $lines[] = '_Si el mapa no carga, escríbeme tu dirección y referencia por aquí._';
            } else {
                $lines[] = '';
                $lines[] = '📍 Escríbeme tu dirección y referencia de entrega.';
            }

            return implode("\n", $lines);
        }

        // El nombre y el pago se piden solos, de forma directa.
        return null;
    }

    /**
     * Zona seleccionada del borrador, si existe.
     *
     * @param  array<int, Zone>  $zones
     */
    private function selectedZone(array $draft, array $zones): ?Zone
    {
        $zoneId = $draft['zone_id'] ?? null;

        if ($zoneId === null) {
            return null;
        }

        foreach ($zones as $zone) {
            if ((int) $zone->id === (int) $zoneId) {
                return $zone;
            }
        }

        return null;
    }

    /**
     * Lista numerada y clara para elegir la zona de envío.
     *
     * @param  array<int, Zone>  $zones
     * @return array<int, string>
     */
    private function zoneSelectionLines(array $zones, bool $askAddress = false): array
    {
        $zones = array_values($zones);
        $lines = ['📍 *Zona de envío:*', '━━━━━━━━━━━━'];

        foreach ($zones as $index => $zone) {
            $lines[] = ($index + 1).'. '.$zone->name.' — '.$this->formatMoney((float) $zone->delivery_fee);
        }

        $lines[] = '';
        $lines[] = '━━━━━━━━━━━━';
        $lines[] = '👉 Por favor elija una zona escribiendo el número o el nombre.';

        if ($askAddress) {
            $lines[] = 'Luego escriba su dirección o referencia.';
        }

        return $lines;
    }

    /**
     * Devuelve el recordatorio de zona solo si sigue pendiente elegirla.
     *
     * @param  array<int, string>  $missing
     * @param  array<int, Zone>  $zones
     */
    private function zoneSelectionBlock(array $missing, array $zones): ?string
    {
        if (in_array('delivery_unavailable', $missing, true) || ! in_array('zone', $missing, true) || $zones === []) {
            return null;
        }

        return implode("\n", $this->zoneSelectionLines($zones, false));
    }

    /**
     * @param  array<int, string>  $parts
     */
    private function prependAvailabilityNotice(?string $text, ?string $notice): ?string
    {
        if ($text === null || trim($text) === '' || $notice === null || trim($notice) === '') {
            return $text;
        }

        if (str_contains($text, $notice)) {
            return $text;
        }

        return $notice."\n\n".$text;
    }

    private function humanList(array $parts): string
    {
        if ($parts === []) {
            return '';
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        $last = array_pop($parts);

        return implode(', ', $parts).' y '.$last;
    }

    private function itemsAcknowledgement(array $draft): ?string
    {
        if ($draft['items'] === []) {
            return null;
        }

        $items = [];

        foreach ($draft['items'] as $item) {
            $items[] = $item['quantity'].' x '.$item['name'];
        }

        return 'Anoté: '.implode(', ', $items).'.';
    }

    private function paymentHeaderLabel(string $method): string
    {
        return $method === 'transferencia' ? 'transferencia' : $this->payments->label($method);
    }

    /**
     * @param  array<int, string>  $methods
     */
    private function paymentMethodsText(array $methods): string
    {
        return implode(' o ', array_map(fn (string $method): string => $this->payments->label($method), $methods));
    }

    /**
     * Pregunta natural (una sola) para el siguiente dato pendiente.
     *
     * @param  array<int, Zone>  $zones
     * @param  array<int, string>  $paymentMethods
     */
    private function customerQuestion(?string $field, array $zones, array $paymentMethods): ?string
    {
        return match ($field) {
            'items' => '🍽️ ¿Qué platos y cantidades quieres pedir del menú?',
            'delivery_unavailable' => '⚠️ El servicio a domicilio no está disponible en este momento. No puedo tomar tu pedido ahora; intenta nuevamente más tarde.',
            'zone' => $zones === []
                ? '📍 Por ahora no tenemos domicilio disponible.'
                : '📍 ¿A qué zona lo enviamos?',
            'address' => '📍 ¿Cuál es la dirección exacta de entrega? Incluye barrio y una referencia.',
            'name' => '🙋 ¿A nombre de quién dejamos el pedido?',
            'phone' => '📞 ¿Cuál es tu número de contacto?',
            'payment_method' => $paymentMethods === []
                ? '💳 ¿Cómo prefieres pagar?'
                : '💳 ¿Cómo prefieres pagar: '.$this->paymentMethodsText($paymentMethods).'?'
                    .(array_intersect($paymentMethods, ['transferencia', 'billetera', 'nequi', 'daviplata', 'bre_b']) !== []
                        ? ' Si eliges un medio digital, puedes enviar la foto o captura del comprobante en este chat.'
                        : ''),
            default => null,
        };
    }

    /**
     * Arma los datos exactos que se envían a OrderCreationService para poder
     * registrarlos si la creación falla.
     *
     * @return array{method: string, data: array, options: array}
     */
    private function orderCreationPayload(Restaurant $restaurant, array $draft): array
    {
        $items = [];

        foreach ($draft['items'] as $item) {
            $comboId = (int) ($item['combo_id'] ?? 0);

            if ($comboId > 0) {
                $items[] = [
                    'combo_id' => $comboId,
                    'quantity' => (int) $item['quantity'],
                ];

                continue;
            }

            $items[] = [
                'product_id' => (int) $item['product_id'],
                'quantity' => (int) $item['quantity'],
            ];
        }

        $notes = $this->orderNotes($draft);
        $idempotencyKey = (string) ($draft['idempotency_key'] ?? 'wa-ai-'.$restaurant->id.'-'.Str::uuid());
        $proofPath = is_array($draft['payment_proof'] ?? null)
            ? ($draft['payment_proof']['stored_path'] ?? null)
            : null;
        $proofName = is_array($draft['payment_proof'] ?? null)
            ? ($draft['payment_proof']['filename'] ?? null)
            : null;

        return [
            'method' => 'createDelivery',
            'data' => [
                'items' => $items,
                'zone_id' => (int) $draft['zone_id'],
                'customer_name' => (string) $draft['customer_name'],
                'customer_phone' => (string) $draft['customer_phone'],
                'customer_address' => (string) $draft['customer_address'],
                'delivery_latitude' => $draft['delivery_latitude'] ?? null,
                'delivery_longitude' => $draft['delivery_longitude'] ?? null,
                'delivery_reference' => $draft['delivery_reference'] ?? null,
                'notes' => $notes,
                'payment_method' => $draft['payment_method'] ?? null,
                'payment_proof_path' => $proofPath,
                'payment_proof_name' => $proofName,
                'idempotency_key' => $idempotencyKey,
            ],
            'options' => [
                'notify_owner' => false,
                'source' => 'whatsapp',
            ],
        ];
    }

    private function createOrder(Restaurant $restaurant, array $draft, ?array $payload = null): Order
    {
        $payload ??= $this->orderCreationPayload($restaurant, $draft);

        if (($payload['method'] ?? null) === 'createDelivery') {
            $order = $this->orders->createDelivery($restaurant, $payload['data'], $payload['options']);
        } else {
            $order = $this->orders->createDineIn($restaurant, null, $payload['data'], $payload['options']);
        }

        if (! empty($draft['payment_confirmed'])) {
            $order->update([
                'payment_status' => 'paid',
                'paid_at' => $order->paid_at ?? now(),
            ]);
        }

        return $order;
    }

    /**
     * Adjunta un comprobante enviado por WhatsApp al último pedido pendiente de
     * pago y lo deja nuevamente en revisión.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $media
     * @param  array<string, mixed>  $incoming
     */
    private function attachProofToLastOrder(Restaurant $restaurant, array &$draft, array $media, array $incoming): ?Order
    {
        if (! $restaurant->paymentProofAlertsEnabled()) {
            return null;
        }

        $lastOrder = is_array($draft['last_order'] ?? null) ? $draft['last_order'] : [];
        $orderId = (int) ($lastOrder['id'] ?? 0);

        if ($orderId <= 0) {
            return null;
        }

        $order = Order::query()
            ->where('restaurant_id', $restaurant->id)
            ->find($orderId);

        if (! $order instanceof Order) {
            return null;
        }

        $method = strtolower(trim((string) ($order->payment_method ?? '')));

        if ($method === '' || ! app(PaymentMethodsService::class)->isDigital($method)) {
            return null;
        }

        if (in_array((string) $order->payment_status, ['paid', 'refunded'], true)) {
            return null;
        }

        $proof = $this->registerPaymentProof($draft, $media, $incoming, $restaurant);

        $this->paymentProofs->attach(
            $order,
            $proof['stored_path'] ?? null,
            isset($proof['filename']) ? (string) $proof['filename'] : null,
            'whatsapp',
        );

        $draft['last_order']['payment_status'] = 'pending';

        if (! empty($order->payment_proof_path)) {
            $draft['last_order']['payment_proof_path'] = $order->payment_proof_path;
        }

        return $order;
    }

    /**
     * Guarda la referencia del comprobante (imagen/documento) y, si se puede,
     * su binario. Nunca lanza: si la descarga falla queda pendiente de revisión
     * para que el pedido se cierre igual.
     *
     * @param  array<string, mixed>  $media
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function registerPaymentProof(array $draft, array $media, array $incoming, Restaurant $restaurant): array
    {
        $proof = [
            'source' => 'whatsapp',
            'type' => (string) ($media['type'] ?? 'media'),
            'mimetype' => $media['mimetype'] ?? null,
            'caption' => Str::limit((string) ($media['caption'] ?? ''), 400, ''),
            'filename' => $media['filename'] ?? null,
            'url' => $media['url'] ?? null,
            'message_id' => $incoming['message_id'] ?? null,
            'message_type' => $incoming['message_type'] ?? null,
            'status' => 'pending_review',
            'stored_path' => null,
            'download_error' => null,
            'received_at' => now()->toIso8601String(),
        ];

        try {
            $stored = $this->fetchPaymentProofBinary($media, $incoming, $restaurant);

            if (is_array($stored) && is_string($stored['path'] ?? null) && $stored['path'] !== '') {
                $proof['stored_path'] = $stored['path'];
                $proof['status'] = 'stored';
            }
        } catch (\Throwable $e) {
            $proof['download_error'] = Str::limit($e->getMessage(), 300, '');
            $proof['status'] = 'pending_review';

            Log::warning('WhatsApp: no se pudo descargar el comprobante; queda pendiente de revisión.', [
                'restaurant_id' => $restaurant->id,
                'message_type' => $incoming['message_type'] ?? null,
                'media_type' => $media['type'] ?? null,
                'error' => $proof['download_error'],
            ]);
        }

        Log::info('WhatsApp: comprobante recibido', [
            'restaurant_id' => $restaurant->id,
            'message_type' => $incoming['message_type'] ?? null,
            'media_type' => $proof['type'],
            'status' => $proof['status'],
            'payment_method' => $draft['payment_method'] ?? null,
        ]);

        return $proof;
    }

    /**
     * Descarga el binario del comprobante desde Evolution API. Si no hay
     * configuración, clave del mensaje o respuesta válida, devuelve null o
     * lanza; el llamador lo marca como pendiente de revisión.
     *
     * @param  array<string, mixed>  $media
     * @param  array<string, mixed>  $incoming
     * @return array{path: string, size: int}|null
     */
    private function fetchPaymentProofBinary(array $media, array $incoming, Restaurant $restaurant): ?array
    {
        $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];

        $baseUrl = rtrim(trim((string) ($config['base_url'] ?? $config['api_url'] ?? '')), '/');
        $instance = trim((string) ($config['instance_name'] ?? $config['instance'] ?? ''));
        $apiKey = trim((string) ($config['api_key'] ?? ''));

        $key = $this->paymentProofMessageKey($incoming);

        if ($baseUrl === '' || $instance === '' || $key === null) {
            return null;
        }

        $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/json'];

        if ($apiKey !== '') {
            $headers['apikey'] = $apiKey;
            $headers['Authorization'] = 'Bearer '.$apiKey;
        }

        $response = Http::withHeaders($headers)
            ->connectTimeout(3)
            ->timeout(8)
            ->post($baseUrl.'/chat/getBase64FromMediaMessage/'.rawurlencode($instance), [
                'message' => ['key' => $key],
                'convertToMp4' => false,
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('Evolution media download HTTP '.$response->status());
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $base64 = $json['base64']
            ?? $json['data']['base64']
            ?? $json['data']['message']['base64']
            ?? null;

        if (! is_string($base64) || trim($base64) === '') {
            throw new \RuntimeException('La respuesta de Evolution no incluyó el binario del comprobante.');
        }

        $binary = base64_decode($base64, true);

        if ($binary === false || $binary === '') {
            throw new \RuntimeException('El comprobante recibido no es un binario válido.');
        }

        $stored = $this->paymentProofs->storeBinary(
            $restaurant,
            $binary,
            $this->paymentProofExtension($media),
            (string) ($media['filename'] ?? ''),
            'whatsapp',
        );

        return ['path' => $stored['path'], 'size' => strlen($binary)];
    }

    /**
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>|null
     */
    private function paymentProofMessageKey(array $incoming): ?array
    {
        $raw = is_array($incoming['raw'] ?? null) ? $incoming['raw'] : [];
        $key = $raw['data']['key'] ?? $raw['key'] ?? null;

        if (! is_array($key) || ($key['id'] ?? null) === null) {
            return null;
        }

        return [
            'id' => (string) $key['id'],
            'remoteJid' => $key['remoteJid'] ?? $key['remote_jid'] ?? null,
            'fromMe' => (bool) ($key['fromMe'] ?? $key['from_me'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $media
     */
    private function paymentProofExtension(array $media): string
    {
        $mimetype = strtolower(trim((string) ($media['mimetype'] ?? '')));

        return match (true) {
            str_contains($mimetype, 'png') => 'png',
            str_contains($mimetype, 'webp') => 'webp',
            str_contains($mimetype, 'pdf') => 'pdf',
            str_contains($mimetype, 'jpeg'), str_contains($mimetype, 'jpg') => 'jpg',
            default => ($media['type'] ?? null) === 'document' ? 'pdf' : 'jpg',
        };
    }

    private function orderNotes(array $draft): string
    {
        $parts = ['Pedido generado por WhatsApp.'];

        if ($draft['notes'] !== null) {
            $parts[] = 'Nota: '.$draft['notes'];
        }

        if ($draft['payment_method'] !== null) {
            $parts[] = 'Pago: '.$draft['payment_method'];
        }

        if ($draft['payment_reference'] !== null) {
            $parts[] = 'Comprobante: '.$draft['payment_reference'];
        }

        if (is_array($draft['payment_proof'] ?? null) && $draft['payment_proof'] !== []) {
            $proof = $draft['payment_proof'];
            $parts[] = 'Comprobante '.($proof['type'] ?? 'media').' recibido ('
                .($proof['status'] ?? 'pending_review').')'
                .(! empty($proof['stored_path']) ? ' en '.$proof['stored_path'] : '')
                .(! empty($proof['message_id']) ? ' id '.$proof['message_id'] : '');
        }

        if (trim((string) ($draft['cash_change'] ?? '')) !== '') {
            $parts[] = 'Paga con: '.$draft['cash_change'];
        }

        return implode(' ', $parts);
    }

    private function confirmationText(Order $order, array $draft): string
    {
        $blocks = [];
        $blocks[] = '*✅ PEDIDO '.$order->order_number.' RECIBIDO*';
        $blocks[] = '────────────';
        $blocks[] = 'Tu pedido quedó a la espera de validación por el restaurante.';

        $productLines = ['*🛒 Productos:*'];

        foreach ($order->items as $item) {
            $productLines[] = '• '.$item->quantity.' x '.$item->product_name.' — '.$this->formatMoney((float) $item->subtotal);
        }

        $blocks[] = implode("\n", $productLines);

        $totalLines = ['*💰 Totales:*'];
        $totalLines[] = 'Subtotal: '.$this->formatMoney((float) $order->subtotal);

        if ((float) $order->delivery_fee > 0) {
            $totalLines[] = 'Envío: '.$this->formatMoney((float) $order->delivery_fee);
        }

        $totalLines[] = '*Total: '.$this->formatMoney((float) $order->total).'*';
        $blocks[] = implode("\n", $totalLines);

        $infoLines = ['*🛵 Datos de entrega:*'];
        $infoLines[] = '• Tipo: domicilio';

        $customerName = trim((string) ($draft['customer_name'] ?? $order->customer_name ?? ''));

        if ($customerName !== '') {
            $infoLines[] = '• Cliente: '.$customerName;
        }

        $customerPhone = $this->displayPhone($draft);

        if ($customerPhone === '') {
            $customerPhone = trim((string) ($order->customer_phone ?? ''));
        }

        if ($customerPhone !== '') {
            $infoLines[] = '• Teléfono: '.$customerPhone;
        }

        if ($order->order_type === OrderCreationService::ORDER_TYPE_DELIVERY) {
            $zoneName = $order->zone?->name ?? $this->zoneName($order->zone_id ?? $draft['zone_id'] ?? null);

            if ($zoneName !== null && $zoneName !== '') {
                $infoLines[] = '• Zona: '.$zoneName;
            }

            $address = trim((string) ($order->customer_address ?? $draft['customer_address'] ?? ''));

            if ($address !== '') {
                $infoLines[] = '• Dirección/Referencia: '.$address;
            }

            if ($this->hasDeliveryCoordinates($draft)) {
                $infoLines[] = '• Ubicación: confirmada en el mapa';
            }
        }

        if ($order->estimated_minutes !== null) {
            $infoLines[] = '• Tiempo estimado: '.$order->estimated_minutes.' min';
        }

        $notes = trim((string) ($draft['notes'] ?? ''));

        if ($notes !== '') {
            $infoLines[] = '• Adicional/Nota: '.$notes;
        }

        $blocks[] = implode("\n", $infoLines);

        $methodKey = strtolower(trim((string) ($draft['payment_method'] ?? $order->payment_method ?? '')));

        if ($methodKey !== '') {
            $methodLabel = $this->paymentHeaderLabel($methodKey);
            $paymentLines = ['*💳 Pago por '.$methodLabel.':*'];

            if ($methodKey === 'efectivo') {
                $cash = trim((string) ($draft['cash_change'] ?? ''));

                if ($cash !== '' && is_numeric($cash)) {
                    $paymentLines[] = 'Paga con: '.$this->formatMoney((float) $cash);
                    $change = (float) $cash - (float) $order->total;

                    if ($change > 0) {
                        $paymentLines[] = 'Cambio aproximado: '.$this->formatMoney($change);
                    }
                }
            } elseif ($this->requiresPaymentProof($draft)) {
                $hasProofMedia = is_array($draft['payment_proof'] ?? null) && $draft['payment_proof'] !== [];
                $hasReference = trim((string) ($draft['payment_reference'] ?? '')) !== '';

                if ($hasProofMedia) {
                    $paymentLines[] = 'Comprobante recibido. Queda pendiente de revisión por el restaurante.';
                } elseif (! $hasReference) {
                    $paymentLines[] = 'Envía por aquí la foto o captura del comprobante para completar la validación del pago.';
                }
            }

            $blocks[] = implode("\n", $paymentLines);
        }

        $blocks[] = '🔎 Puedes consultar el estado con tu código '.$order->order_number.'.';
        $blocks[] = '🔔 Te avisaremos por WhatsApp cuando el restaurante cambie el estado de tu pedido.';
        $blocks[] = '📍 Sigue el estado de tu pedido aquí: '.url('/pedido/'.$order->order_number);

        return implode("\n\n", $blocks);
    }

    private function completedDraft(Order $order): array
    {
        $draft = $this->store->emptyDraft();
        $draft['status'] = 'completed';
        $draft['last_order'] = [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'tracking_token' => $order->tracking_token,
            'order_type' => $order->order_type,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'customer_phone' => $order->customer_phone,
            'total' => (float) $order->total,
            'estimated_minutes' => $order->estimated_minutes,
        ];

        return $draft;
    }

    /**
     * @param  array<int, Product>  $products
     * @return array<int, array<int, string>>
     */
    private function aliases(array $products): array
    {
        $aliases = [];
        $firstWords = [];

        foreach ($products as $product) {
            $name = $this->normalize((string) $product->name);

            if ($name === '') {
                continue;
            }

            $aliases[$product->id][] = $name;

            $words = explode(' ', $name);
            $first = $words[0] ?? '';

            if (strlen($first) >= 4) {
                $firstWords[$first][] = $product->id;
                $aliases[$product->id][] = $first;

                if (str_ends_with($first, 's')) {
                    $aliases[$product->id][] = substr($first, 0, -1);
                }
            }

            if (str_ends_with($name, 's')) {
                $aliases[$product->id][] = substr($name, 0, -1);
            }
        }

        foreach ($aliases as $productId => $productAliases) {
            $unique = [];

            foreach ($productAliases as $alias) {
                if (isset($firstWords[$alias]) && count($firstWords[$alias]) > 1) {
                    continue;
                }

                $unique[$alias] = $alias;
            }

            $aliases[$productId] = array_values($unique);
        }

        return $aliases;
    }

    private function addItem(array &$draft, Product $product, int $quantity): void
    {
        foreach ($draft['items'] as $index => $item) {
            if ((int) ($item['combo_id'] ?? 0) === 0 && (int) $item['product_id'] === (int) $product->id) {
                $draft['items'][$index]['quantity'] = max(1, min(self::MAX_QUANTITY, (int) $item['quantity'] + $quantity));
                $draft['items'][$index]['name'] = $product->name;
                $draft['items'][$index]['unit_price'] = (float) $product->price;
                $draft['items'][$index]['subtotal'] = $this->money((float) $product->price * $draft['items'][$index]['quantity']);

                return;
            }
        }

        $draft['items'][] = [
            'product_id' => (int) $product->id,
            'combo_id' => null,
            'type' => 'product',
            'name' => $product->name,
            'quantity' => $quantity,
            'unit_price' => (float) $product->price,
            'subtotal' => $this->money((float) $product->price * $quantity),
        ];
    }

    private function addComboItem(array &$draft, Combo $combo, int $quantity): void
    {
        foreach ($draft['items'] as $index => $item) {
            if ((int) ($item['combo_id'] ?? 0) === (int) $combo->id) {
                $draft['items'][$index]['quantity'] = max(1, min(self::MAX_QUANTITY, (int) $item['quantity'] + $quantity));
                $draft['items'][$index]['name'] = $combo->name;
                $draft['items'][$index]['unit_price'] = (float) $combo->price;
                $draft['items'][$index]['subtotal'] = $this->money((float) $combo->price * $draft['items'][$index]['quantity']);

                return;
            }
        }

        $draft['items'][] = [
            'product_id' => null,
            'combo_id' => (int) $combo->id,
            'type' => 'combo',
            'name' => $combo->name,
            'quantity' => $quantity,
            'unit_price' => (float) $combo->price,
            'subtotal' => $this->money((float) $combo->price * $quantity),
        ];
    }

    /**
     * Solo actualiza el nombre del receptor ante expresiones explícitas
     * ("me llamo", "a nombre de", "recibe", "para [Nombre]").
     */
    private function extractName(string $normalized): ?string
    {
        // Correcciones explícitas: "cambia el nombre a Pedro", "corrige mi
        // nombre por Pedro", "el nombre correcto es Pedro".
        if (preg_match('/\b(?:cambia|cambiar|corrige|corregir|actualiza|actualizar)\s+(?:el|mi)\s+nombre\s+(?:a|por)\s+(.+)$/u', $normalized, $match) === 1) {
            $name = $this->cleanNamePhrase(trim($match[1]));

            if ($name !== null) {
                return $name;
            }
        }

        if (preg_match('/\b(?:el\s+)?nombre\s+correcto\s+(?:es\s+)?(.+)$/u', $normalized, $match) === 1) {
            $name = $this->cleanNamePhrase(trim($match[1]));

            if ($name !== null) {
                return $name;
            }
        }

        if (preg_match('/\b(?:mi nombre|el nombre)\s+no\s+es\b.+?\b(?:es|soy)\s+(.+)$/u', $normalized, $match) === 1) {
            $name = $this->cleanNamePhrase(trim($match[1]));

            if ($name !== null) {
                return $name;
            }
        }

        foreach (['me llamo', 'mi nombre es', 'nombre es', 'a nombre de', 'recibe a', 'recibe'] as $keyword) {
            $position = mb_strrpos($normalized, $keyword);

            if ($position === false) {
                continue;
            }

            $rest = trim(substr($normalized, $position + strlen($keyword)));
            $name = $this->cleanNamePhrase($rest);

            if ($name !== null) {
                return $name;
            }
        }

        // "para Juan" al final de la frase. Se excluyen usos como "para
        // domicilio", "para llevar" o "para 2 personas".
        return null;
    }

    private function cleanNamePhrase(string $rest): ?string
    {
        $rest = preg_split('/\b(mi|telefono|celular|direccion|address|pago|para|gracias|nota|vivo|vive|viven|resido|calle|avenida|av|diagonal|transversal|tv|dg|via|km|vereda|sector|urbanizacion|conjunto|edificio|porton|rejas|interior|piso|puerta|frente|esquina|etapa|carrera|cra|cll|barrio|mz|manzana|casa|apto|torre|bloque|domicilio|delivery|retirar|recoger|recojo|llevar|entrega|entregar|enviar|envio|mesa|local|y|el|la|los|las|un|una|de|del)\b/', $rest)[0] ?? '';
        $rest = trim($rest);

        if ($rest === '' || preg_match('/\d/', $rest) === 1) {
            return null;
        }

        $words = array_slice(preg_split('/\s+/', $rest) ?: [], 0, 3);

        if ($words === []) {
            return null;
        }

        return Str::title(implode(' ', $words));
    }

    /**
     * Devuelve la dirección/referencia completa de una respuesta, preservando
     * comas y frases. No parte el texto por comas y descarta respuestas que en
     * realidad son solo el nombre, el teléfono o el medio de pago.
     */
    private function addressFromAnswer(string $text, string $normalized): ?string
    {
        if ($normalized === '' || $this->isControlReply($normalized) || $this->isConfirmation($normalized)) {
            return null;
        }

        if ($this->looksLikePaymentSegment($normalized) || $this->looksLikePhoneSegment($normalized)) {
            return null;
        }

        // "Me llamo Juan" es un nombre, no una dirección.
        if ($this->extractName($normalized) !== null && ! $this->looksLikeAddressSegment($normalized) && preg_match('/\d/', $normalized) !== 1) {
            return null;
        }

        $address = $this->stripAddressCue($text);
        $address = trim(preg_replace('/\s+/', ' ', $address) ?? '');

        if ($address === '') {
            return null;
        }

        return Str::limit($address, 480, '');
    }

    /**
     * Quita la muletilla de la dirección ("mi dirección es") conservando el
     * resto del texto tal cual, incluidas las comas.
     */
    private function stripAddressCue(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        // La dirección puede venir dentro de una frase más larga:
        // "Me llamo Juan, mi dirección es Calle 123". Se toma lo que sigue a la
        // pista de dirección en vez de recortar por la primera palabra.
        foreach ([
            '/\bmi\s+direcci[oó]n\s*[:\-]?\s*(?:es\s+|a\s+|por\s+)?(.+)$/iu',
            '/\bdirecci[oó]n\s*[:\-]?\s*(?:es\s+|a\s+|por\s+)?(.+)$/iu',
            '/\bvivo\s+en\s*[:\-]?\s*(.+)$/iu',
            '/\bmi\s+casa\s+es\s*[:\-]?\s*(.+)$/iu',
            '/\bentregar\s+en\s*[:\-]?\s*(.+)$/iu',
            '/\bllevar\s+a\s*[:\-]?\s*(.+)$/iu',
        ] as $pattern) {
            if (preg_match($pattern, $text, $match) === 1) {
                $text = trim($match[1]);

                break;
            }
        }

        foreach ([
            '/^(?:cambia|cambiar|corrige|corregir|actualiza|actualizar)\s+(?:la|mi)\s+direcci[oó]n\s+(?:a|por)\s+/iu',
            '/^(?:la\s+)?direcci[oó]n\s+(?:correcta\s+)?(?:es|sera)\s+/iu',
            '/^mi\s+direcci[oó]n\s+es\s+/iu',
            '/^mi\s+direcci[oó]n\s+/iu',
            '/^direcci[oó]n\s+(?:es\s+)?/iu',
            '/^dirigir\s+a\s+/iu',
            '/^vivo\s+en\s+/iu',
            '/^mi\s+casa\s+es\s+/iu',
            '/^entregar\s+en\s+/iu',
            '/^llevar\s+a\s+/iu',
        ] as $pattern) {
            $stripped = preg_replace($pattern, '', $text);

            if (is_string($stripped) && $stripped !== $text) {
                $text = $stripped;

                break;
            }
        }

        // Recorta datos que el cliente adjuntó después de la dirección.
        $text = preg_split('/\b(?:mi\s+telefono|telefono|celular|pago|nombre|gracias|nota)\b/iu', $text)[0] ?? $text;

        return trim($text, " \t\n\r\0\x0B,;:!¡¿?");
    }

    private function extractPhone(string $normalized): ?string
    {
        if (! preg_match_all('/\+?\d[\d\s\-()]{6,}\d/', $normalized, $matches)) {
            return null;
        }

        $hasKeyword = $this->containsAny($normalized, ['telefono', 'celular', 'whatsapp', 'contacto', 'llamar', 'al numero']);

        foreach ($matches[0] as $candidate) {
            $digits = preg_replace('/\D+/', '', $candidate) ?? '';

            if (strlen($digits) < 8 || strlen($digits) > 15) {
                continue;
            }

            if (! $hasKeyword && strlen($digits) < 10) {
                continue;
            }

            return (str_starts_with(trim($candidate), '+') ? '+' : '').$digits;
        }

        return null;
    }

    private function phoneFromRecipient(string $recipient): ?string
    {
        $recipient = strtolower(trim($recipient));

        // Un JID @lid es un identificador interno de WhatsApp, no un teléfono
        // real. Nunca debe guardarse como dato de contacto del cliente.
        if (preg_match('/^\d+@lid$/', $recipient) === 1) {
            return null;
        }

        // Los JID de WhatsApp sí derivan de un número real: usamos solo los dígitos.
        if (preg_match('/^(\d+)@(?:s\.whatsapp\.net|c\.us)$/', $recipient, $match) === 1) {
            return strlen($match[1]) >= 8 && strlen($match[1]) <= 15 ? $match[1] : null;
        }

        if (str_contains($recipient, '@')) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $recipient) ?? '';

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    private function extractAddress(string $normalized): ?string
    {
        // No incluimos "domicilio en": frases como "domicilio en Centro" son
        // la zona de entrega, no una dirección real.
        foreach (['mi direccion es', 'mi direccion', 'direccion', 'dirigir a', 'vivo en', 'mi casa es', 'entregar en', 'llevar a'] as $keyword) {
            $position = $this->matchPosition($normalized, $keyword);

            if ($position === null) {
                continue;
            }

            $rest = trim(substr($normalized, $position + strlen($keyword)));
            $rest = preg_replace('/^es\s+/', '', $rest) ?? $rest;
            $rest = preg_split('/\b(telefono|celular|pago|nombre|gracias|nota)\b/', $rest)[0] ?? '';
            $rest = trim($rest);

            if ($rest !== '') {
                return Str::limit($rest, 480, '');
            }
        }

        if (preg_match('/\b(calle|avenida|carrera|cra|cll|barrio|mz|manzana|apto|apartamento)\b.*/u', $normalized, $match)) {
            return Str::limit(trim($match[0]), 480, '');
        }

        return null;
    }

    private function extractReference(string $normalized): ?string
    {
        // "referencia" también se usa para la referencia del domicilio, así que
        // solo la tomamos como comprobante si el mensaje habla de pago.
        $hasPaymentContext = $this->containsAny($normalized, [
            'pago', 'transferencia', 'transferi', 'nequi', 'daviplata',
            'bancolombia', 'consignacion', 'consignar', 'comprobante', 'transaccion', 'aprobacion',
        ]);

        foreach (['comprobante', 'referencia', 'transaccion', 'aprobacion', 'numero de pago'] as $keyword) {
            if ($keyword === 'referencia' && ! $hasPaymentContext) {
                continue;
            }

            $position = $this->matchPosition($normalized, $keyword);

            if ($position === null) {
                continue;
            }

            $rest = trim(substr($normalized, $position + strlen($keyword)));
            $rest = preg_replace('/^[:\s]+/', '', $rest) ?? $rest;

            if (preg_match('/^[a-z0-9\-]{3,}/', $rest, $match)) {
                return $match[0];
            }
        }

        return null;
    }

    /**
     * @return array<int, Product>
     */
    private function products(Restaurant $restaurant): array
    {
        return Product::query()
            ->where('restaurant_id', $restaurant->id)
            ->orderable()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * Todos los combos activos del restaurante, incluidos los que hoy no son
     * pedibles, para poder seguir editando/avisando sobre un borrador en curso.
     *
     * @return array<int, Combo>
     */
    private function combos(Restaurant $restaurant): array
    {
        return Combo::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('is_active', true)
            ->with(['items.product', 'restaurant'])
            ->orderBy('name')
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * Todos los platos del menú, incluidos los agotados, para poder mostrarlos
     * marcados como agotados sin permitir agregarlos al pedido.
     *
     * @return array<int, Product>
     */
    private function menuProducts(Restaurant $restaurant): array
    {
        return Product::query()
            ->where('restaurant_id', $restaurant->id)
            ->with('category')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->all();
    }

    /**
     * @return array<int, Zone>
     */
    private function zones(Restaurant $restaurant): array
    {
        return Zone::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('active', true)
            ->orderBy('name')
            ->get()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function paymentMethods(array $context, Restaurant $restaurant): array
    {
        $methods = [];

        $configured = $context['metodos_pago'] ?? null;

        if (is_array($configured)) {
            foreach ($configured as $method) {
                if (is_array($method) && is_string($method['metodo'] ?? null) && trim($method['metodo']) !== '') {
                    $methods[] = strtolower(trim($method['metodo']));
                }
            }
        }

        $methods = array_values(array_unique($methods));

        if ($methods === []) {
            $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];
            $acceptsCash = array_key_exists('accepts_cash', $config) ? (bool) $config['accepts_cash'] : true;
            $acceptsTransfer = array_key_exists('accepts_transfer', $config) ? (bool) $config['accepts_transfer'] : true;

            if ($acceptsTransfer) {
                $methods[] = 'transferencia';
            }

            if ($acceptsCash) {
                $methods[] = 'efectivo';
            }
        }

        if (! $restaurant->acceptsCashNow()) {
            $methods = array_values(array_diff($methods, ['efectivo']));

            if ($methods === [] && $restaurant->cashEnabled()) {
                $methods[] = 'transferencia';
            }
        }

        return $methods;
    }

    private function zonesText(array $zones): string
    {
        $names = [];

        foreach ($zones as $zone) {
            $names[] = $zone->name.' (envío '.$this->formatMoney((float) $zone->delivery_fee).')';
        }

        return $names === [] ? 'sin zonas activas' : implode(', ', $names);
    }

    private function zoneName(int|string|null $zoneId): ?string
    {
        if ($zoneId === null) {
            return null;
        }

        $zone = Zone::query()->find((int) $zoneId);

        return $zone instanceof Zone ? (string) $zone->name : null;
    }

    private function historyText(array $turns): string
    {
        $lines = [];

        foreach (array_slice($turns, -8) as $turn) {
            $role = ($turn['role'] ?? '') === 'assistant' ? 'Asistente' : 'Cliente';
            $lines[] = $role.': '.$turn['content'];
        }

        return implode("\n", $lines);
    }

    private function isActiveDraft(array $draft): bool
    {
        return $draft['items'] !== []
            || $draft['order_type'] !== null
            || trim((string) $draft['customer_name']) !== ''
            || trim((string) $draft['customer_phone']) !== ''
            || trim((string) $draft['customer_address']) !== ''
            || $draft['payment_method'] !== null;
    }

    private function isCompleted(array $draft): bool
    {
        return ($draft['status'] ?? null) === 'completed' || ($draft['last_order'] ?? null) !== null;
    }

    private function hasOrderIntent(string $normalized): bool
    {
        return ChatMessageNormalizer::matchesAny($normalized, self::ORDER_INTENT_KEYWORDS)
            || ChatMessageNormalizer::isOrderIntent($normalized);
    }

    private function hasCancelIntent(string $normalized): bool
    {
        return ChatMessageNormalizer::isCancel($normalized);
    }

    private function confirmationChoicePrompt(): string
    {
        return "No estoy seguro de lo que quieres hacer con tu pedido. ¿Quieres confirmarlo o prefieres corregirlo?\nResponde 1) *Sí, confirmar* o 2) *No, corregir*.";
    }

    private function isConfirmationChoiceYes(string $normalized, bool $confirmationGiven): bool
    {
        $normalized = trim($normalized);

        if (in_array($normalized, ['1', 'opcion 1', '1 si', 'si 1', '1 si confirmar', 'si confirmar', 'si confirmo', 'confirmar 1'], true)) {
            return true;
        }

        return str_starts_with($normalized, '1 ') && $confirmationGiven;
    }

    private function isConfirmationChoiceNo(string $normalized): bool
    {
        $normalized = trim($normalized);

        if (in_array($normalized, ['2', 'opcion 2', '2 no', 'no 2', '2 no corregir', 'no corregir', 'corregir', 'corregir pedido'], true)) {
            return true;
        }

        return str_starts_with($normalized, '2 ')
            || str_starts_with($normalized, 'opcion 2 ')
            || ChatMessageNormalizer::isNegative($normalized);
    }

    private function isGreeting(string $normalized): bool
    {
        return ChatMessageNormalizer::isGreeting($normalized);
    }

    private function isControlReply(string $normalized): bool
    {
        return ChatMessageNormalizer::isControlReply($normalized);
    }

    private function isNoMoreItemsReply(string $normalized): bool
    {
        return ChatMessageNormalizer::isNoMoreItems($normalized);
    }

    private function indicatesPaymentConfirmation(string $message): bool
    {
        $normalized = $this->normalize($message);

        if ($normalized === '') {
            return false;
        }

        $mentionsPayment = str_contains($normalized, 'pago')
            || str_contains($normalized, 'transferencia')
            || str_contains($normalized, 'comprobante')
            || str_contains($normalized, 'nequi')
            || str_contains($normalized, 'daviplata')
            || str_contains($normalized, 'bancolombia');

        $confirmed = str_contains($normalized, 'confirmad')
            || str_contains($normalized, 'valid')
            || str_contains($normalized, 'aprob')
            || str_contains($normalized, 'recib')
            || str_contains($normalized, 'verific')
            || str_contains($normalized, 'listo')
            || str_contains($normalized, 'ok');

        if ($mentionsPayment && $confirmed) {
            return true;
        }

        return in_array($normalized, ['listo', 'listo pago', 'pago listo'], true);
    }

    private function closedOrderText(array $draft, string $text, string $normalized): ?string
    {
        if (! $this->isClosingPhrase($normalized, $text)) {
            return null;
        }

        $orderNumber = trim((string) ($draft['last_order']['order_number'] ?? ''));
        $orderReference = $orderNumber !== ''
            ? ' Tu pedido '.$orderNumber.' ya está registrado.'
            : ' Tu pedido ya está registrado.';

        if ($this->indicatesPaymentConfirmation($text)) {
            $paymentStatus = strtolower(trim((string) ($draft['last_order']['payment_status'] ?? '')));

            if ($paymentStatus === 'paid') {
                return 'Gracias por avisar. El pago ya figura como confirmado.';
            }

            return 'Gracias por avisar.'.$orderReference;
        }

        if (str_contains($normalized, 'gracias')) {
            return 'Gracias a ti.'.$orderReference;
        }

        return 'Perfecto.'.$orderReference;
    }

    private function isClosingPhrase(string $normalized, string $text): bool
    {
        if ($this->isControlReply($normalized) || $this->indicatesPaymentConfirmation($text)) {
            return true;
        }

        return in_array($normalized, [
            'gracias', 'muchas gracias', 'mil gracias', 'perfecto', 'genial', 'entendido',
            'de acuerdo', 'bien', 'ya pague', 'pago hecho', 'pago realizado', 'ya transferi', 'ya consigne',
        ], true);
    }

    private function isConfirmation(string $normalized): bool
    {
        return ChatMessageNormalizer::isAffirmative($normalized);
    }

    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && $this->matchPosition($haystack, $needle) !== null) {
                return true;
            }
        }

        return false;
    }

    private function matchPosition(string $haystack, string $needle): ?int
    {
        if ($needle === '') {
            return null;
        }

        $position = mb_strpos($haystack, $needle);

        return $position === false ? null : $position;
    }

    /**
     * Busca una frase tolerando errores de ortografía (Levenshtein 1 en
     * palabras de 4 a 7 letras y 2 desde 8). Devuelve el desplazamiento en
     * bytes donde empieza la frase encontrada.
     */
    private function fuzzyMatchPosition(string $haystack, string $needle): ?int
    {
        $needleTokens = preg_split('/\s+/', trim($needle)) ?: [];

        if ($needleTokens === []) {
            return null;
        }

        if (preg_match_all('/\S+/u', trim($haystack), $matches, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        $hayTokens = $matches[0] ?? [];
        $needleCount = count($needleTokens);

        for ($start = 0; $start <= count($hayTokens) - $needleCount; $start++) {
            $matched = true;

            for ($offset = 0; $offset < $needleCount; $offset++) {
                $candidate = (string) $hayTokens[$start + $offset][0];
                $expected = (string) $needleTokens[$offset];

                if ($candidate === $expected) {
                    continue;
                }

                $expectedLength = strlen($expected);

                if ($expectedLength < 4) {
                    $matched = false;

                    break;
                }

                $threshold = $expectedLength >= 8 ? 2 : 1;

                if (abs(strlen($candidate) - $expectedLength) > $threshold
                    || levenshtein($candidate, $expected) > $threshold) {
                    $matched = false;

                    break;
                }
            }

            if ($matched) {
                return (int) $hayTokens[$start][1];
            }
        }

        return null;
    }

    /**
     * En una edición ("cambia la pizza a 3") la cantidad nueva suele ir
     * después del plato; en "pon 3 pizzas" va antes. Probamos ambas.
     */
    private function quantityForChange(string $normalized, int $position, string $alias): ?int
    {
        $after = substr($normalized, $position + strlen($alias), 24);

        if (preg_match('/\b(?:a|por|sea|sean|de)\s*(\d{1,2})\b/u', $after, $match) === 1) {
            $number = (int) $match[1];

            if ($number > 0) {
                return $number;
            }
        }

        if (preg_match('/\b(?:a|por|sea|sean)\s+([a-z]+)\b/u', $after, $match) === 1) {
            $word = $match[1];

            if (isset(self::NUMBER_WORDS[$word])) {
                return self::NUMBER_WORDS[$word];
            }
        }

        return $this->quantityBefore($normalized, $position)
            ?? $this->quantityAfter($normalized, $position + strlen($alias));
    }

    private function quantityBefore(string $normalized, int $position): ?int
    {
        $window = substr($normalized, max(0, $position - 25), min(25, $position));
        $window = trim($window);

        if ($window === '') {
            return null;
        }

        if (preg_match_all('/\b(\d{1,2})\b/', $window, $matches)) {
            $number = (int) end($matches[1]);

            return $number > 0 ? $number : null;
        }

        $words = preg_split('/\s+/', $window) ?: [];

        foreach (array_reverse($words) as $word) {
            if (isset(self::NUMBER_WORDS[$word])) {
                return self::NUMBER_WORDS[$word];
            }
        }

        return null;
    }

    private function quantityAfter(string $normalized, int $position): ?int
    {
        $window = trim(substr($normalized, $position, 12));

        if ($window === '') {
            return null;
        }

        if (preg_match('/^(?:x|por)\s*(\d{1,2})\b/', $window, $match)) {
            $number = (int) $match[1];

            return $number > 0 ? $number : null;
        }

        return null;
    }

    /**
     * Coordenadas recibidas de forma directa en el payload (locationMessage /
     * liveLocationMessage).
     *
     * @param  array<string, mixed>  $incoming
     * @return array{latitude: float, longitude: float}|null
     */
    private function coordinatesFromIncoming(array $incoming): ?array
    {
        $location = $incoming['location'] ?? null;

        if (! is_array($location)) {
            return null;
        }

        return $this->validatedCoordinates(
            $location['latitude'] ?? $location['lat'] ?? null,
            $location['longitude'] ?? $location['lng'] ?? $location['lon'] ?? null,
        );
    }

    /**
     * Extrae coordenadas de un enlace o texto de Google Maps, o de un par
     * "latitud, longitud" escrito directamente por el cliente.
     *
     * @return array{latitude: float, longitude: float}|null
     */
    private function coordinatesFromText(string $text): ?array
    {
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        $decoded = rawurldecode($text);

        $patterns = [
            '/@(-?\d{1,3}(?:\.\d+)?),\s*(-?\d{1,3}(?:\.\d+)?)/',
            '/[?&](?:q|query|ll|destination|center|daddr)=(-?\d{1,3}(?:\.\d+)?),\s*(-?\d{1,3}(?:\.\d+)?)/i',
            '/!3d(-?\d{1,3}(?:\.\d+)?)!4d(-?\d{1,3}(?:\.\d+)?)/i',
            // Coordenadas escritas a mano. Se exige decimal para no confundir
            // direcciones como "calle 45, 12-34" con una ubicación.
            '/(-?\d{1,3}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $decoded, $match) === 1) {
                $coordinates = $this->validatedCoordinates($match[1], $match[2]);

                if ($coordinates !== null) {
                    return $coordinates;
                }
            }
        }

        return $this->resolveShortMapLink($decoded);
    }

    /**
     * Los enlaces cortos de Google Maps no incluyen las coordenadas. Se
     * resuelve la redirección con un timeout corto y, si falla, se ignora.
     *
     * @return array{latitude: float, longitude: float}|null
     */
    private function resolveShortMapLink(string $text): ?array
    {
        if (! preg_match('~https?://(?:maps\.app\.goo\.gl|goo\.gl/maps|maps\.google\.com)/\S*~i', $text, $match)) {
            return null;
        }

        $url = rtrim($match[0], '.,;)"\'');

        try {
            // Solo se lee la redirección del acortador permitido; no se siguen
            // redirecciones arbitrarias para evitar solicitudes a terceros.
            $response = Http::withOptions(['allow_redirects' => false])
                ->connectTimeout(2)
                ->timeout(4)
                ->get($url);

            $target = rawurldecode((string) $response->header('Location'));

            if ($target !== '' && preg_match('/@(-?\d{1,3}(?:\.\d+)?),\s*(-?\d{1,3}(?:\.\d+)?)/', $target, $coordinates) === 1) {
                return $this->validatedCoordinates($coordinates[1], $coordinates[2]);
            }
        } catch (\Throwable $e) {
            // Sin conectividad o enlace inválido: no se puede resolver.
        }

        return null;
    }

    /**
     * @return array{latitude: float, longitude: float}|null
     */
    private function validatedCoordinates(mixed $latitude, mixed $longitude): ?array
    {
        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return null;
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;

        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            return null;
        }

        return [
            'latitude' => round($latitude, 7),
            'longitude' => round($longitude, 7),
        ];
    }

    private function hasDeliveryCoordinates(array $draft): bool
    {
        return ($draft['delivery_latitude'] ?? null) !== null
            && ($draft['delivery_longitude'] ?? null) !== null;
    }

    /**
     * El enlace al mini mapa solo se comparte cuando es útil: al pedir la
     * dirección o al presentar el resumen final. Así no se repite en cada
     * turno ni contamina respuestas informativas (precios, horarios, etc.).
     *
     * @param  array<int, string>  $missing
     */
    private function mapLinkForDraft(Restaurant $restaurant, string $recipient, array $draft, array $missing): ?string
    {
        if (($draft['order_type'] ?? null) !== OrderCreationService::ORDER_TYPE_DELIVERY) {
            return null;
        }

        if ($this->hasDeliveryCoordinates($draft)) {
            return null;
        }

        if (! empty($draft['location_link_sent'])) {
            return null;
        }

        // Solo se genera cuando el siguiente dato a pedir es la dirección; de lo
        // contrario el enlace no se mostraría y no debe marcarse como enviado.
        if ($this->firstMissingField($missing) !== 'address') {
            return null;
        }

        return $this->mapConfirmationLink($restaurant, $recipient);
    }

    private function mapConfirmationLink(Restaurant $restaurant, string $recipient): ?string
    {
        $recipient = trim($recipient);

        if ($recipient === '') {
            return null;
        }

        return PublicUrl::shortLocationUrl(
            (int) $restaurant->id,
            $recipient,
            now()->addHours(12)->getTimestamp(),
        );
    }

    /**
     * Detecta preguntas intermedias (precio, ingredientes, horarios, zonas,
     * medios de pago, tiempos) para responderlas sin tocar el borrador.
     */
    private function looksLikeQuestion(string $normalized, string $original): bool
    {
        $normalized = trim($normalized);

        if ($normalized === '') {
            return false;
        }

        if (str_contains($original, '?')) {
            return true;
        }

        foreach ([
            'cuanto', 'que', 'como', 'cual', 'donde', 'cuando', 'quien', 'quienes',
            'tienen', 'tiene', 'hay', 'aceptan', 'reciben', 'manejan', 'puedo',
            'se puede', 'venden', 'hacen', 'cuesta', 'vale', 'precio', 'ingredientes',
            'demora', 'tarda', 'tiempo', 'horario', 'abren', 'cierran',
        ] as $word) {
            if ($normalized === $word || str_starts_with($normalized, $word.' ')) {
                return true;
            }
        }

        return preg_match('/\b(cuanto|precio|ingredientes|demora|tarda|tiempo|horario|abren|cierran|aceptan|reciben|manejan|venden|cuesta|vale)\b/u', $normalized) === 1;
    }

    /**
     * Detecta si un mensaje con signo de interrogación en realidad está
     * pidiendo un plato ("Un pargo frito?") y debe sumarse al pedido.
     *
     * @param  array<int, Product>  $products
     */
    private function questionMentionsOrderItem(string $normalized, array $products, ?string $pendingField): bool
    {
        if ($normalized === '' || $products === [] || $this->looksLikeProductDetailQuestion($normalized)) {
            return false;
        }

        $mentionsProduct = false;

        foreach ($this->aliases($products) as $productAliases) {
            foreach ($productAliases as $alias) {
                if ($alias !== '' && $this->matchPosition($normalized, $alias) !== null) {
                    $mentionsProduct = true;

                    break 2;
                }
            }
        }

        if (! $mentionsProduct) {
            return false;
        }

        if ($this->hasOrderIntent($normalized) || $this->mentionsQuantity($normalized)) {
            return true;
        }

        // Si el asistente está pidiendo platos, una respuesta corta con el
        // nombre del plato es una selección (salvo una pregunta de
        // disponibilidad como "¿tienen pargo frito?").
        if ($pendingField === 'items'
            && ! $this->looksLikeAvailabilityQuestion($normalized)
            && count(preg_split('/\s+/', trim($normalized)) ?: []) <= 6) {
            return true;
        }

        return false;
    }

    private function mentionsQuantity(string $normalized): bool
    {
        if (preg_match('/\b\d{1,2}\b/', $normalized) === 1) {
            return true;
        }

        foreach (preg_split('/\s+/', trim($normalized)) ?: [] as $word) {
            if (isset(self::NUMBER_WORDS[$word])) {
                return true;
            }
        }

        return false;
    }

    private function looksLikeAvailabilityQuestion(string $normalized): bool
    {
        return $this->containsAny($normalized, [
            'tienen', 'tiene', 'hay', 'venden', 'manejan', 'aceptan', 'reciben',
            'precio', 'cuesta', 'vale', 'cuanto', 'ingredientes', 'demora', 'tarda',
            'horario', 'abren', 'cierran',
        ]) || $this->looksLikeProductDetailQuestion($normalized);
    }

    private function looksLikeProductDetailQuestion(string $normalized): bool
    {
        return $this->containsAny($normalized, [
            'que trae', 'que lleva', 'de que esta hecho', 'de que esta hecha',
            'de que estan hechos', 'de que estan hechas', 'ingredientes',
            'contiene', 'como se prepara', 'como esta preparado', 'que es',
        ]);
    }

    private function isDeliveryDetailsContext(array $draft, ?string $pendingField): bool
    {
        return ($draft['order_type'] ?? null) === OrderCreationService::ORDER_TYPE_DELIVERY
            && in_array($pendingField, ['zone', 'name', 'phone', 'address'], true);
    }

    /**
     * Procesa una respuesta agrupada de domicilio: "Juan, Centro, Calle 123".
     *
     * @param  array<int, Zone>  $zones
     */
    private function applyDeliveryDetails(array &$draft, string $text, string $normalized, string $recipient, array $zones, ?string $pendingField = null, array $products = []): void
    {
        $this->applyZone($draft, $normalized, $zones, $pendingField === 'zone');
        $this->applyZoneNumberFromDetails($draft, $text, $zones);

        if ($pendingField === 'address') {
            // El cliente está respondiendo la dirección: se guarda la frase
            // completa tal como la escribió, sin partirla por comas. No se usa
            // applyCustomer aquí porque su extractAddress normaliza el texto y
            // perdería las comas de "Av, la playa".
            if ($this->messageIndicatesOtherRecipient($normalized)) {
                $this->markRecipientIsOther($draft);
            }

            // Cualquier respuesta con coma mientras se pide la dirección es una
            // dirección/referencia completa: nunca se parte para sacar un nombre.
            $plainNameText = ! str_contains($text, ',')
                && $this->looksLikePlainNameSegment($text, $normalized, $zones);
            $explicitName = $this->labeledName($text) ?? $this->extractName($normalized);

            if ($explicitName !== null && (trim((string) $draft['customer_name']) === '' || ! empty($draft['customer_name_auto']))) {
                $draft['customer_name'] = $explicitName;
                $draft['customer_name_auto'] = false;
            }

            if (! $plainNameText && (trim((string) $draft['customer_address']) === '' || ! empty($draft['customer_address_auto']))) {
                $address = $this->addressFromAnswer($text, $normalized);

                if ($address !== null) {
                    $draft['customer_address'] = $address;
                    $draft['customer_address_auto'] = false;
                }
            }

            if (trim((string) $draft['customer_phone']) === '' || ! empty($draft['customer_phone_auto'])) {
                $phone = $this->extractPhone($normalized);

                if ($phone !== null) {
                    $draft['customer_phone'] = $phone;
                    $draft['customer_phone_auto'] = false;
                    $draft['customer_phone_is_whatsapp'] = false;
                }
            }

            return;
        }

        $this->applyCustomer($draft, $normalized, $recipient);

        $plainNameText = $this->looksLikePlainNameSegment($text, $normalized, $zones);

        if (trim((string) $draft['customer_name']) === '' || ! empty($draft['customer_name_auto'])) {
            $name = $this->labeledName($text) ?? $this->extractName($normalized);

            if ($name === null && $pendingField === 'name') {
                $name = $this->extractNameFromDetails($text, $normalized, $zones);
            }

            if ($name !== null && ! $this->candidateMatchesProduct($this->normalize($name), $products)) {
                $draft['customer_name'] = $name;
                $draft['customer_name_auto'] = false;
            }
        }

        if (trim((string) $draft['customer_address']) === '' || ! empty($draft['customer_address_auto'])) {
            // Una respuesta que es solo el nombre ("Carlos Alberto") no debe
            // guardarse como dirección.
            if (! $plainNameText) {
                $address = $this->extractAddressFromDetails($text, $normalized, $zones, $draft, false);

                if ($address !== null) {
                    $draft['customer_address'] = $address;
                    $draft['customer_address_auto'] = false;
                }
            }
        }

        if (trim((string) $draft['customer_phone']) === '' || ! empty($draft['customer_phone_auto'])) {
            $phone = $this->extractPhone($normalized);

            if ($phone === null && empty($draft['recipient_is_other'])) {
                $phone = $this->phoneFromRecipient($recipient);
            }

            if ($phone !== null) {
                $draft['customer_phone'] = $phone;
                $draft['customer_phone_auto'] = false;
                $draft['customer_phone_is_whatsapp'] = false;
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function detailSegments(string $text): array
    {
        $parts = preg_split('/[,;\n]+|\s+\|\s+|\s+\/\s+/', $text) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $part): bool => $part !== ''));
    }

    /**
     * @param  array<int, Zone>  $zones
     */
    private function extractNameFromDetails(string $text, string $normalized, array $zones): ?string
    {
        $labeled = $this->labeledName($text);

        if ($labeled !== null) {
            return $labeled;
        }

        $explicit = $this->extractName($normalized);

        if ($explicit !== null) {
            return $explicit;
        }

        foreach ($this->detailSegments($text) as $segment) {
            $clean = trim($segment);
            $norm = $this->normalize($clean);

            if ($norm === '' || $this->isZoneSegment($norm, $zones)) {
                continue;
            }

            if ($this->looksLikeAddressSegment($norm)) {
                continue;
            }

            if ($this->looksLikePaymentSegment($norm) || $this->looksLikePhoneSegment($norm)) {
                continue;
            }

            if ($this->isFillerWord($norm) || preg_match('/\d/', $norm) === 1) {
                continue;
            }

            if (CustomerName::isRejectedPhrase($norm)) {
                continue;
            }

            $words = preg_split('/\s+/', $clean) ?: [];

            if (count($words) === 0 || count($words) > 5) {
                continue;
            }

            $candidate = trim(preg_replace('/[^\pL\s\'\-]+/u', ' ', $clean) ?? '');

            if ($candidate !== '') {
                return Str::limit(Str::title($candidate), 120, '');
            }
        }

        return null;
    }

    /**
     * @param  array<int, Zone>  $zones
     */
    private function extractAddressFromDetails(string $text, string $normalized, array $zones, array $draft, bool $acceptSingleSegment = false): ?string
    {
        $segments = $this->detailSegments($text);
        $name = trim((string) ($draft['customer_name'] ?? ''));
        $candidates = [];

        foreach ($segments as $segment) {
            $clean = trim($segment);
            $norm = $this->normalize($clean);

            if ($norm === '' || $this->isZoneSegment($norm, $zones)) {
                continue;
            }

            if ($this->looksLikePaymentSegment($norm) || $this->looksLikePhoneSegment($norm)) {
                continue;
            }

            if ($name !== '' && $this->normalize($name) === $norm) {
                continue;
            }

            if ($this->isFillerWord($norm)) {
                continue;
            }

            $clean = preg_replace('/^(?:direcci[oó]n|dir|address)\s*[:\-]\s*/iu', '', $clean) ?? $clean;
            $clean = trim($clean);

            if ($clean === '') {
                continue;
            }

            $candidates[] = ['clean' => $clean, 'norm' => $this->normalize($clean)];
        }

        if ($candidates === []) {
            return null;
        }

        $addressCandidates = [];

        foreach ($candidates as $candidate) {
            if ($this->looksLikeAddressSegment($candidate['norm'])) {
                $addressCandidates[] = $candidate['clean'];
            }
        }

        if ($addressCandidates !== []) {
            return Str::limit(implode(', ', $addressCandidates), 480, '');
        }

        // Si la dirección era el dato pendiente, aceptamos también una
        // referencia sin palabra clave ("la playa tres cruces").
        if ($acceptSingleSegment && count($candidates) === 1) {
            return Str::limit($candidates[0]['clean'], 480, '');
        }

        if (count($candidates) > 1 || count($segments) > 1) {
            usort($candidates, static fn (array $a, array $b): int => strlen($b['norm']) <=> strlen($a['norm']));

            return Str::limit($candidates[0]['clean'], 480, '');
        }

        return null;
    }

    /**
     * @param  array<int, Zone>  $zones
     */
    private function isZoneSegment(string $normalized, array $zones): bool
    {
        foreach ($zones as $zone) {
            $zoneName = $this->normalize((string) $zone->name);

            if ($zoneName === '') {
                continue;
            }

            if ($normalized === $zoneName) {
                return true;
            }

            if (abs(strlen($normalized) - strlen($zoneName)) <= 1 && levenshtein($normalized, $zoneName) <= 1) {
                return true;
            }

            if (str_contains($normalized, $zoneName) && str_word_count($normalized) <= str_word_count($zoneName) + 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detecta si el texto es únicamente un nombre (por ejemplo "Carlos
     * Alberto"), para no confundirlo con una dirección cuando el nombre del
     * perfil (pushName) ya venía autocompletado.
     *
     * @param  array<int, Zone>  $zones
     */
    private function looksLikePlainNameSegment(string $text, string $normalized, array $zones): bool
    {
        if ($normalized === '') {
            return false;
        }

        if ($this->looksLikeAddressSegment($normalized) || preg_match('/\d/', $normalized) === 1) {
            return false;
        }

        if ($this->looksLikePaymentSegment($normalized) || $this->looksLikePhoneSegment($normalized)) {
            return false;
        }

        if (CustomerName::isRejectedPhrase($normalized)) {
            return false;
        }

        foreach ($this->detailSegments($text) as $segment) {
            $norm = $this->normalize($segment);

            if ($norm === '' || $this->isZoneSegment($norm, $zones)) {
                return false;
            }

            $words = preg_split('/\s+/', trim($segment)) ?: [];

            if (count($words) < 1 || count($words) > 5) {
                return false;
            }
        }

        return true;
    }

    private function looksLikeAddressSegment(string $normalized): bool
    {
        return preg_match('/\b(calle|avenida|av|cl|kr|cra|cll|carrera|barrio|mz|manzana|apto|apartamento|casa|torre|bloque|urbanizacion|conjunto|edificio|piso|local|puerta|frente|esquina|diagonal|transversal|tv|dg|via|km|vereda|porton|rejas|interior|sector|etapa)\b/u', $normalized) === 1;
    }

    private function looksLikePaymentSegment(string $normalized): bool
    {
        return $this->containsAnyFuzzy($normalized, [
            'efectivo', 'contraentrega', 'nequi', 'daviplata', 'transferencia',
            'tarjeta', 'bre-b', 'billetera', 'datafono',
        ], 1) || $this->containsAny($normalized, ['cash']);
    }

    private function looksLikePhoneSegment(string $normalized): bool
    {
        $digits = preg_replace('/\D+/', '', $normalized) ?? '';

        if (strlen($digits) < 7 || strlen($digits) > 15) {
            return false;
        }

        $letters = preg_replace('/[^a-z]/u', '', $normalized) ?? '';

        return strlen($letters) <= 2;
    }

    private function isFillerWord(string $normalized): bool
    {
        return ChatMessageNormalizer::isFillerWord($normalized);
    }

    /**
     * Coincidencia tolerante a typos para una o varias palabras clave.
     *
     * @param  array<int, string>  $needles
     */
    private function containsAnyFuzzy(string $haystack, array $needles, int $maxDistance = 1): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && $this->fuzzyMatches($haystack, $needle, $maxDistance)) {
                return true;
            }
        }

        return false;
    }

    private function fuzzyMatches(string $haystack, string $needle, int $maxDistance = 1): bool
    {
        $needle = trim($needle);

        if ($needle === '') {
            return false;
        }

        if (str_contains($haystack, $needle)) {
            return true;
        }

        $hayTokens = preg_split('/\s+/', trim($haystack)) ?: [];
        $needleTokens = preg_split('/\s+/', $needle) ?: [];

        if (count($needleTokens) === 1) {
            $needleToken = $needleTokens[0];
            $needleLength = strlen($needleToken);

            if ($needleLength < 4) {
                return false;
            }

            foreach ($hayTokens as $token) {
                $tokenLength = strlen($token);

                if ($tokenLength < 4) {
                    continue;
                }

                if (abs($tokenLength - $needleLength) > $maxDistance) {
                    if ($tokenLength >= $needleLength && str_starts_with($token, $needleToken)) {
                        return true;
                    }

                    continue;
                }

                if (levenshtein($token, $needleToken) <= $maxDistance) {
                    return true;
                }
            }

            return false;
        }

        foreach ($needleTokens as $needleToken) {
            $found = false;

            foreach ($hayTokens as $token) {
                if (levenshtein($token, $needleToken) <= $maxDistance || str_contains($token, $needleToken)) {
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                return false;
            }
        }

        return true;
    }

    private function messageIndicatesOtherRecipient(string $normalized): bool
    {
        return $this->containsAny($normalized, [
            'para otra persona', 'es para otra persona', 'para mi mama', 'para mi papa',
            'para mi esposa', 'para mi esposo', 'para mi novia', 'para mi novio',
            'para mi hermano', 'para mi hermana', 'para mi hijo', 'para mi hija',
            'para un amigo', 'para una amiga', 'para mi familia', 'no soy yo',
            'el pedido es para', 'el domicilio es para', 'recibe otra persona',
        ]);
    }

    private function isHelpRequest(string $normalized): bool
    {
        if ($normalized === '') {
            return false;
        }

        return $this->containsAny($normalized, [
            'no entiendo', 'no se como', 'no se usar', 'no se utiliza',
            'como pido', 'como pedir', 'como hago mi pedido', 'como hago un pedido',
            'como uso el enlace', 'como usar el enlace', 'no entiendo como',
            'no entiendo el enlace', 'ayuda con mi pedido', 'necesito ayuda',
        ]);
    }

    private function helpText(array $draft): string
    {
        $lines = [
            'Para pedir, escribe los platos y cantidades. Por ejemplo:',
            '1 pargo frito',
            '1 limonada',
            'Puedes escribirlos uno por línea o separados por coma.',
            'Para la ubicación: abre el enlace, mueve el pin y toca «Confirmar ubicación». Si el mapa no carga, escríbeme tu dirección y referencia por aquí.',
        ];

        if ($this->isActiveDraft($draft)) {
            $lines[] = 'Tu pedido actual sigue guardado.';
        }

        return implode("\n", $lines);
    }

    /**
     * Devuelve los segmentos de pedido cuando el cliente escribió varios ítems
     * en líneas separadas o en una misma línea ("una limonada y un pargo",
     * "1 limonada, 1 pargo", "1 limonada + 1 pargo").
     *
     * @param  array<int, Product>  $products
     * @param  array<int, Combo>  $combos
     * @return array<int, string>
     */
    private function multilineOrderLines(string $text, array $products = [], array $combos = []): array
    {
        $rawLines = preg_split('/\r\n|\r|\n/u', trim($text)) ?: [];
        $segments = [];

        foreach ($rawLines as $line) {
            $line = trim((string) $line);
            $line = preg_replace('/^[\-\*\x{2022}]+\s*/u', '', $line) ?? $line;
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            foreach ($this->splitOrderLineSegments($line, $products, $combos) as $segment) {
                $segment = trim($segment);

                if ($segment !== '') {
                    $segments[] = $segment;
                }
            }
        }

        return count($segments) >= 2 ? $segments : [];
    }

    /**
     * @param  array<int, Product>  $products
     * @param  array<int, Combo>  $combos
     * @return array<int, string>
     */
    private function splitOrderLineSegments(string $line, array $products, array $combos): array
    {
        $parts = preg_split('/\s*[,;+|]\s*/u', $line) ?: [$line];
        $segments = [];

        foreach ($parts as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            foreach ($this->splitOrderPartByConnector($part, $products, $combos) as $segment) {
                if (trim($segment) !== '') {
                    $segments[] = trim($segment);
                }
            }
        }

        return $segments;
    }

    /**
     * Divide "una limonada y un pargo" sin romper acompañamientos como
     * "pargo frito con patacones y arroz".
     *
     * @param  array<int, Product>  $products
     * @param  array<int, Combo>  $combos
     * @return array<int, string>
     */
    private function splitOrderPartByConnector(string $part, array $products, array $combos): array
    {
        if (preg_match_all('/\s+(?:y|e)\s+/iu', $part, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return [$part];
        }

        $segments = [];
        $start = 0;

        foreach ($matches[0] as $match) {
            $connector = (string) $match[0];
            $offset = (int) $match[1];
            $left = trim(substr($part, $start, $offset - $start));
            $right = trim(substr($part, $offset + strlen($connector)));

            if ($left !== '' && $right !== '' && $this->orderSegmentStartsNewItem($right, $products, $combos)) {
                $segments[] = $left;
                $start = $offset + strlen($connector);
            }
        }

        $segments[] = trim(substr($part, $start));

        return $segments;
    }

    /**
     * @param  array<int, Product>  $products
     * @param  array<int, Combo>  $combos
     */
    private function orderSegmentStartsNewItem(string $segment, array $products, array $combos): bool
    {
        $normalized = $this->normalize($segment);

        if ($normalized === '') {
            return false;
        }

        $firstWord = strtok($normalized, ' ');
        $firstWord = is_string($firstWord) ? $firstWord : '';
        $singular = str_ends_with($firstWord, 's') ? substr($firstWord, 0, -1) : $firstWord;

        if ($firstWord !== ''
            && (in_array($firstWord, self::GENERIC_SIDE_WORDS, true) || in_array($singular, self::GENERIC_SIDE_WORDS, true))) {
            return false;
        }

        if ($this->lineLooksLikeOrderItem($normalized)
            || $this->hasOrderIntent($normalized)
            || $this->hasAdditiveItemKeyword($normalized)) {
            return true;
        }

        if ($this->productClarification($normalized, $products) !== []) {
            return true;
        }

        return $this->lineMentionsMenuItem($normalized, $products, $combos);
    }

    /**
     * Analiza cada línea del pedido multilínea y devuelve los ítems claros y
     * las ambigüedades por línea. Si alguna línea no parece un ítem del menú,
     * devuelve vacío para no alterar el flujo normal (direcciones, nombres).
     *
     * @param  array<int, string>  $lines
     * @param  array<int, Product>  $products
     * @param  array<int, Combo>  $combos
     * @return array<int, array{normalized: string, candidates: array<int, Product>}>
     */
    private function multilineOrderEntries(array $lines, array $products, array $combos, ?string $pendingField, array $draft): array
    {
        $entries = [];
        $orderLikeLines = 0;

        foreach ($lines as $line) {
            $lineNormalized = $this->normalize($line);

            if ($lineNormalized === '') {
                continue;
            }

            $candidates = $this->productClarification($lineNormalized, $products);
            $mentionsItem = $candidates !== [] || $this->lineMentionsMenuItem($lineNormalized, $products, $combos);

            if (! $mentionsItem) {
                return [];
            }

            $explicitOrder = $this->lineLooksLikeOrderItem($lineNormalized)
                || $this->hasOrderIntent($lineNormalized)
                || $this->hasAdditiveItemKeyword($lineNormalized);

            if (in_array($pendingField, ['address', 'name', 'phone'], true) && ! $explicitOrder) {
                return [];
            }

            if ($explicitOrder || $pendingField === 'items' || $this->isActiveDraft($draft)) {
                $orderLikeLines++;
            }

            $entries[] = [
                'normalized' => $lineNormalized,
                'candidates' => $candidates,
            ];
        }

        if (count($entries) < 2) {
            return [];
        }

        if ($orderLikeLines === 0 && $pendingField !== 'items') {
            return [];
        }

        return $entries;
    }

    private function lineLooksLikeOrderItem(string $normalized): bool
    {
        if (preg_match('/^\s*\d{1,2}\b/u', $normalized) === 1) {
            return true;
        }

        $firstWord = strtok($normalized, ' ');

        return is_string($firstWord) && isset(self::NUMBER_WORDS[$firstWord]);
    }

    /**
     * @param  array<int, Product>  $products
     * @param  array<int, Combo>  $combos
     */
    private function lineMentionsMenuItem(string $lineNormalized, array $products, array $combos): bool
    {
        foreach ([$products, $combos] as $items) {
            foreach ($this->aliases($items) as $itemAliases) {
                foreach ($itemAliases as $alias) {
                    if ($alias !== '' && (
                        $this->matchPosition($lineNormalized, $alias) !== null
                        || $this->fuzzyMatchPosition($lineNormalized, $alias) !== null
                    )) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function normalize(string $text): string
    {
        return ChatMessageNormalizer::normalize($text);
    }

    private function money(float $value): float
    {
        return round($value, 2);
    }

    private function formatMoney(float $value): string
    {
        return '$'.number_format($value, 0, ',', '.');
    }
}
