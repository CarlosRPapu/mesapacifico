<?php

namespace App\Services\WhatsApp\Incoming;

use App\Models\Restaurant;
use App\Services\WhatsAppNotificationService;

class RestaurantResolver
{
    private const INSTANCE_KEYS = [
        'instance_name',
        'instanceName',
        'instance',
        'session_name',
        'session',
        'sender_instance',
        'instance_id',
    ];

    public function __construct(private WhatsAppNotificationService $whatsapp)
    {
    }

    public function resolveById(string $restaurant): Restaurant
    {
        return Restaurant::query()->findOrFail($restaurant);
    }

    public function resolveByInstance(string $provider, string $instance): Restaurant
    {
        $restaurant = $this->findByInstance($provider, $instance);

        if (! $restaurant instanceof Restaurant) {
            abort(404);
        }

        return $restaurant;
    }

    public function findByInstance(string $provider, string $instance): ?Restaurant
    {
        $instance = trim($instance);

        if ($instance === '') {
            return null;
        }

        $provider = strtolower(trim($provider));
        $matches = [];

        foreach (Restaurant::query()->get() as $restaurant) {
            if (! $this->providerMatches($provider, $restaurant)) {
                continue;
            }

            foreach ($this->configuredInstances($restaurant) as $configured) {
                if (hash_equals($configured, $instance)) {
                    $matches[$restaurant->getKey()] = $restaurant;

                    break;
                }
            }
        }

        return count($matches) === 1 ? reset($matches) : null;
    }

    private function providerMatches(string $provider, Restaurant $restaurant): bool
    {
        try {
            $restaurantProvider = strtolower(trim($this->whatsapp->restaurantProvider($restaurant)));
        } catch (\Throwable $e) {
            $restaurantProvider = strtolower(trim((string) $restaurant->getAttribute('whatsapp_provider')));
        }

        if ($provider === $restaurantProvider) {
            return true;
        }

        $aliases = ['evolution', 'evolution_api', 'evolution-api', 'evolutionapi', 'baileys'];

        return in_array($provider, $aliases, true) && in_array($restaurantProvider, $aliases, true);
    }

    /**
     * @return array<int, string>
     */
    private function configuredInstances(Restaurant $restaurant): array
    {
        try {
            $config = $this->whatsapp->restaurantConfig($restaurant);
        } catch (\Throwable $e) {
            $config = [];
        }

        $scopes = [$config];

        foreach (['evolution', 'whatsapp', 'provider', 'default'] as $nested) {
            if (isset($config[$nested]) && is_array($config[$nested])) {
                $scopes[] = $config[$nested];
            }
        }

        $primary = [];
        $fallback = [];

        foreach ($scopes as $scope) {
            foreach (self::INSTANCE_KEYS as $key) {
                if (! isset($scope[$key]) || ! is_scalar($scope[$key]) || trim((string) $scope[$key]) === '') {
                    continue;
                }

                $value = trim((string) $scope[$key]);

                if (in_array($key, ['instance_name', 'instanceName'], true)) {
                    if (! in_array($value, $primary, true)) {
                        $primary[] = $value;
                    }
                } elseif (! in_array($value, $fallback, true)) {
                    $fallback[] = $value;
                }
            }
        }

        return $primary !== [] ? $primary : $fallback;
    }
}
