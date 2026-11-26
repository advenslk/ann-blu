<?php

namespace HelzerX\Broadcast\Http\Controllers\Admin;

use Carbon\Carbon;
use HelzerX\Broadcast\Jobs\DispatchAnnouncementJob;
use HelzerX\Broadcast\Models\AdminAuditLog;
use HelzerX\Broadcast\Models\Announcement;
use HelzerX\Broadcast\Models\AnnouncementTarget;
use HelzerX\Broadcast\Services\AuditService;
use HelzerX\Broadcast\Services\PreviewRenderService;
use HelzerX\Broadcast\Services\TargetResolverService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Nest;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

class BroadcastController extends Controller
{
    public function __construct(
        protected TargetResolverService $targetResolver,
        protected PreviewRenderService $previewRenderer,
        protected AuditService $audit
    ) {
    }

    public function index(): View
    {
        $announcements = Announcement::query()
            ->with(['creator'])
            ->withCount([
                'deliveries',
                'deliveries as acked_count' => fn ($q) => $q->whereIn('status', ['acknowledged', 'acknowledged_empty']),
            ])
            ->latest('id')
            ->paginate(20);

        return view('helzerx::admin.index', compact('announcements'));
    }

    public function create(): View
    {
        return view('helzerx::admin.create', [
            'nodes' => Node::query()->orderBy('name')->get(['id', 'name', 'fqdn']),
            'nests' => Nest::query()->orderBy('name')->get(['id', 'name']),
            'eggs' => Egg::query()->orderBy('name')->get(['id', 'nest_id', 'name']),
            'servers' => Server::query()->orderBy('name')->limit(500)->get(['id', 'uuidShort', 'name', 'node_id']),
            'types' => config('helzerx_broadcast.types'),
            'sounds' => config('helzerx_broadcast.sounds'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:64'],
            'subtitle' => ['nullable', 'string', 'max:128'],
            'message' => ['required', 'string', 'max:1000'],
            'type' => ['required', 'in:info,maintenance,node_reboot,emergency,warning,service_update,network_issue'],
            'priority' => ['required', 'in:low,normal,high,urgent'],
            'display_channels' => ['required', 'array', 'min:1'],
            'display_channels.*' => ['in:chat,title,subtitle,action_bar,sound'],
            'sound_key' => ['nullable', 'string', 'max:64'],
            'scheduled_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'repeat_interval_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'repeat_until' => ['nullable', 'date'],
            'targets' => ['required', 'array', 'min:1'],
            'targets.*.target_type' => ['required', 'in:all,node,server,nest,egg'],
            'targets.*.target_id' => ['nullable', 'integer'],
        ]);

        $now = now('UTC');
        $scheduledAt = ! empty($validated['scheduled_at']) ? Carbon::parse($validated['scheduled_at'])->utc() : null;
        $baseTime = $scheduledAt ?? $now;
        $expiresAt = ! empty($validated['expires_at'])
            ? Carbon::parse($validated['expires_at'])->utc()
            : $baseTime->copy()->addSeconds((int) config('helzerx_broadcast.delivery.default_ttl_seconds', 900));

        if ($expiresAt->lte($baseTime)) {
            return back()->withErrors(['expires_at' => 'Expiration time must be after dispatch time.'])->withInput();
        }

        $announcement = DB::transaction(function () use ($validated, $scheduledAt, $expiresAt, $now) {
            $ann = Announcement::create([
                'title' => $this->previewRenderer->sanitizeText((string) ($validated['title'] ?? '')),
                'subtitle' => $this->previewRenderer->sanitizeText((string) ($validated['subtitle'] ?? '')),
                'message' => $this->previewRenderer->sanitizeText($validated['message']),
                'type' => $validated['type'],
                'priority' => $validated['priority'],
                'display_channels' => $validated['display_channels'],
                'sound_key' => $validated['sound_key'] ?? null,
                'status' => ($scheduledAt && $scheduledAt->isFuture()) ? 'scheduled' : 'active',
                'scheduled_at' => $scheduledAt,
                'expires_at' => $expiresAt,
                'repeat_interval_seconds' => (int) ($validated['repeat_interval_seconds'] ?? 0),
                'repeat_until' => ! empty($validated['repeat_until']) ? Carbon::parse($validated['repeat_until'])->utc() : null,
                'next_run_at' => ((int) ($validated['repeat_interval_seconds'] ?? 0) > 0 && (! $scheduledAt || $scheduledAt->lte($now)))
                    ? $now->copy()->addSeconds((int) $validated['repeat_interval_seconds'])
                    : null,
                'created_by' => Auth::id(),
            ]);

            foreach ($validated['targets'] as $target) {
                AnnouncementTarget::create([
                    'announcement_id' => $ann->id,
                    'target_type' => $target['target_type'],
                    'target_id' => $target['target_type'] === 'all' ? null : ($target['target_id'] ?? null),
                ]);
            }

            return $ann;
        });

        $this->audit->log('announcement.create', 'announcement', $announcement->id, [
            'type' => $announcement->type,
            'priority' => $announcement->priority,
            'targets' => $validated['targets'],
        ], $request);

        if (! $scheduledAt || $scheduledAt->lte($now)) {
            $queue = $announcement->priority === 'urgent'
                ? config('helzerx_broadcast.delivery.queue_urgent', 'helzerx-urgent')
                : config('helzerx_broadcast.delivery.queue_default', 'helzerx-broadcast');

            DispatchAnnouncementJob::dispatch($announcement->id, 1)->onQueue($queue);
        }

        return redirect()->route('admin.helzerx.broadcast.show', $announcement)
            ->with('success', 'Announcement queued for delivery.');
    }

    public function show(Announcement $announcement): View
    {
        $announcement->load(['targets', 'creator', 'deliveries.server.node']);
        $preview = $this->previewRenderer->fromAnnouncement($announcement);
        return view('helzerx::admin.show', compact('announcement', 'preview'));
    }

    public function cancel(Request $request, Announcement $announcement): RedirectResponse
    {
        $announcement->update([
            'status' => 'cancelled',
            'next_run_at' => null,
        ]);

        $this->audit->log('announcement.cancel', 'announcement', $announcement->id, [], $request);

        return back()->with('success', 'Announcement cancelled.');
    }

    public function previewTargets(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'targets' => ['required', 'array', 'min:1'],
            'targets.*.target_type' => ['required', 'in:all,node,server,nest,egg'],
            'targets.*.target_id' => ['nullable', 'integer'],
        ]);

        $servers = $this->targetResolver->resolveServers($validated['targets']);

        return response()->json([
            'total_servers' => $servers->count(),
            'nodes' => $servers->groupBy('node_id')->map(fn ($group) => [
                'node_name' => $group->first()->node?->name ?? 'Unknown',
                'count' => $group->count(),
            ])->values(),
        ]);
    }

    public function previewRender(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string'],
            'title' => ['nullable', 'string', 'max:64'],
            'subtitle' => ['nullable', 'string', 'max:128'],
            'message' => ['required', 'string', 'max:1000'],
            'display_channels' => ['required', 'array'],
            'sound_key' => ['nullable', 'string'],
        ]);

        return response()->json($this->previewRenderer->buildBrandedPayload($validated));
    }

    public function auditLogs(): View
    {
        $logs = AdminAuditLog::query()->with('actor')->latest('id')->paginate(40);
        return view('helzerx::admin.audit', compact('logs'));
    }
}
