<?php

namespace HelzerX\Broadcast\Http\Controllers\Api;

use HelzerX\Broadcast\Models\AnnouncementDelivery;
use HelzerX\Broadcast\Models\ServerIntegration;
use HelzerX\Broadcast\Services\DeliveryOutboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PluginController extends Controller
{
    public function __construct(protected DeliveryOutboxService $outbox)
    {
    }

    public function register(Request $request): JsonResponse
    {
        $serverId = (int) $request->attributes->get('hx_server_id');

        $validated = $request->validate([
            'plugin_version' => ['required', 'string', 'max:32'],
            'game_software' => ['required', 'string', 'max:64'],
            'capabilities' => ['sometimes', 'array'],
            'online_players' => ['sometimes', 'integer', 'min:0'],
        ]);

        ServerIntegration::updateOrCreate(
            ['server_id' => $serverId],
            [
                'adapter_type' => 'minecraft_plugin',
                'is_enabled' => true,
                'connection_state' => 'online',
                'plugin_version' => $validated['plugin_version'],
                'game_software' => $validated['game_software'],
                'capabilities' => $validated['capabilities'] ?? ['chat', 'title', 'subtitle', 'action_bar', 'sound'],
                'last_seen_at' => now('UTC'),
                'last_player_count' => $validated['online_players'] ?? 0,
            ]
        );

        $pending = $this->outbox->getPendingForServer(
            $serverId,
            (int) config('helzerx_broadcast.delivery.max_pending_batch', 20)
        );

        return response()->json([
            'status' => 'ok',
            'server_id' => $serverId,
            'server_time_utc' => now('UTC')->toIso8601String(),
            'pending' => $pending,
        ]);
    }

    public function poll(Request $request): JsonResponse
    {
        $serverId = (int) $request->attributes->get('hx_server_id');

        ServerIntegration::query()
            ->where('server_id', $serverId)
            ->update([
                'connection_state' => 'online',
                'last_seen_at' => now('UTC'),
            ]);

        $pending = $this->outbox->getPendingForServer(
            $serverId,
            (int) config('helzerx_broadcast.delivery.max_pending_batch', 20)
        );

        return response()->json([
            'deliveries' => $pending,
            'server_time_utc' => now('UTC')->toIso8601String(),
        ]);
    }

    /**
     * Fallback PHP SSE stream when the dedicated Go/Octane SSE Edge Gateway is not placed in front.
     */
    public function stream(Request $request): StreamedResponse
    {
        $serverId = (int) $request->attributes->get('hx_server_id');
        $prefix = config('helzerx_broadcast.delivery.redis_prefix', 'hx:');
        $channel = "{$prefix}pubsub:server:{$serverId}";

        return response()->stream(function () use ($serverId, $channel) {
            @set_time_limit(0);
            echo ": connected\n\n";
            @ob_flush();
            @flush();

            // Flush any missed pending messages immediately on connect
            $pending = $this->outbox->getPendingForServer($serverId, 20);
            foreach ($pending as $item) {
                echo "id: {$item['delivery_uuid']}\n";
                echo "event: announcement\n";
                echo 'data: ' . json_encode($item, JSON_THROW_ON_ERROR) . "\n\n";
            }
            @ob_flush();
            @flush();

            $lastPing = time();
            Redis::subscribe([$channel], function (string $message) use (&$lastPing) {
                if (connection_aborted()) {
                    return;
                }
                $decoded = json_decode($message, true);
                $id = $decoded['delivery_uuid'] ?? uniqid('hx_', true);
                echo "id: {$id}\n";
                echo "event: announcement\n";
                echo "data: {$message}\n\n";
                @ob_flush();
                @flush();
                $lastPing = time();
            });
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    public function ack(Request $request): JsonResponse
    {
        $serverId = (int) $request->attributes->get('hx_server_id');

        $validated = $request->validate([
            'acks' => ['required', 'array', 'min:1', 'max:50'],
            'acks.*.delivery_uuid' => ['required', 'uuid'],
            'acks.*.online_players' => ['required', 'integer', 'min:0'],
            'acks.*.status' => ['sometimes', 'in:acknowledged,acknowledged_empty,failed'],
            'acks.*.error' => ['nullable', 'string', 'max:512'],
        ]);

        $prefix = config('helzerx_broadcast.delivery.redis_prefix', 'hx:');
        $ackedCount = 0;

        foreach ($validated['acks'] as $ack) {
            $status = $ack['status'] ?? ($ack['online_players'] > 0 ? 'acknowledged' : 'acknowledged_empty');

            $updated = AnnouncementDelivery::query()
                ->where('delivery_uuid', $ack['delivery_uuid'])
                ->where('server_id', $serverId) // Strict server-scope isolation
                ->whereIn('status', ['pending', 'dispatched'])
                ->update([
                    'status' => $status,
                    'online_players_reported' => $ack['online_players'],
                    'last_error' => $ack['error'] ?? null,
                    'acknowledged_at' => now('UTC'),
                ]);

            if ($updated > 0) {
                $ackedCount++;
                Redis::zrem("{$prefix}pending:{$serverId}", $ack['delivery_uuid']);
            }
        }

        return response()->json([
            'status' => 'ok',
            'acknowledged' => $ackedCount,
        ]);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $serverId = (int) $request->attributes->get('hx_server_id');
        $validated = $request->validate([
            'online_players' => ['required', 'integer', 'min:0'],
        ]);

        ServerIntegration::query()
            ->where('server_id', $serverId)
            ->update([
                'connection_state' => 'online',
                'last_seen_at' => now('UTC'),
                'last_player_count' => $validated['online_players'],
            ]);

        return response()->json(['status' => 'ok']);
    }
}
