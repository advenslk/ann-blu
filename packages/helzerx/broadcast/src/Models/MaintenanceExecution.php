<?php

namespace HelzerX\Broadcast\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaintenanceExecution extends Model
{
    protected $table = 'hx_maintenance_executions';

    protected $fillable = [
        'maintenance_schedule_id',
        'schedule_version',
        'step_type',
        'step_offset_seconds',
        'announcement_id',
        'status',
        'execution_details',
        'executed_at',
    ];

    protected $casts = [
        'execution_details' => 'array',
        'executed_at' => 'datetime',
    ];

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(MaintenanceSchedule::class, 'maintenance_schedule_id');
    }

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class, 'announcement_id');
    }
}
