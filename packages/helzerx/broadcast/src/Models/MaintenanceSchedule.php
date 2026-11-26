<?php

namespace HelzerX\Broadcast\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

class MaintenanceSchedule extends Model
{
    protected $table = 'hx_maintenance_schedules';

    protected $fillable = [
        'uuid',
        'title',
        'reason',
        'scope',
        'target_node_id',
        'target_node_uuid_snapshot',
        'action_type',
        'countdown_steps',
        'execute_at',
        'schedule_version',
        'status',
        'auto_clear_node_maintenance',
        'drain_timeout_seconds',
        'reboot_dispatched_at',
        'completed_at',
        'created_by',
        'cancelled_by',
        'cancelled_at',
    ];

    protected $casts = [
        'countdown_steps' => 'array',
        'execute_at' => 'datetime',
        'auto_clear_node_maintenance' => 'boolean',
        'reboot_dispatched_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class, 'target_node_id');
    }

    public function targetServers(): BelongsToMany
    {
        return $this->belongsToMany(
            Server::class,
            'hx_maintenance_target_servers',
            'maintenance_schedule_id',
            'server_id'
        );
    }

    public function executions(): HasMany
    {
        return $this->hasMany(MaintenanceExecution::class, 'maintenance_schedule_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function canBeCancelledSafely(): bool
    {
        return in_array($this->status, ['scheduled', 'countdown_active'], true);
    }
}
