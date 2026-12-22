<?php

namespace App\Console\Commands;

use App\Services\AI\WhatsAppConfirmationReminderService;
use Illuminate\Console\Command;

class SendWhatsAppConfirmationReminders extends Command
{
    protected $signature = 'whatsapp:send-confirmation-reminders {--limit=50 : Máximo de recordatorios a procesar}';

    protected $description = 'Envía un recordatorio a los clientes cuyo resumen de pedido por WhatsApp sigue sin confirmar.';

    public function handle(WhatsAppConfirmationReminderService $reminders): int
    {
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
}
