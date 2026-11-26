<?php

namespace HelzerX\Broadcast\Services;

use HelzerX\Broadcast\Models\Announcement;

class PreviewRenderService
{
    public function sanitizeText(string $input): string
    {
        // Strip null bytes and dangerous control characters while preserving normal spacing
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $input) ?? '';
        return trim($clean);
    }

    public function buildBrandedPayload(array $raw): array
    {
        $prefix = (string) config('helzerx_broadcast.branding.chat_prefix', '[From Hosting]');
        $company = (string) config('helzerx_broadcast.branding.company_name', 'HelzerX Hosting');
        $defaultTitle = (string) config('helzerx_broadcast.branding.title_default', 'HELZERX HOSTING');

        $type = $raw['type'] ?? 'info';
        $typeConfig = config("helzerx_broadcast.types.{$type}", config('helzerx_broadcast.types.info'));

        $message = $this->sanitizeText((string) ($raw['message'] ?? ''));
        $title = $this->sanitizeText((string) ($raw['title'] ?? ''));
        $subtitle = $this->sanitizeText((string) ($raw['subtitle'] ?? ''));

        if ($title === '' && in_array('title', $raw['display_channels'] ?? [], true)) {
            $title = $defaultTitle;
        }

        // Enforce mandatory "[From Hosting]" prefix automatically
        $chatMessage = str_starts_with($message, $prefix)
            ? $message
            : "{$prefix} {$message}";

        $actionBarText = mb_strimwidth($chatMessage, 0, 64, '...');

        return [
            'branding' => [
                'company' => $company,
                'prefix' => $prefix,
                'color' => $typeConfig['color'] ?? '#38bdf8',
                'mini_color' => $typeConfig['mini_color'] ?? 'aqua',
            ],
            'content' => [
                'title' => $title !== '' ? $title : null,
                'subtitle' => $subtitle !== '' ? $subtitle : null,
                'chat' => $chatMessage,
                'action_bar' => $actionBarText,
                'sound' => ! empty($raw['sound_key']) ? [
                    'key' => $raw['sound_key'],
                    'volume' => 1.0,
                    'pitch' => 1.2,
                ] : null,
            ],
            'channels' => array_values($raw['display_channels'] ?? ['chat']),
            'warnings' => $this->collectWarnings($title, $subtitle, $chatMessage),
        ];
    }

    public function fromAnnouncement(Announcement $announcement): array
    {
        return $this->buildBrandedPayload([
            'type' => $announcement->type,
            'title' => $announcement->title,
            'subtitle' => $announcement->subtitle,
            'message' => $announcement->message,
            'display_channels' => $announcement->display_channels,
            'sound_key' => $announcement->sound_key,
        ]);
    }

    protected function collectWarnings(string $title, string $subtitle, string $chat): array
    {
        $warnings = [];
        if (mb_strlen($title) > 32) {
            $warnings[] = 'Title exceeds 32 characters and may wrap on smaller Minecraft screens.';
        }
        if (mb_strlen($subtitle) > 64) {
            $warnings[] = 'Subtitle exceeds 64 characters and may wrap on standard HUD scaling.';
        }
        if (mb_strlen($chat) > 256) {
            $warnings[] = 'Long chat message will split across multiple lines in chat-only games.';
        }
        return $warnings;
    }
}
