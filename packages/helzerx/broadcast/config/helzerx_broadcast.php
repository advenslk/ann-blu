<?php

return [
    'branding' => [
        'company_name' => env('HX_BROADCAST_COMPANY', 'HelzerX Hosting'),
        'title_default' => env('HX_BROADCAST_TITLE', 'HELZERX HOSTING'),
        'chat_prefix' => env('HX_BROADCAST_PREFIX', '[From Hosting]'),
    ],

    'security' => [
        'timestamp_skew_seconds' => (int) env('HX_TIMESTAMP_SKEW', 30),
        'nonce_ttl_seconds' => (int) env('HX_NONCE_TTL', 90),
        'grace_rotation_hours' => (int) env('HX_GRACE_HOURS', 24),
        'credential_cache_ttl' => (int) env('HX_CRED_CACHE_TTL', 60),
        'require_https' => (bool) env('HX_REQUIRE_HTTPS', true),
    ],

    'rate_limits' => [
        'register_per_minute' => 10,
        'stream_per_minute' => 5,
        'poll_per_minute' => 12,
        'ack_per_minute' => 60,
        'heartbeat_per_minute' => 4,
    ],

    'delivery' => [
        'default_ttl_seconds' => 900,
        'max_pending_batch' => 20,
        'queue_connection' => env('HX_QUEUE_CONNECTION', 'redis'),
        'queue_default' => env('HX_QUEUE_DEFAULT', 'helzerx-broadcast'),
        'queue_urgent' => env('HX_QUEUE_URGENT', 'helzerx-urgent'),
        'redis_prefix' => env('HX_REDIS_PREFIX', 'hx:'),
    ],

    'maintenance' => [
        'default_countdown_steps' => [600, 300, 60, 30, 10],
        'default_drain_timeout_seconds' => 90,
        'node_agent_port' => (int) env('HX_NODE_AGENT_PORT', 8449),
        'node_agent_scheme' => env('HX_NODE_AGENT_SCHEME', 'https'),
        'node_agent_shared_secret' => env('HX_NODE_AGENT_SECRET', ''),
        'node_agent_ca_cert' => env('HX_NODE_AGENT_CA_CERT', ''),
        'node_agent_client_cert' => env('HX_NODE_AGENT_CLIENT_CERT', ''),
        'node_agent_client_key' => env('HX_NODE_AGENT_CLIENT_KEY', ''),
        'post_reboot_verify_timeout_seconds' => 600,
    ],

    'types' => [
        'info' => ['label' => 'Information', 'color' => '#38bdf8', 'mini_color' => 'aqua', 'default_sound' => 'orb_pickup', 'default_priority' => 'normal'],
        'maintenance' => ['label' => 'Maintenance', 'color' => '#f59e0b', 'mini_color' => 'gold', 'default_sound' => 'note_pling', 'default_priority' => 'high'],
        'node_reboot' => ['label' => 'Node Rebooting', 'color' => '#f97316', 'mini_color' => 'gold', 'default_sound' => 'bell_use', 'default_priority' => 'urgent'],
        'emergency' => ['label' => 'Emergency', 'color' => '#ef4444', 'mini_color' => 'red', 'default_sound' => 'wither_spawn', 'default_priority' => 'urgent'],
        'warning' => ['label' => 'Warning', 'color' => '#eab308', 'mini_color' => 'yellow', 'default_sound' => 'note_bass', 'default_priority' => 'high'],
        'service_update' => ['label' => 'Service Update', 'color' => '#22c55e', 'mini_color' => 'green', 'default_sound' => 'level_up', 'default_priority' => 'normal'],
        'network_issue' => ['label' => 'Network Issue', 'color' => '#e11d48', 'mini_color' => 'dark_red', 'default_sound' => 'anvil_land', 'default_priority' => 'urgent'],
    ],

    'sounds' => [
        'note_pling' => 'Minecraft Note Pling',
        'orb_pickup' => 'Experience Orb Pickup',
        'level_up' => 'Level Up Chime',
        'bell_use' => 'Village Bell Alert',
        'note_bass' => 'Warning Bass Tone',
        'anvil_land' => 'Critical Anvil Alert',
        'wither_spawn' => 'Emergency Wither Alert',
    ],
];
