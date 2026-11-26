<?php

namespace HelzerX\Broadcast\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\User;

class AdminAuditLog extends Model
{
    public $timestamps = false;

    protected $table = 'hx_admin_audit_logs';

    protected $fillable = [
        'actor_user_id',
        'actor_ip',
        'action',
        'subject_type',
        'subject_id',
        'metadata',
        'created_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
