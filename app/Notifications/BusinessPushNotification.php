<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

class BusinessPushNotification extends Notification
{
    public function __construct(
        public string $title,
        public string $body,
        public string $url,
        public string $tag,
        public array $data = [],
    ) {}

    public function via(object $notifiable): array
    {
        return [WebPushChannel::class];
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title($this->title)
            ->body($this->body)
            ->icon('/icons/icon-192.png')
            ->badge('/icons/icon-192.png')
            ->tag($this->tag)
            ->renotify(true)
            ->data(array_merge([
                'url' => $this->url,
                'tag' => $this->tag,
            ], $this->data));
    }
}
