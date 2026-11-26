<?php

namespace HelzerX\Broadcast\Services;

use HelzerX\Broadcast\Adapters\AdapterRegistry;
use HelzerX\Broadcast\Models\Announcement;
use HelzerX\Broadcast\Models\AnnouncementDelivery;
use HelzerX\Broadcast\Models\ServerIntegration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

class DeliveryOutboxService
{
    public function __construct(
        protected TargetResolverService $targetResolver,
        protected PreviewRenderService $previewRenderer,
        protected AdapterRegistry $adapters
    ) {
    }

    public function enqueueAnnouncement(Announcement $announcement, int $occurrenceIndex = 1): int
    {
        $targets = $announcement->targets->map(fn ($t) => [
            'target_type' => $t->target_type,
            'target_id' => $t->target_id,
        ])->all();

        $servers = $this->targetResolver->resolveServers($targets);
        if ($servers->isEmpty()) {
            return 0;
        }

        $integrations = ServerIntegration::query()
            ->whereIn('server_id', $servers->pluck('id'))
            ->get()
            ->keyBy('server_id');

        $payloadBase = $this->previewRenderer->fromAnnouncement($announcement);
        $prefix = config('helzerx_broadcast.delivery.redis_prefix', 'hx:');
        $created = 0;

        foreach ($servers as $server) {
            $integration = $integrations->get($server->id);
            if ($integration && ! $integration->is_enabled) {
                continue;
            }

            $adapterType = $integration?->adapter_type ?? 'minecraft_plugin';
            $deliveryUuid = (string) Str::uuid();

            $inserted = DB::table('hx_announcement_deliveries')->insertOrIgnore([
                'delivery_uuid' => $deliveryUuid,
                'announcement_id' => $announcement->id,
                'occurrence_index' => $occurrenceIndex,
                'server_id' => $server->id,
                'adapter_type' => $adapterType,
                'status' => 'pending',
                'attempt_count' => 0,
                'expires_at' => $announcement->expires_at,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

            if ($inserted === 0) {
                continue;
            }

            $created++;
            $delivery = AnnouncementDelivery::where('delivery_uuid', $deliveryUuid)->first();
            if (! $delivery) {
                continue;
            }

            $adapter = $this->adapters->resolve($adapterType);

            if (! $adapter->supportsRealtimePush()) {
                // Pull / SSE-based plugin delivery via Redis Pending ZSET + PubSub notification
                $wirePayload = array_merge($payloadBase, [
                    'delivery_uuid' => $delivery->delivery_uuid,
                    'announcement_id' => $announcement->id,
                    'type' => $announcement->type,
                    'priority' => $announcement->priority,
                    'issued_at' => now('UTC')->toIso8601String(),
                    'expires_at' => $announcement->expires_at->toIso8601String(),
                ]);

                $encoded = json_encode($wirePayload, JSON_THROW_ON_ERROR);
                $zsetKey = "{$prefix}pending:{$server->id}";
                $pubsubChannel = "{$prefix}pubsub:server:{$server->id}";

                Redis::zadd($zsetKey, $announcement->expires_at->timestamp, $delivery->delivery_uuid);
                Redis::setex("{$prefix}payload:{$delivery->delivery_uuid}", max(60, now('UTC')->diffInSeconds($announcement->expires_at) + 60), $encoded);
                Redis::publish($pubsubChannel, $encoded);
            } else {
                // Push-based adapter (RCON / FiveM HTTP / Wings stdin)
                $result = $adapter->dispatch($server, $integration, $payloadBase, $delivery);
                $delivery->update([
                    'attempt_count' => $delivery->attempt_count + 1,
                    'status' => $result->success ? 'dispatched' : 'failed',
                    'dispatched_at' => $result->success ? now('UTC') : null,
                    'last_error' => $result->error,
                ]);
            }
        }

        $announcement->increment('occurrence_count');
        return $created;
    }

    public function getPendingForServer(int $serverId, int $limit = 20): array
    {
        $deliveries = AnnouncementDelivery::query()
            ->with('announcement')
            ->where('server_id', $serverId)
            ->whereIn('status', ['pending', 'dispatched'])
            ->where('expires_at', '>', now('UTC'))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return $deliveries->map(function (AnnouncementDelivery $delivery) {
            $payload = $this->previewRenderer->fromAnnouncement($delivery->announcement);
            return array_merge($payload, [
                'delivery_uuid' => $delivery->delivery_uuid,
                'announcement_id' => $delivery->announcement_id,
                'type' => $delivery->announcement->type,
                'priority' => $delivery->announcement->priority,
                'issued_at' => $delivery->created_at->toIso8601String(),
                'expires_at' => $delivery->expires_at->toIso8601String(),
            ]);
        })->all();
    }
}
