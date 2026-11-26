<?php

namespace HelzerX\Broadcast\Console\Commands;

use HelzerX\Broadcast\Services\MaintenanceOrchestratorService;
use Illuminate\Console\Command;

class MaintenanceTickCommand extends Command
{
    protected $signature = 'helzerx:maintenance-tick';

    protected $description = 'Evaluate HelzerX maintenance schedules, dispatch countdowns, and trigger scheduled drains/reboots';

    public function handle(MaintenanceOrchestratorService $orchestrator): int
    {
        $orchestrator->tick();
        return self::SUCCESS;
    }
}
