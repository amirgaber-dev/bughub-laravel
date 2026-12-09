<?php

namespace AmirGaberDev\BugHub\Listeners;

use AmirGaberDev\BugHub\BugHub;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;

/** Records the notifications sent over the push channels (NotificationSent / NotificationFailed). */
class LogNotification
{
    public function handle(NotificationSent|NotificationFailed $event): void
    {
        if (! in_array($event->channel, (array) config('bughub.push_log.channels', ['fcm', 'firebase', 'FirebaseChannel']), true)
            && ! str_contains(strtolower((string) $event->channel), 'fire')
            && ! str_contains(strtolower((string) $event->channel), 'fcm')) {
            return;
        }
        $data = method_exists($event->notification, 'toArray') ? (array) $event->notification->toArray($event->notifiable) : [];
        $type = $data['type'] ?? class_basename($event->notification);
        BugHub::logPush(
            $event->notifiable,
            is_string($type) ? $type : class_basename($event->notification),
            null,
            $event instanceof NotificationFailed ? 'failed' : 'sent',
            null,
            $event instanceof NotificationFailed ? mb_substr(json_encode($event->data ?? []), 0, 190) : null,
        );
    }
}
