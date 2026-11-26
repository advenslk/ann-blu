<?php

namespace HelzerX\Broadcast\Jobs;

use HelzerX\Broadcast\Models\Announcement;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessRepeatingAnnouncementsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        $now = now('UTC');

        // Dispatch due scheduled one-shot or initial announcements
        $dueScheduled = Announcement::query()
            ->where('status', 'scheduled')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', $now)
            ->get();

        foreach ($dueScheduled as $ann) {
            if ($ann->repeat_interval_seconds > 0) {
                $ann->update([
                    'status' => 'active',
                    'next_run_at' => $now->copy()->addSeconds($ann->repeat_interval_seconds),
                ]);
            }
            DispatchAnnouncementJob::dispatch($ann->id, $ann->occurrence_count + 1)
                ->onQueue(config('helzerx_broadcast.delivery.queue_default', 'helzerx-broadcast'));
        }

        // Dispatch due repeating occurrences
        $dueRepeat = Announcement::query()
            ->where('status', 'active')
            ->where('repeat_interval_seconds', '>', 0)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', $now)
            ->get();

        foreach ($dueRepeat as $ann) {
            if ($ann->repeat_until && $ann->repeat_until->isPast()) {
                $ann->update(['status' => 'completed', 'next_run_at' => null]);
                continue;
            }

            $ann->update([
                'next_run_at' => $now->copy()->addSeconds($ann->repeat_interval_seconds),
            ]);

            DispatchAnnouncementJob::dispatch($ann->id, $ann->occurrence_count + 1)
                ->onQueue(config('helzerx_broadcast.delivery.queue_default', 'helzerx-broadcast'));
        }
    }
}
