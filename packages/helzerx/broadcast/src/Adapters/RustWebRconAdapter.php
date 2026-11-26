<?php

namespace HelzerX\Broadcast\Adapters;

use HelzerX\Broadcast\Models\AnnouncementDelivery;
use HelzerX\Broadcast\Models\ServerIntegration;
use Pterodactyl\Models\Server;

class RustWebRconAdapter implements GameBroadcastAdapterInterface
{
    public function getKey(): string
    {
        return 'rust_webrcon';
    }

    public function getLabel(): string
    {
        return 'Rust (WebRCON)';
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
        // Strip newlines, semicolons, and quotes to prevent WebRCON command injection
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
            return DeliveryResult::fail('Missing Rust WebRCON server integration configuration');
        }

        $cfg = $integration->getDecryptedAdapterConfig();
        $host = $cfg['rcon_host'] ?? $server->node?->fqdn;
        $port = (int) ($cfg['rcon_port'] ?? 28016);
        $password = (string) ($cfg['rcon_password'] ?? '');

        if (empty($host) || $password === '') {
            return DeliveryResult::fail('Incomplete Rust WebRCON host or password');
        }

        $line = $this->formatChatOnly($payload);
        $command = 'say "' . $this->sanitizeForTarget($line) . '"';

        try {
            $this->sendWebSocketCommand($host, $port, $password, $command);
            return DeliveryResult::ok();
        } catch (\Throwable $e) {
            return DeliveryResult::fail($e->getMessage());
        }
    }

    protected function formatChatOnly(array $payload): string
    {
        $title = $payload['content']['title'] ?? '';
        $subtitle = $payload['content']['subtitle'] ?? '';
        $chat = $payload['content']['chat'] ?? '';
        return $subtitle !== '' ? "{$chat} ({$title}: {$subtitle})" : $chat;
    }

    protected function sendWebSocketCommand(string $host, int $port, string $password, string $command): void
    {
        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 5);
        if (! $socket) {
            throw new \RuntimeException("WebRCON connect failed: {$errstr} ({$errno})");
        }

        stream_set_timeout($socket, 5);
        $key = base64_encode(random_bytes(16));
        $path = '/' . rawurlencode($password);

        $headers = "GET {$path} HTTP/1.1\r\n"
            . "Host: {$host}:{$port}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n";

        fwrite($socket, $headers);
        $resp = fread($socket, 1024);
        if (! str_contains((string) $resp, '101')) {
            fclose($socket);
            throw new \RuntimeException('WebRCON handshake rejected');
        }

        $framePayload = json_encode([
            'Identifier' => 1,
            'Message' => $command,
            'Name' => 'HelzerXBroadcast',
        ], JSON_THROW_ON_ERROR);

        $len = strlen($framePayload);
        $mask = random_bytes(4);
        $header = chr(0x81);
        if ($len <= 125) {
            $header .= chr(0x80 | $len);
        } elseif ($len <= 65535) {
            $header .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $header .= chr(0x80 | 127) . pack('J', $len);
        }

        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $framePayload[$i] ^ $mask[$i % 4];
        }

        fwrite($socket, $header . $mask . $masked);
        fclose($socket);
    }
}
