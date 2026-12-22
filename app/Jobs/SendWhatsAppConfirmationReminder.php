<?php

namespace App\Jobs;

use App\Models\WhatsAppConfirmationReminder;
use App\Services\AI\WhatsAppConfirmationReminderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendWhatsAppConfirmationReminder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $reminderId) {}

    public function handle(WhatsAppConfirmationReminderService $reminders): void
    {
        $reminder = WhatsAppConfirmationReminder::query()->find($this->reminderId);

        if (! $reminder instanceof WhatsAppConfirmationReminder || $reminder->status !== 'pending') {
            return;
        }

        if ($reminder->remind_at !== null && $reminder->remind_at->isFuture()) {
            // En la cola sync el job corre al instante; el scheduler será quien
            // lo envíe cuando se cumpla el minuto. Con un worker real se
            // reprograma para la hora exacta.
            if (config('queue.default') !== 'sync') {
                static::dispatch((int) $reminder->id)->delay($reminder->remind_at);
            }

            return;
        }

        $reminders->processReminder((int) $reminder->id);
    }
}
