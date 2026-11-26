<?php

namespace HelzerX\Broadcast\Http\Middleware;

use Closure;
use HelzerX\Broadcast\Models\PluginCredential;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;

class VerifyHelzerXPluginAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('helzerx_broadcast.security.require_https') && ! $request->isSecure() && app()->isProduction()) {
            return response()->json(['error' => 'HTTPS is required'], 403);
        }

        $keyId = (string) $request->header('X-HX-Key-Id', '');
        $timestamp = $request->header('X-HX-Timestamp', '');
        $nonce = (string) $request->header('X-HX-Nonce', '');
        $signature = (string) $request->header('X-HX-Signature', '');

        if ($keyId === '' || $timestamp === '' || $nonce === '' || $signature === '') {
            return response()->json(['error' => 'Missing authentication headers'], 401);
        }

        if (! ctype_digit((string) $timestamp)) {
            return response()->json(['error' => 'Invalid timestamp'], 401);
        }

        $skew = (int) config('helzerx_broadcast.security.timestamp_skew_seconds', 30);
        if (abs(time() - (int) $timestamp) > $skew) {
            return response()->json(['error' => 'Request timestamp outside allowed clock skew'], 401);
        }

        if (strlen($nonce) < 16 || strlen($nonce) > 64) {
            return response()->json(['error' => 'Invalid nonce format'], 401);
        }

        $credential = $this->resolveCredential($keyId);
        if (! $credential || ! $credential->isUsable()) {
            return response()->json(['error' => 'Invalid or revoked credential'], 401);
        }

        $bodyHash = hash('sha256', $request->getContent() ?? '');
        $pathWithQuery = '/' . ltrim($request->getRequestUri(), '/');
        $canonical = implode("\n", [
            strtoupper($request->getMethod()),
            $pathWithQuery,
            $timestamp,
            $nonce,
            $bodyHash,
        ]);

        $expected = hash_hmac('sha256', $canonical, $credential->getDecryptedSecret());
        if (! hash_equals($expected, strtolower($signature))) {
            return response()->json(['error' => 'Invalid signature'], 401);
        }

        // Replay protection via atomic Redis SET NX EX
        $nonceTtl = (int) config('helzerx_broadcast.security.nonce_ttl_seconds', 90);
        $nonceKey = config('helzerx_broadcast.delivery.redis_prefix', 'hx:') . "nonce:{$keyId}:{$nonce}";
        $stored = Redis::set($nonceKey, '1', 'EX', $nonceTtl, 'NX');
        if (! $stored) {
            return response()->json(['error' => 'Replay attack detected'], 401);
        }

        $credential->forceFill(['last_used_at' => now('UTC')])->saveQuietly();

        $request->attributes->set('hx_server_id', $credential->server_id);
        $request->attributes->set('hx_key_id', $credential->key_id);
        $request->attributes->set('hx_credential', $credential);

        /** @var Response $response */
        $response = $next($request);

        if ($credential->status === 'grace') {
            $response->headers->set('X-HX-Key-Rotation-Required', 'true');
        }

        return $response;
    }

    protected function resolveCredential(string $keyId): ?PluginCredential
    {
        $ttl = (int) config('helzerx_broadcast.security.credential_cache_ttl', 60);
        return Cache::remember("hx:cred:{$keyId}", $ttl, function () use ($keyId) {
            return PluginCredential::query()->where('key_id', $keyId)->first();
        });
    }
}
