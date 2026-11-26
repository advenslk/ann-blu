<?php

namespace HelzerX\Broadcast\Services;

use HelzerX\Broadcast\Jobs\DispatchAnnouncementJob;
use HelzerX\Broadcast\Jobs\ExecuteNodeMaintenanceDrainJob;
use HelzerX\Broadcast\Models\Announcement;
use HelzerX\Broadcast\Models\AnnouncementTarget;
use HelzerX\Broadcast\Models\MaintenanceExecution;
use HelzerX\Broadcast\Models\MaintenanceSchedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Repositories\Daemon\DaemonCommandRepository;
use Pterodactyl\Repositories\Daemon\DaemonPowerRepository;

class MaintenanceOrchestratorService
{
    public function __construct(
        protected AuditService $audit,
        protected DaemonPowerRepository $powerRepository,
        protected DaemonCommandRepository $commandRepository
    ) {
    }

    public function tick(): void
    {
        $now = now('UTC');

        $schedules = MaintenanceSchedule::query()
            ->whereIn('status', ['scheduled', 'countdown_active'])
            ->orderBy('execute_at')
            ->get();

        foreach ($schedules as $schedule) {
            $secondsRemaining = $now->diffInSeconds($schedule->execute_at, false);

            // Process countdown announcement offsets (e.g., 600, 300, 60, 30, 10)
            $steps = collect($schedule->countdown_steps ?? [])->sortDesc()->values();
            foreach ($steps as $offsetSeconds) {
                if ($secondsRemaining <= (int) $offsetSeconds && $secondsRemaining > -30) {
                    $this->dispatchCountdownStep($schedule, (int) $offsetSeconds);
                }
            }

            if ($secondsRemaining <= 0) {
                $this->triggerExecutionPhase($schedule);
            }
        }
    }

    protected function dispatchCountdownStep(MaintenanceSchedule $schedule, int $offsetSeconds): void
    {
        $inserted = DB::table('hx_maintenance_executions')->insertOrIgnore([
            'maintenance_schedule_id' => $schedule->id,
            'schedule_version' => $schedule->schedule_version,
            'step_type' => 'announcement',
            'step_offset_seconds' => $offsetSeconds,
            'status' => 'running',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        if ($inserted === 0) {
            return; // Idempotency guard: already processed
        }

        if ($schedule->status === 'scheduled') {
            $schedule->update(['status' => 'countdown_active']);
        }

        $humanOffset = $this->formatHumanCountdown($offsetSeconds);
        $isUrgent = $offsetSeconds <= 60;
        $type = $schedule->action_type === 'node_reboot'
            ? ($offsetSeconds <= 10 ? 'emergency' : 'node_reboot')
            : ($isUrgent ? 'warning' : 'maintenance');

        $announcement = DB::transaction(function () use ($schedule, $offsetSeconds, $humanOffset, $type, $isUrgent) {
            $ann = Announcement::create([
                'title' => config('helzerx_broadcast.branding.title_default', 'HELZERX HOSTING'),
                'subtitle' => "{$schedule->title} in {$humanOffset}!",
                'message' => "Your server will undergo {$schedule->action_type} in {$humanOffset}. Reason: {$schedule->reason}",
                'type' => $type,
                'priority' => $isUrgent ? 'urgent' : 'high',
                'display_channels' => $isUrgent ? ['chat', 'title', 'subtitle', 'action_bar', 'sound'] : ['chat', 'title', 'subtitle', 'sound'],
                'sound_key' => $offsetSeconds <= 10 ? 'anvil_land' : 'note_pling',
                'status' => 'active',
                'scheduled_at' => now('UTC'),
                'expires_at' => now('UTC')->addSeconds(max(20, min(300, $offsetSeconds))),
                'maintenance_schedule_id' => $schedule->id,
                'created_by' => $schedule->created_by,
            ]);

            if ($schedule->scope === 'node' && $schedule->target_node_id) {
                AnnouncementTarget::create([
                    'announcement_id' => $ann->id,
                    'target_type' => 'node',
                    'target_id' => $schedule->target_node_id,
                ]);
            } else {
                foreach ($schedule->targetServers as $srv) {
                    AnnouncementTarget::create([
                        'announcement_id' => $ann->id,
                        'target_type' => 'server',
                        'target_id' => $srv->id,
                    ]);
                }
            }

            return $ann;
        });

        MaintenanceExecution::query()
            ->where('maintenance_schedule_id', $schedule->id)
            ->where('schedule_version', $schedule->schedule_version)
            ->where('step_type', 'announcement')
            ->where('step_offset_seconds', $offsetSeconds)
            ->update([
                'announcement_id' => $announcement->id,
                'status' => 'completed',
                'executed_at' => now('UTC'),
            ]);

        DispatchAnnouncementJob::dispatch($announcement->id, 1)
            ->onQueue(config('helzerx_broadcast.delivery.queue_urgent', 'helzerx-urgent'));
    }

    protected function triggerExecutionPhase(MaintenanceSchedule $schedule): void
    {
        $lockKey = config('helzerx_broadcast.delivery.redis_prefix', 'hx:') . "maint:exec:{$schedule->id}";
        $locked = Redis::set($lockKey, (string) Str::uuid(), 'EX', 600, 'NX');
        if (! $locked) {
            return;
        }

        $affected = MaintenanceSchedule::query()
            ->where('id', $schedule->id)
            ->whereIn('status', ['scheduled', 'countdown_active'])
            ->update(['status' => 'draining']);

        if ($affected === 0) {
            return;
        }

        ExecuteNodeMaintenanceDrainJob::dispatch($schedule->id)
            ->onQueue(config('helzerx_broadcast.delivery.queue_urgent', 'helzerx-urgent'));
    }

    public function executeDrainAndAction(MaintenanceSchedule $schedule): void
    {
        if ($schedule->scope === 'node') {
            $node = Node::findOrFail($schedule->target_node_id);
            if ($node->uuid !== $schedule->target_node_uuid_snapshot) {
                $schedule->update(['status' => 'failed']);
                throw new \RuntimeException('Node UUID snapshot mismatch; aborting reboot for safety.');
            }

            $node->forceFill(['maintenance_mode' => true])->save();
            $servers = Server::query()->where('node_id', $node->id)->get();
        } else {
            $servers = $schedule->targetServers()->get();
        }

        $powerAction = $schedule->action_type === 'server_restart' ? 'restart' : 'stop';

        foreach ($servers as $server) {
            try {
                // Attempt save-all for Minecraft/sandbox consoles before stopping
                try {
                    $this->commandRepository->setServer($server)->send('save-all');
                } catch (\Throwable) {
                    // Server may already be offline or non-save-all game
                }

                $this->powerRepository->setServer($server)->send($powerAction);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if ($schedule->action_type === 'node_reboot') {
            $graceWait = min(180, max(10, (int) $schedule->drain_timeout_seconds));
            sleep($graceWait);

            // Re-verify schedule was not emergency-aborted while draining
            $fresh = $schedule->fresh();
            if (! $fresh || $fresh->status !== 'draining' || $fresh->reboot_dispatched_at !== null) {
                return;
            }

            $this->dispatchSecureNodeReboot($fresh, $node);
        } else {
            $schedule->update([
                'status' => 'completed',
                'completed_at' => now('UTC'),
            ]);
        }
    }

    protected function dispatchSecureNodeReboot(MaintenanceSchedule $schedule, Node $node): void
    {
        $updated = MaintenanceSchedule::query()
            ->where('id', $schedule->id)
            ->where('status', 'draining')
            ->whereNull('reboot_dispatched_at')
            ->update([
                'status' => 'rebooting',
                'reboot_dispatched_at' => now('UTC'),
            ]);

        if ($updated === 0) {
            return; // Duplicate reboot prevented
        }

        $scheme = config('helzerx_broadcast.maintenance.node_agent_scheme', 'https');
        $port = config('helzerx_broadcast.maintenance.node_agent_port', 8449);
        $secret = (string) config('helzerx_broadcast.maintenance.node_agent_shared_secret', '');

        $payload = json_encode([
            'execution_id' => "{$schedule->uuid}:v{$schedule->schedule_version}",
            'node_uuid' => $node->uuid,
            'reason' => $schedule->reason,
            'timestamp' => time(),
        ], JSON_THROW_ON_ERROR);

        $timestamp = (string) time();
        $signature = hash_hmac('sha256', "{$timestamp}\n{$payload}", $secret);

        $response = Http::withHeaders([
            'X-HX-Agent-Timestamp' => $timestamp,
            'X-HX-Agent-Signature' => $signature,
            'Content-Type' => 'application/json',
        ])->timeout(10)->post("{$scheme}://{$node->fqdn}:{$port}/v1/reboot", json_decode($payload, true));

        if (! $response->successful()) {
            $schedule->update(['status' => 'failed']);
            throw new \RuntimeException('Node Reboot Agent rejected reboot request: ' . $response->body());
        }

        $this->audit->log('maintenance.node_reboot_dispatched', 'node', $node->id, [
            'maintenance_id' => $schedule->id,
            'node_uuid' => $node->uuid,
        ], null, $schedule->created_by);
    }

    public function cancel(MaintenanceSchedule $schedule, int $adminUserId, bool $notifyPlayers = true): bool
    {
        if (! $schedule->canBeCancelledSafely()) {
            return false;
        }

        $updated = MaintenanceSchedule::query()
            ->where('id', $schedule->id)
            ->whereIn('status', ['scheduled', 'countdown_active'])
            ->update([
                'status' => 'cancelled',
                'cancelled_by' => $adminUserId,
                'cancelled_at' => now('UTC'),
            ]);

        if ($updated === 0) {
            return false;
        }

        if ($notifyPlayers && $schedule->status === 'countdown_active') {
            $ann = Announcement::create([
                'title' => config('helzerx_broadcast.branding.title_default', 'HELZERX HOSTING'),
                'subtitle' => 'Scheduled maintenance cancelled',
                'message' => "The scheduled maintenance ({$schedule->title}) has been cancelled. Your server will remain online.",
                'type' => 'info',
                'priority' => 'normal',
                'display_channels' => ['chat', 'title', 'subtitle'],
                'sound_key' => 'orb_pickup',
                'status' => 'active',
                'scheduled_at' => now('UTC'),
                'expires_at' => now('UTC')->addMinutes(5),
                'maintenance_schedule_id' => $schedule->id,
                'created_by' => $adminUserId,
            ]);

            if ($schedule->scope === 'node' && $schedule->target_node_id) {
                AnnouncementTarget::create([
                    'announcement_id' => $ann->id,
                    'target_type' => 'node',
                    'target_id' => $schedule->target_node_id,
                ]);
            }

            DispatchAnnouncementJob::dispatch($ann->id, 1);
        }

        return true;
    }

    protected function formatHumanCountdown(int $seconds): string
    {
        if ($seconds >= 60 && $seconds % 60 === 0) {
            $m = intdiv($seconds, 60);
            return $m === 1 ? '1 minute' : "{$m} minutes";
        }
        return $seconds === 1 ? '1 second' : "{$seconds} seconds";
    }
}
