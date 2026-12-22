<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $plans = config('mesa_pacifico_plans', []);
        if (! is_array($plans)) {
            return;
        }

        if (isset($plans['plans']) && is_array($plans['plans'])) {
            $plans = $plans['plans'];
        }

        foreach ($plans as $slug => $definition) {
            if (! is_array($definition)) {
                continue;
            }

            $dbSlug = $slug === 'piloto' ? 'pilot' : $slug;
            $exists = DB::table('plans')->where('slug', $dbSlug)->exists();

            if (! $exists) {
                continue;
            }

            $updates = [];

            if (array_key_exists('max_users', $definition)) {
                $updates['max_users'] = $definition['max_users'] === null ? null : (int) $definition['max_users'];
            }

            if (array_key_exists('trial_days', $definition)) {
                $updates['trial_days'] = (int) $definition['trial_days'];
            }

            if (array_key_exists('whatsapp_ai_bot', $definition)) {
                $updates['whatsapp_bot_enabled'] = (bool) $definition['whatsapp_ai_bot'];
            }

            if ($updates !== []) {
                DB::table('plans')->where('slug', $dbSlug)->update($updates);
            }
        }
    }

    public function down(): void
    {
        // Sincronización de datos idempotente; no se revierte.
    }
};
