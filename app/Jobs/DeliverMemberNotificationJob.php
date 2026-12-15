<?php

namespace App\Jobs;

use App\Services\MemberNotificationOutbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DeliverMemberNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(
        public int $notificationId,
        string $queue = 'notifications',
    ) {
        $this->onQueue($queue);
    }

    public function handle(MemberNotificationOutbox $outbox): void
    {
        $outbox->deliver($this->notificationId);
    }
}
