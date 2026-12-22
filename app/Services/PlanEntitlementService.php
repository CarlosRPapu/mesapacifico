<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Restaurant;
use App\Support\PlanCatalog;
use Illuminate\Support\Carbon;

/**
 * Resuelve las capacidades efectivas del plan activo de un restaurante a
 * partir de config/mesa_pacifico_plans.php.
 *
 * Los restaurantes heredados sin plan conservan el comportamiento anterior
 * (sin restricciones nuevas) para no romper cuentas existentes.
 */
class PlanEntitlementService
{
    public function slugFor(Restaurant $restaurant): ?string
    {
        $plan = $restaurant->relationLoaded('plan')
            ? $restaurant->plan
            : $restaurant->plan()->first();

        return $plan ? PlanCatalog::normalizeSlug($plan->slug) : null;
    }

    /** @return array<string, mixed>|null */
    public function limitsFor(Restaurant $restaurant): ?array
    {
        $plan = $restaurant->relationLoaded('plan')
            ? $restaurant->plan
            : $restaurant->plan()->first();

        if (! $plan) {
            return null;
        }

        $catalog = PlanCatalog::get($plan->slug);

        if ($catalog === null) {
            // Plan existente pero fuera del catálogo: compatibilidad con la BD.
            return [
                'max_users' => $plan->max_users,
                'max_branches' => null,
                'max_whatsapp_instances' => null,
                'whatsapp_ai_bot' => (bool) $plan->whatsapp_bot_enabled,
                'payment_proof_alerts' => (bool) $plan->whatsapp_bot_enabled,
                'trial_days' => (int) $plan->trial_days,
            ];
        }

        return $catalog;
    }

    public function isLegacyWithoutPlan(Restaurant $restaurant): bool
    {
        return $this->limitsFor($restaurant) === null;
    }

    public function trialEndsAt(Restaurant $restaurant): ?Carbon
    {
        $raw = $restaurant->getAttributes()['trial_ends_at'] ?? null;

        if ($raw !== null && trim((string) $raw) !== '') {
            try {
                return Carbon::parse($raw);
            } catch (\Throwable $e) {
                // Continúa con expires_at.
            }
        }

        if ($this->slugFor($restaurant) !== 'piloto') {
            return null;
        }

        return $restaurant->expires_at ? Carbon::parse($restaurant->expires_at) : null;
    }

    public function trialExpired(Restaurant $restaurant, ?\DateTimeInterface $at = null): bool
    {
        if ($this->slugFor($restaurant) !== 'piloto') {
            return false;
        }

        $ends = $this->trialEndsAt($restaurant);

        if ($ends === null) {
            return false;
        }

        $now = $at === null ? Carbon::now() : Carbon::instance($at);

        return $ends->copy()->endOfDay()
            ->addDays(max(0, (int) $restaurant->grace_days))
            ->lt($now);
    }

    public function whatsappAiEnabled(Restaurant $restaurant): bool
    {
        $limits = $this->limitsFor($restaurant);

        // Restaurantes heredados sin plan mantienen el bot habilitado.
        if ($limits === null) {
            return true;
        }

        $enabled = (bool) ($limits['whatsapp_ai_bot'] ?? false);

        return $enabled && ! $this->trialExpired($restaurant);
    }

    public function paymentProofAlertsEnabled(Restaurant $restaurant): bool
    {
        $limits = $this->limitsFor($restaurant);

        if ($limits === null) {
            return true;
        }

        $enabled = (bool) ($limits['payment_proof_alerts'] ?? false);

        return $enabled && ! $this->trialExpired($restaurant);
    }

    public function maxUsers(Restaurant $restaurant): ?int
    {
        $limits = $this->limitsFor($restaurant);

        if ($limits === null) {
            return null;
        }

        $max = $limits['max_users'] ?? null;

        return $max === null ? null : (int) $max;
    }

    public function maxBranches(Restaurant $restaurant): ?int
    {
        $limits = $this->limitsFor($restaurant);

        if ($limits === null) {
            return null;
        }

        $max = $limits['max_branches'] ?? null;

        return $max === null ? null : (int) $max;
    }

    public function maxWhatsappInstances(Restaurant $restaurant): ?int
    {
        $limits = $this->limitsFor($restaurant);

        if ($limits === null) {
            return null;
        }

        $max = $limits['max_whatsapp_instances'] ?? null;

        return $max === null ? null : (int) $max;
    }

    public function userCount(Restaurant $restaurant): int
    {
        $business = $restaurant->business;

        return $business ? (int) $business->users()->count() : 0;
    }

    public function canAddUser(Restaurant $restaurant): bool
    {
        $max = $this->maxUsers($restaurant);

        return $max === null || $this->userCount($restaurant) < $max;
    }

    /**
     * @return array<int, string>
     */
    public function whatsappInstances(Restaurant $restaurant): array
    {
        $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];
        $names = [];

        foreach (['instance', 'instance_name'] as $key) {
            $value = $config[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $names[] = trim($value);
            }
        }

        $list = $config['instances'] ?? null;

        if (is_array($list)) {
            foreach ($list as $entry) {
                $value = is_array($entry) ? ($entry['instance'] ?? $entry['name'] ?? null) : $entry;

                if (is_string($value) && trim($value) !== '') {
                    $names[] = trim($value);
                }
            }
        }

        return array_values(array_unique($names));
    }

    public function canCreateWhatsappInstance(Restaurant $restaurant, ?string $instanceName = null): bool
    {
        if (! $this->whatsappAiEnabled($restaurant)) {
            return false;
        }

        $limits = $this->limitsFor($restaurant);

        if ($limits === null) {
            return true;
        }

        $max = $this->maxWhatsappInstances($restaurant);

        if ($max === null) {
            return true;
        }

        if ($max <= 0) {
            return false;
        }

        $config = is_array($restaurant->whatsapp_config) ? $restaurant->whatsapp_config : [];
        $tracked = [];

        if (is_array($config['instances'] ?? null)) {
            foreach ($config['instances'] as $entry) {
                $value = is_array($entry) ? ($entry['instance'] ?? $entry['name'] ?? null) : $entry;

                if (is_string($value) && trim($value) !== '') {
                    $tracked[] = trim($value);
                }
            }
        }

        $tracked = array_values(array_unique($tracked));

        if ($tracked !== []) {
            $current = trim((string) ($config['instance'] ?? $config['instance_name'] ?? ''));
            $isSameConfiguredInstance = $instanceName !== null
                && $instanceName === $current
                && in_array($instanceName, $tracked, true);

            return $isSameConfiguredInstance || count($tracked) < $max;
        }

        $configured = [];

        foreach (['instance', 'instance_name'] as $key) {
            $value = $config[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $configured[] = trim($value);
            }
        }

        $configured = array_values(array_unique($configured));

        if ($instanceName !== null && in_array($instanceName, $configured, true)) {
            return true;
        }

        return count($configured) < $max;
    }

    public function branchCount(Business $business): int
    {
        return (int) $business->restaurants()->count();
    }

    public function canAddBranch(Business $business): bool
    {
        $restaurant = $business->restaurant ?? $business->restaurants()->first();

        if (! $restaurant instanceof Restaurant) {
            return true;
        }

        $max = $this->maxBranches($restaurant);

        return $max === null || $this->branchCount($business) < $max;
    }
}
