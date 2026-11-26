<?php

namespace HelzerX\Broadcast\Adapters;

use HelzerX\Broadcast\Models\AnnouncementDelivery;
use HelzerX\Broadcast\Models\ServerIntegration;
use Pterodactyl\Models\Server;

class MinecraftPluginAdapter implements GameBroadcastAdapterInterface
{
    public function getKey(): string
    {
        return 'minecraft_plugin';
    }

    public function getLabel(): string
    {
        return 'Minecraft (HelzerX Broadcast Plugin - Paper/Spigot/Purpur)';
    }

    public function supportsRealtimePush(): bool
    {
        // Delivered via SSE Stream + HTTP Poll directly by the authenticated Minecraft plugin
        return false;
    }

    public function getCapabilities(): array
    {
        return [
            'chat' => true,
            'title' => true,
            'subtitle' => true,
            'action_bar' => true,
            'sound' => true,
            'rich_formatting' => true,
            'player_ack' => true,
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
        return DeliveryResult::ok();
    }
}
