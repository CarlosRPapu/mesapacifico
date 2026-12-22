<?php

namespace App\Models;

use App\Support\PlanCatalog;
use Illuminate\Database\Eloquent\Model;

class PlanRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_CONTACTED = 'contacted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'plan_slug',
        'billing_cycle',
        'status',
        'trial_ends_at',
        'restaurant_name',
        'owner_name',
        'email',
        'phone',
        'city',
        'notes',
        'business_id',
        'restaurant_id',
        'provisioned_at',
    ];

    protected function casts(): array
    {
        return [
            'trial_ends_at' => 'datetime',
            'provisioned_at' => 'datetime',
            'business_id' => 'integer',
            'restaurant_id' => 'integer',
        ];
    }

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function accountCreated(): bool
    {
        return $this->provisioned_at !== null || $this->business_id !== null || $this->restaurant_id !== null;
    }

    public function statusLabel(): string
    {
        return match ((string) $this->status) {
            self::STATUS_CONTACTED => 'Contactado',
            self::STATUS_APPROVED => 'Aprobado',
            self::STATUS_REJECTED => 'Rechazado',
            default => 'Pendiente',
        };
    }

    /**
     * Enlace de WhatsApp para que el equipo root contacte al negocio que
     * envió la solicitud, con el folio y plan prellenados.
     */
    public function businessWhatsappUrl(): string
    {
        $digits = preg_replace('/\D+/', '', (string) $this->phone) ?? '';

        if ($digits === '') {
            return '';
        }

        if (strlen($digits) === 10 && str_starts_with($digits, '3')) {
            $digits = '57'.$digits;
        }

        $price = '$'.$this->cyclePriceFormatted().' COP';
        $planLine = $this->isTrial()
            ? 'Plan Piloto - prueba gratis por '.((int) ($this->planConfig()['trial_days'] ?? 15)).' días'
            : $this->planName().' - '.$this->billingCycleLabel().' ('.$price.' / '.$this->cyclePeriodLabel().')';

        $lines = [
            'Hola '.$this->owner_name.', te saludamos de Mesa Pacífico.',
            'Recibimos tu solicitud '.$this->folio().' para '.$this->restaurant_name.'.',
            'Plan solicitado: '.$planLine,
            'Queremos ayudarte a activar tu cuenta y resolver tus dudas.',
        ];

        return 'https://wa.me/'.$digits.'?text='.rawurlencode(implode("\n", $lines));
    }

    public function folio(): string
    {
        return 'MP-'.str_pad((string) $this->getKey(), 5, '0', STR_PAD_LEFT);
    }

    /** @return array<string, mixed>|null */
    public function planConfig(): ?array
    {
        return PlanCatalog::get($this->plan_slug);
    }

    public function planName(): string
    {
        $plan = $this->planConfig();

        return is_array($plan) ? (string) ($plan['name'] ?? ucfirst((string) $this->plan_slug)) : ucfirst((string) $this->plan_slug);
    }

    public function priceCop(): int
    {
        return (int) round($this->cyclePrice());
    }

    public function isTrial(): bool
    {
        return $this->trial_ends_at !== null || $this->plan_slug === 'piloto';
    }

    public function normalizedBillingCycle(): string
    {
        if ($this->isTrial()) {
            return 'pilot';
        }

        return PlanCatalog::normalizeCycle($this->billing_cycle ?? 'monthly');
    }

    public function billingCycleLabel(): string
    {
        if ($this->isTrial()) {
            return 'Prueba gratis';
        }

        return PlanCatalog::cycleMeta($this->normalizedBillingCycle())['label'];
    }

    public function cyclePeriodLabel(): string
    {
        return PlanCatalog::cycleMeta($this->normalizedBillingCycle())['period'];
    }

    public function cyclePrice(): float
    {
        if ($this->isTrial()) {
            return 0.0;
        }

        $slug = PlanCatalog::normalizeSlug($this->plan_slug);

        if ($slug === null) {
            return 0.0;
        }

        $cycle = $this->normalizedBillingCycle();

        try {
            $plan = Plan::query()
                ->where('slug', PlanCatalog::toDbSlug($slug))
                ->where('active', true)
                ->first();

            if ($plan instanceof Plan) {
                return (float) $plan->priceFor($cycle);
            }
        } catch (\Throwable $e) {
            // Fallback a configuración.
        }

        return PlanCatalog::priceForCycle($slug, $cycle);
    }

    public function cyclePriceFormatted(): string
    {
        return number_format($this->cyclePrice(), 0, ',', '.');
    }

    public function whatsappUrl(): string
    {
        $number = preg_replace('/\D+/', '', (string) config('services.whatsapp.sales_whatsapp', '573000000000')) ?: '573000000000';
        $price = '$'.$this->cyclePriceFormatted().' COP';
        $plan = $this->planConfig();

        $priceLine = $this->isTrial()
            ? 'Prueba gratis por '.((int) ($plan['trial_days'] ?? 15)).' días'
            : 'Precio: '.$price.' / '.$this->cyclePeriodLabel().' (ciclo '.$this->billingCycleLabel().')';

        $lines = [
            'Hola Mesa Pacífico, quiero solicitar un plan.',
            'Folio: '.$this->folio(),
            'Plan: '.$this->planName().' ('.$this->plan_slug.')',
            $priceLine,
            'Restaurante: '.$this->restaurant_name,
            'Contacto: '.$this->owner_name.' - '.$this->phone,
            $this->city ? 'Ciudad: '.$this->city : null,
        ];

        $message = implode("\n", array_filter($lines, fn ($line) => $line !== null));

        return 'https://wa.me/'.$number.'?text='.rawurlencode($message);
    }
}
