<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class Promotion extends Model
{
    public const TYPE_PERCENTAGE = 'percentage';

    public const TYPE_FIXED = 'fixed';

    public const SCOPE_ALL = 'all';

    public const SCOPE_CATEGORY = 'category';

    public const SCOPE_PRODUCT = 'product';

    protected $fillable = [
        'restaurant_id',
        'name',
        'discount_type',
        'discount_value',
        'scope',
        'category_id',
        'product_id',
        'min_quantity',
        'starts_on',
        'ends_on',
        'days_of_week',
        'starts_time',
        'ends_time',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'discount_value' => 'decimal:2',
            'min_quantity' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'days_of_week' => 'array',
            'active' => 'boolean',
        ];
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    public function isCurrentlyActive(?\DateTimeInterface $at = null): bool
    {
        if (! (bool) $this->active) {
            return false;
        }

        $restaurant = $this->relationLoaded('restaurant') ? $this->restaurant : $this->restaurant()->first();
        $timezone = $restaurant instanceof Restaurant
            ? $restaurant->timezoneName()
            : (string) config('app.timezone', 'UTC');
        $now = $at === null
            ? Carbon::now($timezone)
            : Carbon::instance($at)->setTimezone($timezone);

        if ($this->starts_on !== null && $now->toDateString() < $this->starts_on->toDateString()) {
            return false;
        }

        if ($this->ends_on !== null && $now->toDateString() > $this->ends_on->toDateString()) {
            return false;
        }

        $days = $this->days_of_week;

        if (is_array($days) && $days !== []) {
            $days = array_map('intval', $days);

            if (! in_array($now->dayOfWeekIso, $days, true)) {
                return false;
            }
        }

        $start = $this->normalizeTime($this->starts_time);
        $end = $this->normalizeTime($this->ends_time);
        $nowTime = $now->format('H:i:s');

        if ($start !== null && $end !== null) {
            $inside = $start <= $end
                ? ($nowTime >= $start && $nowTime <= $end)
                : ($nowTime >= $start || $nowTime <= $end);

            if (! $inside) {
                return false;
            }
        } elseif ($start !== null && $nowTime < $start) {
            return false;
        } elseif ($end !== null && $nowTime > $end) {
            return false;
        }

        return true;
    }

    public function appliesToProduct(Product $product): bool
    {
        return match ($this->scope) {
            self::SCOPE_ALL => true,
            self::SCOPE_CATEGORY => $this->category_id !== null
                && (int) $product->category_id === (int) $this->category_id,
            self::SCOPE_PRODUCT => $this->product_id !== null
                && (int) $product->id === (int) $this->product_id,
            default => false,
        };
    }

    public function discountFor(float $eligibleSubtotal, int $quantity): float
    {
        if ($quantity < max(1, (int) $this->min_quantity) || $eligibleSubtotal <= 0) {
            return 0.0;
        }

        $value = (float) $this->discount_value;
        $discount = $this->discount_type === self::TYPE_PERCENTAGE
            ? $eligibleSubtotal * ($value / 100)
            : $value;

        return round(max(0.0, min($eligibleSubtotal, $discount)), 2);
    }

    public function estimatedSavingsFor(Product $product): float
    {
        if (! $this->appliesToProduct($product)) {
            return 0.0;
        }

        $quantity = max(1, (int) $this->min_quantity);
        $base = round((float) $product->price * $quantity, 2);

        return $this->discountFor($base, $quantity);
    }

    public function scopeLabel(): string
    {
        return match ($this->scope) {
            self::SCOPE_CATEGORY => $this->category?->name ?? 'categoría seleccionada',
            self::SCOPE_PRODUCT => $this->product?->name ?? 'producto seleccionado',
            default => 'todo el menú',
        };
    }

    public function discountLabel(): string
    {
        if ($this->discount_type === self::TYPE_PERCENTAGE) {
            return rtrim(rtrim(number_format((float) $this->discount_value, 2, ',', '.'), '0'), ',').'%';
        }

        return '$'.number_format((float) $this->discount_value, 0, ',', '.');
    }

    public function scheduleLabel(): ?string
    {
        $parts = [];

        if ($this->starts_on !== null || $this->ends_on !== null) {
            $parts[] = trim(
                ($this->starts_on?->format('d/m/Y') ?? 'hoy')
                .' al '
                .($this->ends_on?->format('d/m/Y') ?? 'sin límite')
            );
        }

        if (is_array($this->days_of_week) && $this->days_of_week !== []) {
            $labels = [1 => 'lun', 2 => 'mar', 3 => 'mié', 4 => 'jue', 5 => 'vie', 6 => 'sáb', 7 => 'dom'];
            $parts[] = implode(', ', array_map(
                fn ($day): string => $labels[(int) $day] ?? (string) $day,
                $this->days_of_week,
            ));
        }

        $start = $this->normalizeTime($this->starts_time);
        $end = $this->normalizeTime($this->ends_time);

        if ($start !== null || $end !== null) {
            $parts[] = trim(($start ?? '00:00').'–'.($end ?? '23:59'));
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    private function normalizeTime(mixed $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{2}:\d{2}$/', $value) === 1) {
            return $value.':00';
        }

        return $value;
    }
}
