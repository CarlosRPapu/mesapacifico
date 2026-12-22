<?php

namespace App\Support;

class PlanCatalog
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        $plans = config('mesa_pacifico_plans.plans');

        if (is_array($plans) && $plans !== []) {
            return $plans;
        }

        $raw = config('mesa_pacifico_plans', []);

        if (! is_array($raw)) {
            return [];
        }

        unset($raw['plans']);

        return $raw;
    }

    /**
     * Normaliza alias históricos (por ejemplo el slug 'pilot' de la tabla
     * plans) al slug canónico del catálogo ('piloto').
     */
    public static function normalizeSlug(?string $slug): ?string
    {
        $slug = strtolower(trim((string) $slug));

        if ($slug === '') {
            return null;
        }

        if ($slug === 'pilot') {
            $slug = 'piloto';
        }

        return array_key_exists($slug, self::all()) ? $slug : null;
    }

    /** @return array<string, mixed>|null */
    public static function get(?string $slug): ?array
    {
        $normalized = self::normalizeSlug($slug);

        return $normalized !== null ? (self::all()[$normalized] ?? null) : null;
    }

    public static function has(?string $slug): bool
    {
        return self::get($slug) !== null;
    }

    public static function name(string $slug): string
    {
        $plan = self::get($slug);

        return is_array($plan) ? (string) ($plan['name'] ?? ucfirst($slug)) : ucfirst($slug);
    }

    public static function priceCop(string $slug): int
    {
        $plan = self::get($slug);

        return is_array($plan) ? (int) ($plan['price_cop'] ?? 0) : 0;
    }

    public static function formattedPrice(string $slug): string
    {
        return number_format(self::priceCop($slug), 0, ',', '.');
    }

    /** Slug que usa la tabla `plans` para mantener compatibilidad. */
    public static function toDbSlug(string $slug): string
    {
        $normalized = self::normalizeSlug($slug) ?? $slug;

        return $normalized === 'piloto' ? 'pilot' : $normalized;
    }

    /** @var array<int, string> */
    public const CYCLES = ['monthly', 'quarterly', 'semiannual'];

    public static function normalizeCycle(?string $cycle, bool $trial = false): string
    {
        if ($trial) {
            return 'pilot';
        }

        $cycle = strtolower(trim((string) $cycle));

        $map = [
            'mensual' => 'monthly',
            'monthly' => 'monthly',
            'trimestral' => 'quarterly',
            'quarterly' => 'quarterly',
            'semestral' => 'semiannual',
            'semiannual' => 'semiannual',
            'anual' => 'semiannual',
            'annual' => 'semiannual',
        ];

        $normalized = $map[$cycle] ?? 'monthly';

        return in_array($normalized, self::CYCLES, true) ? $normalized : 'monthly';
    }

    /** @return array{key: string, label: string, period: string, months: int} */
    public static function cycleMeta(string $cycle): array
    {
        return match ($cycle) {
            'quarterly' => ['key' => 'quarterly', 'label' => 'Trimestral', 'period' => 'trimestre', 'months' => 3],
            'semiannual' => ['key' => 'semiannual', 'label' => 'Semestral', 'period' => 'semestre', 'months' => 6],
            default => ['key' => 'monthly', 'label' => 'Mensual', 'period' => 'mes', 'months' => 1],
        };
    }

    /** @return array{monthly: int, quarterly: int, semiannual: int} */
    public static function cycleDiscounts(string $slug): array
    {
        $normalized = self::normalizeSlug($slug);
        $copy = $normalized !== null ? config('landing.plans.'.$normalized.'.discounts', []) : [];
        $copy = is_array($copy) ? $copy : [];

        $defaultQuarterly = $normalized === 'piloto' || $normalized === null ? 0 : 10;
        $defaultSemiannual = $normalized === 'piloto' || $normalized === null ? 0 : 20;

        return [
            'monthly' => 0,
            'quarterly' => (int) ($copy['quarterly'] ?? $defaultQuarterly),
            'semiannual' => (int) ($copy['semiannual'] ?? $defaultSemiannual),
        ];
    }

    public static function priceForCycle(string $slug, ?string $cycle = 'monthly'): float
    {
        $monthly = (float) self::priceCop($slug);

        if ($monthly <= 0) {
            return 0.0;
        }

        $normalized = self::normalizeCycle($cycle);

        if ($normalized === 'monthly') {
            return $monthly;
        }

        $meta = self::cycleMeta($normalized);
        $discounts = self::cycleDiscounts($slug);

        return round($monthly * $meta['months'] * (1 - ($discounts[$normalized] / 100)), 2);
    }

    /**
     * @return array<int, array{key: string, label: string, period: string, months: int, discount: int, price: float, price_formatted: string, per_month_formatted: string, is_default: bool}>
     */
    public static function cyclesFor(string $slug, ?string $selected = null, bool $trial = false): array
    {
        if ($trial || self::normalizeSlug($slug) === 'piloto') {
            return [];
        }

        $selectedKey = self::normalizeCycle($selected);
        $discounts = self::cycleDiscounts($slug);
        $cycles = [];

        foreach (self::CYCLES as $key) {
            $meta = self::cycleMeta($key);
            $price = self::priceForCycle($slug, $key);
            $discount = (int) ($discounts[$key] ?? 0);

            $cycles[] = [
                'key' => $key,
                'label' => $meta['label'],
                'period' => $meta['period'],
                'months' => $meta['months'],
                'discount' => $discount,
                'price' => $price,
                'price_formatted' => number_format($price, 0, ',', '.'),
                'per_month_formatted' => number_format($price / $meta['months'], 0, ',', '.'),
                'is_default' => $key === $selectedKey,
            ];
        }

        return $cycles;
    }
}
