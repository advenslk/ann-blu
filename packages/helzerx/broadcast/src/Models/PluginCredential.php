<?php

namespace HelzerX\Broadcast\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

class PluginCredential extends Model
{
    protected $table = 'hx_plugin_credentials';

    protected $fillable = [
        'server_id',
        'key_id',
        'secret_encrypted',
        'status',
        'grace_expires_at',
        'last_used_at',
        'created_by',
        'revoked_at',
    ];

    protected $casts = [
        'grace_expires_at' => 'datetime',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected $hidden = [
        'secret_encrypted',
    ];

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'server_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getDecryptedSecret(): string
    {
        return Crypt::decryptString($this->secret_encrypted);
    }

    public function isUsable(): bool
    {
        if ($this->status === 'active') {
            return true;
        }

        if ($this->status === 'grace') {
            return $this->grace_expires_at === null || $this->grace_expires_at->isFuture();
        }

        return false;
    }
}
