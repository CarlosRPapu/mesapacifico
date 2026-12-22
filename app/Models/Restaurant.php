<?php

namespace App\Models;

use App\Support\RestaurantTheme;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class Restaurant extends Model
{
    /** Días ISO: 1=lunes ... 7=domingo. */
    private const SPANISH_DAYS = [
        1 => 'lunes',
        2 => 'martes',
        3 => 'miércoles',
        4 => 'jueves',
        5 => 'viernes',
        6 => 'sábado',
        7 => 'domingo',
    ];

    protected $fillable = [
        'business_id',
        'description',
        'phone',
        'whatsapp',
        'whatsapp_provider',
        'whatsapp_config',
        'delivery_paused',
        'base_prep_minutes',
        'address',
        'maps_url',
        'latitude',
        'longitude',
        'instagram',
        'status',
        'order_flow_mode',
        'command_output_mode',
        'ticket_paper_width',
        'show_prices_on_ticket',
        'accent_color',
        'secondary_color',
        'theme_palette',
        'cover_path',
        'plan_id',
        'billing_cycle',
        'expires_at',
        'trial_ends_at',
        'service_status',
        'currency',
        'timezone',
        'grace_days',
    ];

    protected function casts(): array
    {
        return [
            'delivery_paused' => 'boolean',
            'show_prices_on_ticket' => 'boolean',
            'base_prep_minutes' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'whatsapp_config' => 'array',
            'plan_id' => 'integer',
            'expires_at' => 'date',
            'trial_ends_at' => 'datetime',
            'grace_days' => 'integer',
        ];
    }

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * Paleta pública activa del restaurante (siempre una de las curadas).
     *
     * @return array<string, mixed>
     */
    public function themePalette(): array
    {
        return RestaurantTheme::resolve($this->theme_palette ?? null);
    }

    public function plan()
    {
        return $this->belongsTo(Plan::class);
    }

    public function categories()
    {
        return $this->hasMany(Category::class)->orderBy('sort_order');
    }

    public function products()
    {
        return $this->hasMany(Product::class)->orderBy('sort_order');
    }

    public function tables()
    {
        return $this->hasMany(RestaurantTable::class);
    }

    public function zones()
    {
        return $this->hasMany(Zone::class);
    }

    public function whatsappSessions()
    {
        return $this->hasMany(WhatsappSession::class);
    }

    public function promotions()
    {
        return $this->hasMany(Promotion::class);
    }

    public function combos()
    {
        return $this->hasMany(Combo::class)->orderBy('name');
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function tableSessions()
    {
        return $this->hasMany(TableSession::class);
    }

    public function orderRounds()
    {
        return $this->hasMany(OrderRound::class);
    }

    public static function orderFlowModes(): array
    {
        return ['direct_to_kitchen', 'require_confirmation'];
    }

    public static function commandOutputModes(): array
    {
        return ['kds_only', 'browser_print', 'hybrid'];
    }

    public static function ticketPaperWidths(): array
    {
        return ['58mm', '80mm', 'a4'];
    }

    public function orderFlowMode(): string
    {
        $mode = (string) ($this->order_flow_mode ?? '');

        return in_array($mode, self::orderFlowModes(), true) ? $mode : 'direct_to_kitchen';
    }

    public function commandOutputMode(): string
    {
        $mode = (string) ($this->command_output_mode ?? '');

        return in_array($mode, self::commandOutputModes(), true) ? $mode : 'kds_only';
    }

    public function ticketPaperWidth(): string
    {
        $width = strtolower((string) ($this->ticket_paper_width ?? ''));

        return in_array($width, self::ticketPaperWidths(), true) ? $width : '80mm';
    }

    public function showPricesOnTicket(): bool
    {
        return (bool) ($this->show_prices_on_ticket ?? false);
    }

    public function requiresOrderConfirmation(): bool
    {
        return $this->orderFlowMode() === 'require_confirmation';
    }

    public function smartLinks()
    {
        return $this->hasMany(SmartLink::class);
    }

    public function paymentValidators()
    {
        return $this->hasMany(PaymentValidator::class)->orderBy('name');
    }

    /**
     * Indica si el restaurante acepta efectivo según su configuración de pagos.
     */
    public function cashEnabled(): bool
    {
        $config = is_array($this->whatsapp_config) ? $this->whatsapp_config : [];

        $stored = $config['payment_methods_config'] ?? null;

        if (is_array($stored) && $stored !== []) {
            return (bool) ($stored['efectivo']['enabled'] ?? false);
        }

        if (array_key_exists('accepts_cash', $config)) {
            return (bool) $config['accepts_cash'];
        }

        $methods = array_map('strtolower', (array) ($config['payment_methods'] ?? []));

        return $methods === [] || in_array('efectivo', $methods, true);
    }

    /**
     * Indica si adjuntar el comprobante es obligatorio al pagar con un medio
     * digital en el checkout web. Por defecto es opcional.
     */
    public function paymentProofRequired(): bool
    {
        $config = is_array($this->whatsapp_config) ? $this->whatsapp_config : [];

        return $this->paymentProofAlertsEnabled() && (bool) ($config['payment_proof_required'] ?? false);
    }

    /**
     * Franja horaria configurada para aceptar efectivo. Null = todo el día.
     *
     * @return array{start: ?string, end: ?string}|null
     */
    public function cashWindow(): ?array
    {
        $config = is_array($this->whatsapp_config) ? $this->whatsapp_config : [];

        $start = $this->normalizeCashTime($config['cash_start_time'] ?? null);
        $end = $this->normalizeCashTime($config['cash_end_time'] ?? null);

        if ($start === null && $end === null) {
            return null;
        }

        return ['start' => $start, 'end' => $end];
    }

    public function cashWindowLabel(): ?string
    {
        $window = $this->cashWindow();

        if ($window === null) {
            return null;
        }

        if ($window['start'] !== null && $window['end'] !== null) {
            return 'de '.$window['start'].' a '.$window['end'];
        }

        if ($window['start'] !== null) {
            return 'a partir de las '.$window['start'];
        }

        return 'hasta las '.$window['end'];
    }

    /**
     * Zona horaria del restaurante. Usa la configurada o la de la aplicación.
     */
    public function timezoneName(): string
    {
        $config = is_array($this->whatsapp_config) ? $this->whatsapp_config : [];
        $timezone = trim((string) ($config['timezone'] ?? ''));

        if ($timezone !== '' && in_array($timezone, timezone_identifiers_list(), true)) {
            return $timezone;
        }

        $column = trim((string) ($this->timezone ?? ''));

        if ($column !== '' && in_array($column, timezone_identifiers_list(), true)) {
            return $column;
        }

        $fallback = (string) config('app.timezone', 'UTC');

        return $fallback !== '' ? $fallback : 'UTC';
    }

    /**
     * Fecha de "hoy" en la zona horaria del local (formato Y-m-d).
     */
    public function todayDateString(?\DateTimeInterface $at = null): string
    {
        $timezone = $this->timezoneName();
        $now = $at === null ? Carbon::now($timezone) : Carbon::instance($at)->setTimezone($timezone);

        return $now->toDateString();
    }

    /**
     * Rango [inicio, fin] de un día en la zona del local, expresado en la
     * zona horaria con la que se guardan los timestamps de la aplicación.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function dayRange(?string $date = null, ?\DateTimeInterface $at = null): array
    {
        $timezone = $this->timezoneName();
        $appTimezone = (string) config('app.timezone', $timezone);

        if ($date !== null) {
            $start = Carbon::createFromFormat('Y-m-d', $date, $timezone)->startOfDay();
        } else {
            $now = $at === null ? Carbon::now($timezone) : Carbon::instance($at)->setTimezone($timezone);
            $start = $now->copy()->startOfDay();
        }

        return [
            $start->copy()->setTimezone($appTimezone),
            $start->copy()->endOfDay()->setTimezone($appTimezone),
        ];
    }

    /**
     * Indica si el plan contratado incluye el bot de WhatsApp con IA.
     *
     * Los restaurantes heredados (sin plan) mantienen el comportamiento previo.
     */
    public function whatsappBotEnabled(): bool
    {
        return app(\App\Services\PlanEntitlementService::class)->whatsappAiEnabled($this);
    }

    public function paymentProofAlertsEnabled(): bool
    {
        return app(\App\Services\PlanEntitlementService::class)->paymentProofAlertsEnabled($this);
    }

    public function planSlug(): ?string
    {
        return app(\App\Services\PlanEntitlementService::class)->slugFor($this);
    }

    /** @return array<string, mixed>|null */
    public function planLimits(): ?array
    {
        return app(\App\Services\PlanEntitlementService::class)->limitsFor($this);
    }

    public function trialEndsAt(): ?Carbon
    {
        return app(\App\Services\PlanEntitlementService::class)->trialEndsAt($this);
    }

    public function trialExpired(?\DateTimeInterface $at = null): bool
    {
        return app(\App\Services\PlanEntitlementService::class)->trialExpired($this, $at);
    }

    /** Límite de usuarios del plan. Null = ilimitado. */
    public function maxUsers(): ?int
    {
        return app(\App\Services\PlanEntitlementService::class)->maxUsers($this);
    }

    public function maxBranches(): ?int
    {
        return app(\App\Services\PlanEntitlementService::class)->maxBranches($this);
    }

    public function maxWhatsappInstances(): ?int
    {
        return app(\App\Services\PlanEntitlementService::class)->maxWhatsappInstances($this);
    }

    public function canAddWhatsappInstance(?string $instanceName = null): bool
    {
        return app(\App\Services\PlanEntitlementService::class)->canCreateWhatsappInstance($this, $instanceName);
    }

    public function userCount(): int
    {
        $business = $this->business;

        return $business ? (int) $business->users()->count() : 0;
    }

    public function canAddUser(): bool
    {
        $max = $this->maxUsers();

        return $max === null || $this->userCount() < $max;
    }

    /**
     * Un restaurante con plan se considera vencido cuando pasó su fecha de
     * vencimiento más los días de gracia configurados.
     */
    public function isExpired(?\DateTimeInterface $at = null): bool
    {
        if ($this->expires_at === null) {
            return false;
        }

        $now = $at === null ? Carbon::now() : Carbon::instance($at);
        $limit = $this->expires_at->copy()->endOfDay()->addDays(max(0, (int) $this->grace_days));

        return $limit->lt($now);
    }

    /**
     * Servicio activo: respeta suspensión manual, vencimiento y, para
     * restaurantes heredados sin plan, la suscripción del negocio.
     */
    public function isServiceActive(): bool
    {
        if ($this->service_status === 'suspended') {
            return false;
        }

        if ($this->expires_at !== null) {
            return ! $this->isExpired();
        }

        if ($this->plan_id !== null) {
            return true;
        }

        return (bool) ($this->business?->hasActiveService() ?? false);
    }

    public function canReceiveOrders(): bool
    {
        return $this->status === 'open' && $this->isServiceActive();
    }

    /**
     * Bloqueo de acceso al panel por estado del plan.
     *
     * Un restaurante con plan vencido (pasada su fecha de vencimiento más los
     * días de gracia) o suspendido manualmente no debe poder usar el panel.
     * Los restaurantes heredados sin plan ni vencimiento conservan el acceso
     * previo para no romper cuentas antiguas.
     */
    public function isPanelLocked(): bool
    {
        if ($this->service_status === 'suspended') {
            return true;
        }

        return $this->expires_at !== null && $this->isExpired();
    }

    /** connected | disconnected | not_included */
    public function whatsappConnectionStatus(): string
    {
        if (! $this->whatsappBotEnabled()) {
            return 'not_included';
        }

        $config = is_array($this->whatsapp_config) ? $this->whatsapp_config : [];
        $state = strtolower(trim((string) ($config['connection_state'] ?? '')));

        return in_array($state, ['open', 'connected', 'online', 'authenticated'], true)
            ? 'connected'
            : 'disconnected';
    }

    public function whatsappConnectionLabel(): string
    {
        return match ($this->whatsappConnectionStatus()) {
            'connected' => 'Conectado',
            'not_included' => 'No incluido en plan',
            default => 'Desconectado',
        };
    }

    public function serviceStatusLabel(): string
    {
        if ($this->service_status === 'suspended' || $this->isExpired()) {
            return 'Suspendido';
        }

        if ($this->service_status === 'pilot') {
            return 'Piloto';
        }

        return $this->isServiceActive() ? 'Activo' : 'Inactivo';
    }

    /**
     * Verifica si el efectivo está habilitado y dentro del horario permitido.
     */
    public function acceptsCashNow(?\DateTimeInterface $at = null): bool
    {
        if (! $this->cashEnabled()) {
            return false;
        }

        $window = $this->cashWindow();

        if ($window === null) {
            return true;
        }

        $now = $at === null
            ? Carbon::now($this->timezoneName())
            : Carbon::instance($at)->setTimezone($this->timezoneName());

        $time = $now->format('H:i');
        $start = $window['start'];
        $end = $window['end'];

        if ($start !== null && $end !== null) {
            if ($start === $end) {
                return true;
            }

            return $start < $end
                ? $time >= $start && $time <= $end
                : $time >= $start || $time <= $end;
        }

        if ($start !== null) {
            return $time >= $start;
        }

        return $time <= $end;
    }

    private function normalizeCashTime(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        if (preg_match('/^(\d{1,2}):(\d{2})/', $value, $matches) !== 1) {
            return null;
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];

        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return is_array($this->whatsapp_config) ? $this->whatsapp_config : [];
    }

    /**
     * Horario de apertura por día de la semana (ISO: 1=lunes ... 7=domingo).
     * Cada día indica si está activo y su ventana de apertura/cierre.
     *
     * @return array<int, array{enabled: bool, open: ?string, close: ?string}>
     */
    public function openingHours(): array
    {
        $config = $this->config();
        $raw = is_array($config['opening_hours'] ?? null) ? $config['opening_hours'] : [];
        $days = [];

        foreach (self::SPANISH_DAYS as $iso => $name) {
            $entry = $raw[$iso] ?? $raw[(string) $iso] ?? [];
            $entry = is_array($entry) ? $entry : [];

            $days[$iso] = [
                'enabled' => (bool) ($entry['enabled'] ?? true),
                'open' => $this->normalizeCashTime($entry['open'] ?? null),
                'close' => $this->normalizeCashTime($entry['close'] ?? null),
            ];
        }

        return $days;
    }

    /**
     * Indica si el restaurante tiene un horario configurado. Si nunca se
     * configuró, se considera siempre abierto para no romper el flujo previo.
     */
    public function hasOpeningHours(): bool
    {
        $config = $this->config();
        $raw = $config['opening_hours'] ?? null;

        return is_array($raw) && $raw !== [];
    }

    public function ordersPaused(): bool
    {
        return (bool) ($this->config()['orders_paused'] ?? false);
    }

    public function ordersPauseReason(): ?string
    {
        $reason = trim((string) ($this->config()['orders_pause_reason'] ?? ''));

        return $reason !== '' ? $reason : null;
    }

    /**
     * Ajuste manual vigente. Devuelve true=pausa manual, false=apertura
     * manual y null=sin ajuste manual activo (manda el horario).
     */
    public function activeManualOrderPause(?\DateTimeInterface $at = null): ?bool
    {
        $config = $this->config();

        if (! array_key_exists('orders_paused', $config)) {
            return null;
        }

        $paused = (bool) $config['orders_paused'];
        $untilRaw = $config['orders_manual_until'] ?? null;

        if (! is_string($untilRaw) || trim($untilRaw) === '') {
            // Compatibilidad: las pausas manuales antiguas se respetan hasta
            // que el usuario las cambie.
            return $paused ? true : null;
        }

        try {
            $until = Carbon::parse($untilRaw)->setTimezone($this->timezoneName());
        } catch (\Throwable $e) {
            return $paused ? true : null;
        }

        $now = $at === null
            ? Carbon::now($this->timezoneName())
            : Carbon::instance($at)->setTimezone($this->timezoneName());

        return $now->lt($until) ? $paused : null;
    }

    /**
     * Próximo cambio automático del horario (apertura o cierre). Se usa como
     * vencimiento de un ajuste manual para no pisarlo en cada refresco.
     */
    public function nextOrderScheduleTransition(?\DateTimeInterface $at = null): ?Carbon
    {
        if (! $this->hasOpeningHours()) {
            return null;
        }

        $now = $at === null
            ? Carbon::now($this->timezoneName())
            : Carbon::instance($at)->setTimezone($this->timezoneName());
        $hours = $this->openingHours();
        $candidates = [];
        $start = $now->copy()->startOfDay();

        // Se incluye el día anterior para detectar el cierre de una ventana
        // nocturna que empezó ayer (por ejemplo 08:00-07:00).
        for ($offset = -1; $offset <= 8; $offset++) {
            $day = $start->copy()->addDays($offset);
            $candidates[] = $day->copy();

            $entry = $hours[(int) $day->isoWeekday()] ?? null;

            if (
                $entry === null
                || ! $entry['enabled']
                || $entry['open'] === null
                || $entry['close'] === null
                || $entry['open'] === $entry['close']
            ) {
                continue;
            }

            $candidates[] = $day->copy()->setTimeFromTimeString($entry['open']);
            $closeDay = $entry['open'] < $entry['close'] ? $day->copy() : $day->copy()->addDay();
            // El cierre es inclusivo en la ventana; el primer minuto cerrado
            // es el siguiente, y ahí ocurre el cambio automático de estado.
            $candidates[] = $closeDay->copy()->setTimeFromTimeString($entry['close'])->addMinute();
        }

        usort($candidates, static fn (Carbon $a, Carbon $b): int => $a->getTimestamp() <=> $b->getTimestamp());

        foreach ($candidates as $candidate) {
            if ($candidate->lte($now)) {
                continue;
            }

            $before = $candidate->copy()->subSecond();

            if ($this->isWithinOpeningHours($before) !== $this->isWithinOpeningHours($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Estado efectivo de recepción de pedidos combinando horario, ajuste
     * manual y suspensión del servicio.
     *
     * @return array{state: string, paused: bool, source: string, label: string, message: ?string, notice: ?string, next_open: ?string}
     */
    public function orderReceptionState(?\DateTimeInterface $at = null): array
    {
        $now = $at === null
            ? Carbon::now($this->timezoneName())
            : Carbon::instance($at)->setTimezone($this->timezoneName());

        $manual = $this->activeManualOrderPause($now);

        if ($manual === true) {
            $message = 'Por el momento no estamos recibiendo pedidos. Los pedidos están pausados temporalmente';
            $reason = $this->ordersPauseReason();

            if ($reason !== null) {
                $message .= ' ('.$reason.')';
            }

            $message .= '.';
            $next = $this->nextOpeningLabel($now);

            if ($next !== null) {
                $message .= ' Volvemos a abrir '.$next.'.';
            } else {
                $message .= ' Vuelve pronto.';
            }

            return [
                'state' => 'paused',
                'paused' => true,
                'source' => 'manual',
                'label' => 'Pausado manualmente',
                'message' => $message,
                'notice' => 'Aviso: '.$message,
                'next_open' => $next,
            ];
        }

        if (! $this->isServiceActive()) {
            $message = 'El restaurante no está recibiendo pedidos en este momento. Intenta nuevamente más tarde.';

            return [
                'state' => 'suspended',
                'paused' => true,
                'source' => 'service',
                'label' => 'Servicio suspendido',
                'message' => $message,
                'notice' => 'Aviso: '.$message,
                'next_open' => null,
            ];
        }

        if ($this->status !== 'open') {
            $message = 'Por el momento no estamos recibiendo pedidos.';

            return [
                'state' => 'closed',
                'paused' => true,
                'source' => 'status',
                'label' => 'Cerrado',
                'message' => $message,
                'notice' => 'Aviso: '.$message,
                'next_open' => null,
            ];
        }

        if ($manual === false) {
            return [
                'state' => 'open',
                'paused' => false,
                'source' => 'manual',
                'label' => 'Activo (apertura manual)',
                'message' => null,
                'notice' => null,
                'next_open' => null,
            ];
        }

        if (! $this->isWithinOpeningHours($now)) {
            $next = $this->nextOpeningLabel($now);
            $message = 'Por el momento no estamos recibiendo pedidos.'.($next !== null ? ' Volvemos a abrir '.$next.'.' : ' Vuelve pronto.');

            return [
                'state' => 'closed',
                'paused' => true,
                'source' => 'schedule',
                'label' => $next !== null ? 'Fuera de horario · abre '.$next : 'Fuera de horario',
                'message' => $message,
                'notice' => 'Aviso: '.$message,
                'next_open' => $next,
            ];
        }

        return [
            'state' => 'open',
            'paused' => false,
            'source' => 'schedule',
            'label' => 'Activo por horario',
            'message' => null,
            'notice' => null,
            'next_open' => null,
        ];
    }

    /**
     * Devuelve si el restaurante acepta pedidos ahora y el mensaje a mostrar.
     *
     * @return array{state: string, message: ?string, notice: ?string, next_open: ?string}
     */
    public function ordersAvailability(?\DateTimeInterface $at = null): array
    {
        $state = $this->orderReceptionState($at);

        return [
            'state' => $state['state'],
            'message' => $state['message'],
            'notice' => $state['notice'],
            'next_open' => $state['next_open'],
        ];
    }

    /**
     * Pausa efectiva de domicilio. El interruptor unificado también guarda
     * delivery_paused; cuando la pausa manual vence por horario ese flag puede
     * quedar obsoleto y no debe contradecir la reapertura del restaurante.
     */
    public function deliveryPausedNow(?\DateTimeInterface $at = null): bool
    {
        if (! (bool) $this->delivery_paused) {
            return false;
        }

        $config = $this->config();

        if (
            array_key_exists('orders_paused', $config)
            && (bool) $config['orders_paused']
            && $this->activeManualOrderPause($at) === null
        ) {
            return false;
        }

        return true;
    }

    public function deliveryAvailableNow(?\DateTimeInterface $at = null): bool
    {
        return ($this->ordersAvailability($at)['state'] ?? 'open') === 'open'
            && ! $this->deliveryPausedNow($at);
    }

    public function isWithinOpeningHours(?\DateTimeInterface $at = null): bool
    {
        if (! $this->hasOpeningHours()) {
            return true;
        }

        $now = $at === null
            ? Carbon::now($this->timezoneName())
            : Carbon::instance($at)->setTimezone($this->timezoneName());
        $time = $now->format('H:i');
        $day = (int) $now->isoWeekday();
        $hours = $this->openingHours();

        if ($this->timeWithinOpeningWindow($time, $hours[$day] ?? null, false)) {
            return true;
        }

        $previousDay = $day === 1 ? 7 : $day - 1;

        return $this->timeWithinOpeningWindow($time, $hours[$previousDay] ?? null, true);
    }

    /**
     * @param  array{enabled: bool, open: ?string, close: ?string}|null  $entry
     */
    private function timeWithinOpeningWindow(string $time, ?array $entry, bool $allowMorning): bool
    {
        if ($entry === null || ! $entry['enabled']) {
            return false;
        }

        $open = $entry['open'];
        $close = $entry['close'];

        // Sin horas configuradas, el día se considera abierto todo el día.
        if ($open === null || $close === null || $open === $close) {
            return true;
        }

        if ($open < $close) {
            return $time >= $open && $time <= $close;
        }

        // Ventana que cruza la medianoche (ej. 18:00 a 02:00).
        if ($time >= $open) {
            return true;
        }

        return $allowMorning && $time <= $close;
    }

    /**
     * Próxima apertura legible ("hoy a las 11:00", "mañana a las 11:00"...).
     */
    public function nextOpeningLabel(?\DateTimeInterface $at = null): ?string
    {
        if (! $this->hasOpeningHours()) {
            return null;
        }

        $now = $at === null
            ? Carbon::now($this->timezoneName())
            : Carbon::instance($at)->setTimezone($this->timezoneName());
        $hours = $this->openingHours();

        for ($offset = 0; $offset <= 7; $offset++) {
            $day = $now->copy()->addDays($offset);
            $entry = $hours[(int) $day->isoWeekday()] ?? null;

            if ($entry === null || ! $entry['enabled']) {
                continue;
            }

            $open = $entry['open'];

            if ($open === null) {
                if ($offset === 0) {
                    return 'hoy';
                }

                return $this->dayLabel($offset, $day);
            }

            [$hour, $minute] = array_map('intval', explode(':', $open));
            $candidate = $day->copy()->setTime($hour, $minute, 0);

            if ($candidate->gt($now)) {
                $when = $offset === 0 ? 'hoy' : ($offset === 1 ? 'mañana' : 'el '.$this->dayLabel($offset, $day));

                return $when.' a las '.$open;
            }
        }

        return null;
    }

    private function dayLabel(int $offset, Carbon $day): string
    {
        if ($offset === 1) {
            return 'mañana';
        }

        return self::SPANISH_DAYS[(int) $day->isoWeekday()] ?? $day->format('l');
    }

    public function scheduleStatusLabel(): string
    {
        $reception = $this->orderReceptionState();

        return match ($reception['state']) {
            'open' => $reception['source'] === 'manual' ? 'Recibiendo pedidos (manual)' : 'Recibiendo pedidos',
            'paused' => 'Pedidos pausados',
            'closed' => 'Cerrado / fuera de horario',
            default => 'No disponible',
        };
    }

    /**
     * Resumen diario del horario, para mostrar en el panel.
     *
     * @return array<int, string>
     */
    public function openingHoursLabels(): array
    {
        $labels = [];

        foreach ($this->openingHours() as $iso => $entry) {
            $label = self::SPANISH_DAYS[$iso] ?? (string) $iso;

            if (! $entry['enabled']) {
                $labels[$iso] = $label.': cerrado';

                continue;
            }

            $labels[$iso] = $label.': '.($entry['open'] !== null && $entry['close'] !== null
                ? $entry['open'].'–'.$entry['close']
                : 'todo el día');
        }

        return $labels;
    }
}
