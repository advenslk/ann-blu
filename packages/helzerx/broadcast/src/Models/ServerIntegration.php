<?php

namespace HelzerX\Broadcast\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Pterodactyl\Models\Server;

class ServerIntegration extends Model
{
    protected $table = 'hx_server_integrations';

    protected $fillable = [
        'server_id',
        'adapter_type',
        'is_enabled',
        'connection_state',
        'plugin_version',
        'game_software',
        'capabilities',
        'adapter_config_encrypted',
        'last_seen_at',
        'last_player_count',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'capabilities' => 'array',
        'last_seen_at' => 'datetime',
    ];

    protected $hidden = [
        'adapter_config_encrypted',
    ];

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'server_id');
    }

    public function getDecryptedAdapterConfig(): array
    {
        if (empty($this->adapter_config_encrypted)) {
            return [];
        }

        $decoded = json_decode(Crypt::decryptString($this->adapter_config_encrypted), true);
        return is_array($decoded) ? $decoded : [];
    }

    public function setAdapterConfig(array $config): void
    {
        $this->adapter_config_encrypted = Crypt::encryptString(json_encode($config, JSON_THROW_ON_ERROR));
    }
}
