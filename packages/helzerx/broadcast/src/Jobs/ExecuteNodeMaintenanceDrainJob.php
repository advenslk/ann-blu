<?php

namespace HelzerX\Broadcast\Jobs;

use HelzerX\Broadcast\Models\MaintenanceSchedule;
use HelzerX\Broadcast\Services\MaintenanceOrchestratorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ExecuteNodeMaintenanceDrainJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $scheduleId)
    {
    }

    public function handle(MaintenanceOrchestratorService $orchestrator): void
    {
        $schedule = MaintenanceSchedule::find($this->scheduleId);
        if (! $schedule || $schedule->status !== 'draining') {
            return;
        }

        $orchestrator->executeDrainAndAction($schedule);
    }
}
