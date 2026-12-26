<?php

namespace App\Notifications;

use App\Notifications\Channels\WebPushChannel;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Peristiwa operasional untuk staf, tampil di lonceng dashboard dan, bila staf mengaktifkannya, sebagai Web Push (D-202).
 * `kind` menentukan halaman tujuan di frontend; `label` mengisi pencarian di halaman itu.
 */
class StaffEvent extends Notification
{
    /** @param  'order'|'cancellation'|'refund'|'complaint'|'chat'|'refund_return'|'stock'|'security'|'draft'|'studio'|'customer_block'|'access'|'audit'|'approval'|'privacy'|'akc'|'akc_research'  $kind */
    public function __construct(
        private readonly string $event,
        private readonly string $kind,
        private readonly string $label,
        private readonly string $title,
        private readonly string $excerpt = '',
    ) {}

    public function event(): string
    {
        return $this->event;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database', WebPushChannel::class];
    }

    /** @return array<string, string> */
    public function toArray(object $notifiable): array
    {
        return ['event' => $this->event, 'kind' => $this->kind, 'label' => $this->label, 'title' => $this->title, 'excerpt' => Str::limit($this->excerpt, 120)];
    }
}
