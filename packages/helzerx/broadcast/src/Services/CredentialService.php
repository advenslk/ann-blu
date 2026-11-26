<?php

namespace HelzerX\Broadcast\Services;

use HelzerX\Broadcast\Models\PluginCredential;
use HelzerX\Broadcast\Models\ServerIntegration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;

class CredentialService
{
    public function provision(Server $server, int $adminUserId): array
    {
        return DB::transaction(function () use ($server, $adminUserId) {
            ServerIntegration::firstOrCreate(
                ['server_id' => $server->id],
                ['adapter_type' => 'minecraft_plugin', 'is_enabled' => true]
            );

            $keyId = 'hxk_' . Str::lower(Str::random(24));
            $plainSecret = 'hxs_' . bin2hex(random_bytes(32));

            $credential = PluginCredential::create([
                'server_id' => $server->id,
                'key_id' => $keyId,
                'secret_encrypted' => Crypt::encryptString($plainSecret),
                'status' => 'active',
                'created_by' => $adminUserId,
            ]);

            $this->syncEdgeCache($credential, $plainSecret);

            return [
                'credential' => $credential,
                'key_id' => $keyId,
                'plain_secret' => $plainSecret,
            ];
        });
    }

    public function rotate(Server $server, int $adminUserId): array
    {
        return DB::transaction(function () use ($server, $adminUserId) {
            $graceHours = (int) config('helzerx_broadcast.security.grace_rotation_hours', 24);
            $graceExpiry = now('UTC')->addHours($graceHours);

            $existing = PluginCredential::query()
                ->where('server_id', $server->id)
                ->where('status', 'active')
                ->get();

            foreach ($existing as $cred) {
                $cred->update([
                    'status' => 'grace',
                    'grace_expires_at' => $graceExpiry,
                ]);
                Cache::forget("hx:cred:{$cred->key_id}");
                $this->syncEdgeCache($cred, $cred->getDecryptedSecret());
            }

            return $this->provision($server, $adminUserId);
        });
    }

    public function revokeAll(Server $server): int
    {
        $creds = PluginCredential::query()
            ->where('server_id', $server->id)
            ->whereIn('status', ['active', 'grace'])
            ->get();

        foreach ($creds as $cred) {
            $cred->update([
                'status' => 'revoked',
                'revoked_at' => now('UTC'),
            ]);
            Cache::forget("hx:cred:{$cred->key_id}");
            Redis::del(config('helzerx_broadcast.delivery.redis_prefix', 'hx:') . "edge_cred:{$cred->key_id}");
        }

        return $creds->count();
    }

    protected function syncEdgeCache(PluginCredential $credential, string $plainSecret): void
    {
        $prefix = config('helzerx_broadcast.delivery.redis_prefix', 'hx:');
        $payload = json_encode([
            'server_id' => $credential->server_id,
            'secret' => $plainSecret,
            'status' => $credential->status,
        ], JSON_THROW_ON_ERROR);

        Redis::set("{$prefix}edge_cred:{$credential->key_id}", $payload);
    }
}
