<?php

namespace HelzerX\Broadcast\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Pterodactyl\Models\User;

class Announcement extends Model
{
    protected $table = 'hx_announcements';

    protected $fillable = [
        'uuid',
        'title',
        'subtitle',
        'message',
        'type',
        'priority',
        'display_channels',
        'sound_key',
        'status',
        'scheduled_at',
        'expires_at',
        'repeat_interval_seconds',
        'repeat_until',
        'occurrence_count',
        'next_run_at',
        'maintenance_schedule_id',
        'created_by',
    ];

    protected $casts = [
        'display_channels' => 'array',
        'scheduled_at' => 'datetime',
        'expires_at' => 'datetime',
        'repeat_until' => 'datetime',
        'next_run_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function targets(): HasMany
    {
        return $this->hasMany(AnnouncementTarget::class, 'announcement_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(AnnouncementDelivery::class, 'announcement_id');
    }

    public function maintenanceSchedule(): BelongsTo
    {
        return $this->belongsTo(MaintenanceSchedule::class, 'maintenance_schedule_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
