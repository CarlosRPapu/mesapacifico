<?php

namespace App\Services;

use App\Models\PushSubscription;
use Illuminate\Support\Facades\Event;
use Minishlink\WebPush\MessageSentReport;
use NotificationChannels\WebPush\Events\NotificationFailed;
use NotificationChannels\WebPush\Events\NotificationSent;
use NotificationChannels\WebPush\PushSubscription as BasePushSubscription;

class PushDeliveryRecorder
{
    /** @var array<int, array<string, mixed>> */
    private array $entries = [];

    private bool $recording = false;

    public function register(): void
    {
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            $this->handle($event->report, $event->subscription, true);
        });

        Event::listen(NotificationFailed::class, function (NotificationFailed $event): void {
            $this->handle($event->report, $event->subscription, false);
        });
    }

    public function begin(): void
    {
        $this->entries = [];
        $this->recording = true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function finish(): array
    {
        $entries = $this->entries;
        $this->entries = [];
        $this->recording = false;

        return $entries;
    }

    private function handle(MessageSentReport $report, BasePushSubscription $subscription, bool $success): void
    {
        $expired = ! $success && $report->isSubscriptionExpired();
        $reason = $success ? null : $this->friendlyReason($report, $expired);

        if (! $expired) {
            $stored = PushSubscription::query()->find($subscription->getKey());

            if ($stored instanceof PushSubscription) {
                if ($success) {
                    $stored->forceFill([
                        'last_success_at' => now(),
                        'last_error' => null,
                    ])->save();
                } else {
                    $stored->forceFill([
                        'last_failure_at' => now(),
                        'last_error' => $reason,
                    ])->save();
                }
            }
        }

        if (! $this->recording) {
            return;
        }

        $this->entries[] = [
            'subscription_id' => $subscription->getKey(),
            'success' => $success,
            'expired' => $expired,
            'reason' => $reason,
        ];
    }

    private function friendlyReason(MessageSentReport $report, bool $expired): string
    {
        if ($expired) {
            return 'La suscripción expiró. Vuelve a activar los avisos en este dispositivo.';
        }

        $status = $report->getResponse()?->getStatusCode();

        if (in_array($status, [401, 403], true)) {
            return 'El servicio push rechazó la suscripción.';
        }

        return 'No se pudo entregar la notificación push.';
    }
}
