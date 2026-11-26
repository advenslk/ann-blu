<?php

namespace HelzerX\Broadcast\Jobs;

use HelzerX\Broadcast\Models\Announcement;
use HelzerX\Broadcast\Services\DeliveryOutboxService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DispatchAnnouncementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [5, 15, 45];

    public function __construct(
        public readonly int $announcementId,
        public readonly int $occurrenceIndex = 1
    ) {
    }

    public function handle(DeliveryOutboxService $outbox): void
    {
        $announcement = Announcement::with('targets')->find($this->announcementId);
        if (! $announcement || $announcement->status === 'cancelled') {
            return;
        }

        if ($announcement->expires_at->isPast()) {
            $announcement->update(['status' => 'completed']);
            return;
        }

        $announcement->update(['status' => 'active']);
        $outbox->enqueueAnnouncement($announcement, $this->occurrenceIndex);
    }
}
