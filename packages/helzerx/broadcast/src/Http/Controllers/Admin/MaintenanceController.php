<?php

namespace HelzerX\Broadcast\Http\Controllers\Admin;

use Carbon\Carbon;
use HelzerX\Broadcast\Models\MaintenanceSchedule;
use HelzerX\Broadcast\Services\AuditService;
use HelzerX\Broadcast\Services\MaintenanceOrchestratorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

class MaintenanceController extends Controller
{
    public function __construct(
        protected MaintenanceOrchestratorService $orchestrator,
        protected AuditService $audit
    ) {
    }

    public function index(): View
    {
        $schedules = MaintenanceSchedule::query()
            ->with(['node', 'creator', 'executions'])
            ->latest('id')
            ->paginate(20);

        $nodes = Node::query()->orderBy('name')->get(['id', 'uuid', 'name', 'fqdn', 'maintenance_mode']);
        $servers = Server::query()->orderBy('name')->limit(500)->get(['id', 'uuidShort', 'name', 'node_id']);

        return view('helzerx::admin.maintenance', compact('schedules', 'nodes', 'servers'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:128'],
            'reason' => ['required', 'string', 'max:500'],
            'scope' => ['required', 'in:node,server'],
            'target_node_id' => ['required_if:scope,node', 'nullable', 'integer', 'exists:nodes,id'],
            'node_confirmation' => ['required_if:scope,node', 'nullable', 'string'],
            'target_server_ids' => ['required_if:scope,server', 'array'],
            'target_server_ids.*' => ['integer', 'exists:servers,id'],
            'action_type' => ['required', 'in:node_reboot,server_restart,server_stop'],
            'execute_at' => ['required', 'date', 'after:now'],
            'countdown_steps' => ['required', 'array', 'min:1'],
            'countdown_steps.*' => ['integer', 'min:5', 'max:3600'],
            'drain_timeout_seconds' => ['sometimes', 'integer', 'min:15', 'max:300'],
            'auto_clear_node_maintenance' => ['sometimes', 'boolean'],
        ]);

        if ($validated['scope'] === 'server' && $validated['action_type'] === 'node_reboot') {
            return back()->withErrors(['action_type' => 'Node reboot cannot be used with server-only scope.'])->withInput();
        }

        $node = null;
        if ($validated['scope'] === 'node') {
            $node = Node::findOrFail($validated['target_node_id']);
            $expectedConfirm = "REBOOT {$node->name}";
            if ($validated['action_type'] === 'node_reboot' && strtoupper((string) $validated['node_confirmation']) !== strtoupper($expectedConfirm)) {
                return back()->withErrors(['node_confirmation' => "Confirmation must exactly match: {$expectedConfirm}"])->withInput();
            }
        }

        $executeAtUtc = Carbon::parse($validated['execute_at'])->utc();

        $schedule = DB::transaction(function () use ($validated, $node, $executeAtUtc) {
            $sched = MaintenanceSchedule::create([
                'title' => $validated['title'],
                'reason' => $validated['reason'],
                'scope' => $validated['scope'],
                'target_node_id' => $node?->id,
                'target_node_uuid_snapshot' => $node?->uuid,
                'action_type' => $validated['action_type'],
                'countdown_steps' => collect($validated['countdown_steps'])->unique()->sortDesc()->values()->all(),
                'execute_at' => $executeAtUtc,
                'drain_timeout_seconds' => $validated['drain_timeout_seconds'] ?? 90,
                'auto_clear_node_maintenance' => (bool) ($validated['auto_clear_node_maintenance'] ?? false),
                'created_by' => Auth::id(),
            ]);

            if ($validated['scope'] === 'server' && ! empty($validated['target_server_ids'])) {
                $sched->targetServers()->sync($validated['target_server_ids']);
            }

            return $sched;
        });

        $this->audit->log('maintenance.schedule_created', 'maintenance', $schedule->id, [
            'scope' => $schedule->scope,
            'action_type' => $schedule->action_type,
            'node_id' => $schedule->target_node_id,
            'execute_at_utc' => $executeAtUtc->toIso8601String(),
        ], $request);

        return back()->with('success', 'Maintenance schedule created in UTC.');
    }

    public function cancel(Request $request, MaintenanceSchedule $schedule): RedirectResponse
    {
        $cancelled = $this->orchestrator->cancel($schedule, (int) Auth::id(), true);
        if (! $cancelled) {
            return back()->withErrors(['maintenance' => 'Cannot cancel maintenance once server draining or reboot has begun.']);
        }

        $this->audit->log('maintenance.cancelled', 'maintenance', $schedule->id, [], $request);
        return back()->with('success', 'Maintenance cancelled and players notified.');
    }

    public function reschedule(Request $request, MaintenanceSchedule $schedule): RedirectResponse
    {
        if (! $schedule->canBeCancelledSafely()) {
            return back()->withErrors(['maintenance' => 'Cannot reschedule once draining or rebooting has started.']);
        }

        $validated = $request->validate([
            'execute_at' => ['required', 'date', 'after:now'],
        ]);

        $newUtc = Carbon::parse($validated['execute_at'])->utc();
        $oldUtc = $schedule->execute_at->toIso8601String();

        $schedule->update([
            'execute_at' => $newUtc,
            'schedule_version' => $schedule->schedule_version + 1,
            'status' => 'scheduled',
        ]);

        $this->audit->log('maintenance.rescheduled', 'maintenance', $schedule->id, [
            'old_execute_at' => $oldUtc,
            'new_execute_at' => $newUtc->toIso8601String(),
            'schedule_version' => $schedule->schedule_version,
        ], $request);

        return back()->with('success', 'Maintenance rescheduled cleanly.');
    }

    public function emergencyAbort(Request $request, MaintenanceSchedule $schedule): RedirectResponse
    {
        if ($schedule->reboot_dispatched_at !== null) {
            return back()->withErrors(['maintenance' => 'OS reboot signal was already sent to Node Agent.']);
        }

        $schedule->update([
            'status' => 'cancelled',
            'cancelled_by' => Auth::id(),
            'cancelled_at' => now('UTC'),
        ]);

        $this->audit->log('maintenance.emergency_abort', 'maintenance', $schedule->id, [], $request);
        return back()->with('success', 'Maintenance emergency-aborted prior to OS reboot trigger.');
    }
}
