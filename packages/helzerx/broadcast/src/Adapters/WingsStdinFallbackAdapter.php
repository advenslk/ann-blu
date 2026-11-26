<?php

namespace HelzerX\Broadcast\Adapters;

use HelzerX\Broadcast\Models\AnnouncementDelivery;
use HelzerX\Broadcast\Models\ServerIntegration;
use Pterodactyl\Models\Server;
use Pterodactyl\Repositories\Daemon\DaemonCommandRepository;

class WingsStdinFallbackAdapter implements GameBroadcastAdapterInterface
{
    public function __construct(protected DaemonCommandRepository $commandRepository)
    {
    }

    public function getKey(): string
    {
        return 'wings_stdin';
    }

    public function getLabel(): string
    {
        return 'Generic Game Server (Pterodactyl Wings Console Fallback)';
    }

    public function supportsRealtimePush(): bool
    {
        return true;
    }

    public function getCapabilities(): array
    {
        return [
            'chat' => true,
            'title' => false,
            'subtitle' => false,
            'action_bar' => false,
            'sound' => false,
            'rich_formatting' => false,
            'player_ack' => false,
        ];
    }

    public function sanitizeForTarget(string $text): string
    {
        return trim(preg_replace('/[\r\n\0]/u', ' ', $text) ?? '');
    }

    public function dispatch(
        Server $server,
        ?ServerIntegration $integration,
        array $payload,
        AnnouncementDelivery $delivery
    ): DeliveryResult {
        $cfg = $integration ? $integration->getDecryptedAdapterConfig() : [];
        $template = (string) ($cfg['stdin_template'] ?? 'say {message}');
        $safeMsg = $this->sanitizeForTarget((string) ($payload['content']['chat'] ?? ''));

        $command = str_replace('{message}', $safeMsg, $template);

        try {
            $this->commandRepository->setServer($server)->send($command);
            return DeliveryResult::ok();
        } catch (\Throwable $e) {
            return DeliveryResult::fail($e->getMessage());
        }
    }
}
