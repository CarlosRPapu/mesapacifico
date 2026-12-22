<?php

namespace App\Console\Commands;

use App\Models\WhatsAppConfirmationReminder;
use App\Services\AI\WhatsAppConfirmationReminderService;
use Illuminate\Console\Command;

class SendWhatsAppConfirmationReminders extends Command
{
    protected $signature = 'whatsapp:send-confirmation-reminders
        {--limit=50 : Máximo de recordatorios a procesar}
        {--reminder= : ID de un recordatorio concreto}
        {--wait : Espera hasta remind_at antes de procesar el recordatorio indicado}';

    protected $description = 'Envía un recordatorio a los clientes cuyo resumen de pedido por WhatsApp sigue sin confirmar.';

    public function handle(WhatsAppConfirmationReminderService $reminders): int
    {
        $reminderId = (int) $this->option('reminder');

        if ($reminderId > 0) {
            $reminder = WhatsAppConfirmationReminder::query()->find($reminderId);

            if (! $reminder instanceof WhatsAppConfirmationReminder) {
                $this->warn('Recordatorio no encontrado: '.$reminderId);

                return self::SUCCESS;
            }

            if ($this->option('wait')) {
                $this->waitForReminder($reminder);
            }

            $outcome = $reminders->processReminder($reminderId);
            $this->info(sprintf('Recordatorio %d: %s.', $reminderId, $outcome ?? 'sin cambios'));

            return self::SUCCESS;
        }

        $result = $reminders->processDue(max(1, (int) $this->option('limit')));

        $this->info(sprintf(
            'Recordatorios procesados: %d (enviados: %d, cancelados: %d, fallidos: %d).',
            $result['processed'],
            $result['sent'],
            $result['cancelled'],
            $result['failed'],
        ));

        return self::SUCCESS;
    }

    private function waitForReminder(WhatsAppConfirmationReminder $reminder): void
    {
        $targetMs = $reminder->remind_at?->getTimestampMs();

        if ($targetMs === null) {
            return;
        }

        $targetMs = min($targetMs, now()->addSeconds(120)->getTimestampMs());

        while (($remainingMs = $targetMs - now()->getTimestampMs()) > 0) {
            usleep((int) min($remainingMs, 1000) * 1000);
        }
    }
}
