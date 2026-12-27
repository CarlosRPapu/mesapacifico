<?php
namespace App\Notifications;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;
class NewOrderNotification extends Notification
{
    use Queueable;
    public function __construct(public Order $order){}
    public function via(object $notifiable): array { return [WebPushChannel::class]; }
    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        $table=$this->order->table?->name ?? 'Pedido';
        return (new WebPushMessage)
            ->title('Nuevo pedido · '.$table)
            ->body($this->order->order_number.' · $'.number_format((float)$this->order->total,0,',','.'))
            ->icon('/icons/icon-192.png')
            ->badge('/icons/icon-192.png')
            ->tag('order-new-'.$this->order->id)
            ->renotify(true)
            ->data([
                'url' => route('restaurant.operations.orders'),
                'tag' => 'order-new-'.$this->order->id,
                'event' => 'order.created',
                'order_id' => $this->order->id,
            ]);
    }
}
