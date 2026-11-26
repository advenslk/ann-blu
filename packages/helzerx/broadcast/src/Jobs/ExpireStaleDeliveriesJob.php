<?php

namespace HelzerX\Broadcast\Jobs;

use HelzerX\Broadcast\Models\Announcement;
use HelzerX\Broadcast\Models\AnnouncementDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ExpireStaleDeliveriesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        $now = now('UTC');

        AnnouncementDelivery::query()
            ->whereIn('status', ['pending', 'dispatched'])
            ->where('expires_at', '<=', $now)
            ->update([
                'status' => 'expired',
                'updated_at' => $now,
            ]);

        Announcement::query()
            ->where('status', 'active')
            ->where('repeat_interval_seconds', 0)
            ->where('expires_at', '<=', $now)
            ->update([
                'status' => 'completed',
                'updated_at' => $now,
            ]);
    }
}
