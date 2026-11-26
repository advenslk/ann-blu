<?php

namespace HelzerX\Broadcast\Services;

use HelzerX\Broadcast\Models\AdminAuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Pterodactyl\Facades\Activity;

class AuditService
{
    public function log(
        string $action,
        string $subjectType,
        ?int $subjectId = null,
        array $metadata = [],
        ?Request $request = null,
        ?int $actorUserId = null
    ): AdminAuditLog {
        $userId = $actorUserId ?? Auth::id();
        $ip = $request ? ($request->ip() ?? '127.0.0.1') : '127.0.0.1';

        $entry = AdminAuditLog::create([
            'actor_user_id' => $userId,
            'actor_ip' => $ip,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'metadata' => $metadata,
            'created_at' => now('UTC'),
        ]);

        if (class_exists(Activity::class) && $userId !== null) {
            Activity::event("admin:helzerx:{$action}")
                ->property('subject_type', $subjectType)
                ->property('subject_id', $subjectId)
                ->property('metadata', $metadata)
                ->log();
        }

        return $entry;
    }
}
