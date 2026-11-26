<?php

namespace HelzerX\Broadcast\Adapters;

use HelzerX\Broadcast\Models\AnnouncementDelivery;
use HelzerX\Broadcast\Models\ServerIntegration;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Server;

class FiveMHttpAdapter implements GameBroadcastAdapterInterface
{
    public function getKey(): string
    {
        return 'fivem_http';
    }

    public function getLabel(): string
    {
        return 'FiveM (HelzerX Resource HTTP Endpoint)';
    }

    public function supportsRealtimePush(): bool
    {
        return true;
    }

    public function getCapabilities(): array
    {
        return [
            'chat' => true,
            'title' => true,
            'subtitle' => true,
            'action_bar' => false,
            'sound' => true,
            'rich_formatting' => true,
            'player_ack' => false,
        ];
    }

    public function sanitizeForTarget(string $text): string
    {
        return trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $text) ?? '');
    }

    public function dispatch(
        Server $server,
        ?ServerIntegration $integration,
        array $payload,
        AnnouncementDelivery $delivery
    ): DeliveryResult {
        if (! $integration) {
            return DeliveryResult::fail('Missing FiveM HTTP endpoint configuration');
        }

        $cfg = $integration->getDecryptedAdapterConfig();
        $endpoint = (string) ($cfg['endpoint_url'] ?? '');
        $secret = (string) ($cfg['hmac_secret'] ?? '');

        if ($endpoint === '' || $secret === '') {
            return DeliveryResult::fail('Incomplete FiveM resource endpoint or secret');
        }

        $body = json_encode([
            'delivery_uuid' => $delivery->delivery_uuid,
            'content' => $payload['content'] ?? [],
            'branding' => $payload['branding'] ?? [],
        ], JSON_THROW_ON_ERROR);

        $ts = (string) time();
        $sig = hash_hmac('sha256', "{$ts}\n{$body}", $secret);

        $resp = Http::withHeaders([
            'X-HX-Timestamp' => $ts,
            'X-HX-Signature' => $sig,
        ])->timeout(5)->withBody($body, 'application/json')->post($endpoint);

        return $resp->successful()
            ? DeliveryResult::ok()
            : DeliveryResult::fail("FiveM HTTP {$resp->status()}: {$resp->body()}");
    }
}
