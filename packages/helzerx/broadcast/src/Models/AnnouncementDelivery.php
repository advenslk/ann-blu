<?php

namespace HelzerX\Broadcast\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;

class AnnouncementDelivery extends Model
{
    protected $table = 'hx_announcement_deliveries';

    protected $fillable = [
        'delivery_uuid',
        'announcement_id',
        'occurrence_index',
        'server_id',
        'adapter_type',
        'status',
        'attempt_count',
        'last_error',
        'online_players_reported',
        'dispatched_at',
        'acknowledged_at',
        'expires_at',
    ];

    protected $casts = [
        'dispatched_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->delivery_uuid)) {
                $model->delivery_uuid = (string) Str::uuid();
            }
        });
    }

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class, 'announcement_id');
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'server_id');
    }
}
