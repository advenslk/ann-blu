<?php

namespace HelzerX\Broadcast\Http\Controllers\Admin;

use HelzerX\Broadcast\Adapters\AdapterRegistry;
use HelzerX\Broadcast\Models\ServerIntegration;
use HelzerX\Broadcast\Services\AuditService;
use HelzerX\Broadcast\Services\CredentialService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Pterodactyl\Models\Server;

class IntegrationController extends Controller
{
    public function __construct(
        protected CredentialService $credentials,
        protected AdapterRegistry $adapters,
        protected AuditService $audit
    ) {
    }

    public function index(): View
    {
        $servers = Server::query()
            ->with(['node', 'egg'])
            ->paginate(30);

        $integrations = ServerIntegration::query()
            ->whereIn('server_id', $servers->pluck('id'))
            ->get()
            ->keyBy('server_id');

        $adapterList = $this->adapters->all();

        return view('helzerx::admin.integrations', compact('servers', 'integrations', 'adapterList'));
    }

    public function provision(Request $request, Server $server): RedirectResponse
    {
        $issued = $this->credentials->provision($server, (int) Auth::id());

        $this->audit->log('credential.provisioned', 'server', $server->id, [
            'key_id' => $issued['key_id'],
        ], $request);

        return back()->with('hx_new_credential', [
            'server_name' => $server->name,
            'server_uuid' => $server->uuid,
            'key_id' => $issued['key_id'],
            'plain_secret' => $issued['plain_secret'],
        ]);
    }

    public function rotate(Request $request, Server $server): RedirectResponse
    {
        $issued = $this->credentials->rotate($server, (int) Auth::id());

        $this->audit->log('credential.rotated', 'server', $server->id, [
            'new_key_id' => $issued['key_id'],
        ], $request);

        return back()->with('hx_new_credential', [
            'server_name' => $server->name,
            'server_uuid' => $server->uuid,
            'key_id' => $issued['key_id'],
            'plain_secret' => $issued['plain_secret'],
        ]);
    }

    public function revoke(Request $request, Server $server): RedirectResponse
    {
        $count = $this->credentials->revokeAll($server);

        $this->audit->log('credential.revoked', 'server', $server->id, [
            'revoked_count' => $count,
        ], $request);

        return back()->with('success', "Revoked {$count} active/grace credential(s) for {$server->name}.");
    }

    public function updateAdapter(Request $request, Server $server): RedirectResponse
    {
        $validated = $request->validate([
            'adapter_type' => ['required', 'string', 'max:32'],
            'is_enabled' => ['sometimes', 'boolean'],
            'rcon_host' => ['nullable', 'string', 'max:255'],
            'rcon_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'rcon_password' => ['nullable', 'string', 'max:255'],
            'endpoint_url' => ['nullable', 'url', 'max:255'],
            'hmac_secret' => ['nullable', 'string', 'max:255'],
            'stdin_template' => ['nullable', 'string', 'max:255'],
        ]);

        $integration = ServerIntegration::firstOrNew(['server_id' => $server->id]);
        $integration->adapter_type = $validated['adapter_type'];
        $integration->is_enabled = (bool) ($validated['is_enabled'] ?? true);

        $config = array_filter([
            'rcon_host' => $validated['rcon_host'] ?? null,
            'rcon_port' => $validated['rcon_port'] ?? null,
            'rcon_password' => $validated['rcon_password'] ?? null,
            'endpoint_url' => $validated['endpoint_url'] ?? null,
            'hmac_secret' => $validated['hmac_secret'] ?? null,
            'stdin_template' => $validated['stdin_template'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        if (! empty($config)) {
            $integration->setAdapterConfig($config);
        }

        $integration->save();

        $this->audit->log('integration.updated', 'server', $server->id, [
            'adapter_type' => $integration->adapter_type,
            'is_enabled' => $integration->is_enabled,
        ], $request);

        return back()->with('success', "Updated broadcast integration for {$server->name}.");
    }
}
