<?php

use App\Models\Business;
use App\Services\AI\ComboAiSuggestionService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('app:hello', function () {
    $this->info('Phygital Restaurante listo.');
});

/**
 * Genera combos sugeridos con IA para un restaurante (buscado por nombre o
 * slug) y, con --save, los guarda como BORRADORES (is_active = false) para que
 * el dueño los revise y los apruebe antes de que se muestren en la carta,
 * el catálogo o WhatsApp. No se publican automáticamente.
 *
 * Ejemplo:
 *   php artisan combos:suggest-for "El Pacífico" --save
 */
Artisan::command('combos:suggest-for {name : Nombre o slug del restaurante} {--save : Guarda los combos generados}', function (string $name) {
    $term = trim($name);
    $slug = Str::slug($term);

    $business = Business::query()
        ->with('restaurant')
        ->where(function ($query) use ($term, $slug): void {
            $query->where('slug', $slug)->orWhere('name', 'like', '%'.$term.'%');
        })
        ->get()
        ->first(fn (Business $candidate): bool => $candidate->restaurant !== null);

    if (! $business || ! $business->restaurant) {
        $this->error('No se encontró un restaurante para "'.$term.'".');

        return 1;
    }

    $restaurant = $business->restaurant;
    $this->info('Generando combos para '.$business->name.' (restaurante #'.$restaurant->id.')…');

    $suggestions = app(ComboAiSuggestionService::class);
    $proposals = $suggestions->suggest($restaurant);

    if ($proposals === []) {
        $this->warn('No hay suficientes productos activos y disponibles para armar combos.');

        return 1;
    }

    foreach ($proposals as $index => $proposal) {
        $components = collect($proposal['items'])
            ->map(fn (array $item): string => $item['quantity'].'× '.$item['name'])
            ->implode(' + ');

        $this->line(sprintf(
            '%d) %s — $%s (antes $%s, ahorro $%s ~ %d%%)',
            $index + 1,
            $proposal['name'],
            number_format((float) $proposal['price'], 0, ',', '.'),
            number_format((float) $proposal['normal_total'], 0, ',', '.'),
            number_format((float) $proposal['savings'], 0, ',', '.'),
            (int) $proposal['savings_percent'],
        ));
        $this->line('   '.$components);
    }

    if (! $this->option('save')) {
        $this->comment('Usa --save para guardar estos combos como borradores.');

        return 0;
    }

    $created = 0;

    foreach ($proposals as $proposal) {
        $suggestions->persist($restaurant, $proposal);
        $created++;
    }

    $this->info('Guardados '.$created.' combos como BORRADOR en '.$business->name.'.');
    $this->comment('No se publican todavía. Revísalos y apruébalos en /app/combos para mostrarlos en la carta.');

    return 0;
})->purpose('Genera (y opcionalmente guarda como borrador) combos sugeridos por IA para un restaurante de prueba');

Schedule::command('restaurants:expire')->dailyAt('01:00');
Schedule::command('whatsapp:send-confirmation-reminders')
    ->everyMinute()
    ->withoutOverlapping(5);
