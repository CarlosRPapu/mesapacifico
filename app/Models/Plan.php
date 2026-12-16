<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    public const SLUG_PILOT = 'pilot';

    public const SLUG_NORMAL = 'normal';

    public const SLUG_IA = 'ia';

    public const SLUG_FULL = 'full';

    /** Días de servicio por ciclo (pilot usa trial_days). */
    public const CYCLE_DAYS = [
        'monthly' => 30,
        'quarterly' => 90,
        'semiannual' => 180,
    ];

    protected $fillable = [
        'slug',
        'name',
        'monthly_price',
        'quarterly_discount',
        'semiannual_discount',
        'max_users',
        'whatsapp_bot_enabled',
        'trial_days',
        'features',
        'active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'quarterly_discount' => 'integer',
            'semiannual_discount' => 'integer',
            'max_users' => 'integer',
            'whatsapp_bot_enabled' => 'boolean',
            'trial_days' => 'integer',
            'active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function restaurants()
    {
        return $this->hasMany(Restaurant::class);
    }

    public function daysFor(string $cycle): int
    {
        if ($cycle === 'pilot' || $cycle === self::SLUG_PILOT) {
            return max(0, (int) $this->trial_days);
        }

        return self::CYCLE_DAYS[$cycle] ?? 0;
    }

    public function priceFor(string $cycle): float
    {
        $monthly = (float) $this->monthly_price;

        return match ($cycle) {
            'quarterly' => round($monthly * 3 * (1 - ($this->quarterly_discount / 100)), 2),
            'semiannual' => round($monthly * 6 * (1 - ($this->semiannual_discount / 100)), 2),
            'pilot' => 0.0,
            default => $monthly,
        };
    }

    public function maxUsers(): ?int
    {
        return $this->max_users === null ? null : (int) $this->max_users;
    }
}
