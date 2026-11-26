<?php

namespace HelzerX\Broadcast\Adapters;

use HelzerX\Broadcast\Models\AnnouncementDelivery;
use HelzerX\Broadcast\Models\ServerIntegration;
use Pterodactyl\Models\Server;

class SourceRconAdapter implements GameBroadcastAdapterInterface
{
    public function __construct(
        protected string $key = 'cs2_rcon',
        protected string $label = 'Counter-Strike 2 / ARK (Source RCON)'
    ) {
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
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
        $clean = preg_replace('/[\r\n\0;]/u', ' ', $text) ?? '';
        return str_replace('"', "'", trim($clean));
    }

    public function dispatch(
        Server $server,
        ?ServerIntegration $integration,
        array $payload,
        AnnouncementDelivery $delivery
    ): DeliveryResult {
        if (! $integration) {
            return DeliveryResult::fail('Missing Source RCON configuration');
        }

        $cfg = $integration->getDecryptedAdapterConfig();
        $host = $cfg['rcon_host'] ?? $server->node?->fqdn;
        $port = (int) ($cfg['rcon_port'] ?? 27015);
        $password = (string) ($cfg['rcon_password'] ?? '');

        if (empty($host) || $password === '') {
            return DeliveryResult::fail('Incomplete Source RCON host or password');
        }

        $safeText = $this->sanitizeForTarget((string) ($payload['content']['chat'] ?? ''));
        $cmd = $this->key === 'ark_rcon'
            ? "Broadcast {$safeText}"
            : "say \"{$safeText}\"";

        try {
            $this->executeSourceRcon($host, $port, $password, $cmd);
            return DeliveryResult::ok();
        } catch (\Throwable $e) {
            return DeliveryResult::fail($e->getMessage());
        }
    }

    protected function executeSourceRcon(string $host, int $port, string $password, string $command): void
    {
        $socket = @fsockopen($host, $port, $errno, $errstr, 5);
        if (! $socket) {
            throw new \RuntimeException("Source RCON connect failed: {$errstr} ({$errno})");
        }

        stream_set_timeout($socket, 5);
        $this->writePacket($socket, 1, 3, $password); // SERVERDATA_AUTH
        $authResp = $this->readPacket($socket);
        if (($authResp['id'] ?? -1) === -1) {
            fclose($socket);
            throw new \RuntimeException('Source RCON authentication failed');
        }

        $this->writePacket($socket, 2, 2, $command); // SERVERDATA_EXECCOMMAND
        $this->readPacket($socket);
        fclose($socket);
    }

    protected function writePacket($socket, int $id, int $type, string $body): void
    {
        $packet = pack('VV', $id, $type) . $body . "\x00\x00";
        $packet = pack('V', strlen($packet)) . $packet;
        fwrite($socket, $packet);
    }

    protected function readPacket($socket): array
    {
        $sizeData = fread($socket, 4);
        if (strlen((string) $sizeData) < 4) {
            return ['id' => -1];
        }
        $size = unpack('Vsize', $sizeData)['size'];
        $data = fread($socket, max(8, $size));
        return unpack('Vid/Vtype', substr($data, 0, 8)) ?: ['id' => -1];
    }
}
