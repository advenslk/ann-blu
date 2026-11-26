<?php

namespace HelzerX\Broadcast\Adapters;

use HelzerX\Broadcast\Models\AnnouncementDelivery;
use HelzerX\Broadcast\Models\ServerIntegration;
use Pterodactyl\Models\Server;

interface GameBroadcastAdapterInterface
{
    public function getKey(): string;

    public function getLabel(): string;

    public function supportsRealtimePush(): bool;

    public function getCapabilities(): array;

    public function sanitizeForTarget(string $text): string;

    public function dispatch(
        Server $server,
        ?ServerIntegration $integration,
        array $payload,
        AnnouncementDelivery $delivery
    ): DeliveryResult;
}
