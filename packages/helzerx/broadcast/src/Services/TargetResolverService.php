<?php

namespace HelzerX\Broadcast\Services;

use Illuminate\Support\Collection;
use Pterodactyl\Models\Server;

class TargetResolverService
{
    /**
     * Resolves an array of target rules into unique Pterodactyl Server models.
     *
     * @param array<int, array{target_type: string, target_id?: int|null}> $targets
     * @return Collection<int, Server>
     */
    public function resolveServers(array $targets, bool $includeSuspended = false): Collection
    {
        if (empty($targets)) {
            return collect();
        }

        $query = Server::query()
            ->select(['servers.*'])
            ->with(['node', 'egg', 'nest']);

        if (! $includeSuspended) {
            $query->where(function ($q) {
                $q->whereNull('servers.status')
                    ->orWhere('servers.status', '!=', 'suspended');
            });
        }

        $hasAll = collect($targets)->contains(fn ($t) => ($t['target_type'] ?? '') === 'all');

        if (! $hasAll) {
            $nodeIds = $this->extractIds($targets, 'node');
            $serverIds = $this->extractIds($targets, 'server');
            $nestIds = $this->extractIds($targets, 'nest');
            $eggIds = $this->extractIds($targets, 'egg');

            $query->where(function ($q) use ($nodeIds, $serverIds, $nestIds, $eggIds) {
                $applied = false;
                if (! empty($nodeIds)) {
                    $q->orWhereIn('servers.node_id', $nodeIds);
                    $applied = true;
                }
                if (! empty($serverIds)) {
                    $q->orWhereIn('servers.id', $serverIds);
                    $applied = true;
                }
                if (! empty($nestIds)) {
                    $q->orWhereIn('servers.nest_id', $nestIds);
                    $applied = true;
                }
                if (! empty($eggIds)) {
                    $q->orWhereIn('servers.egg_id', $eggIds);
                    $applied = true;
                }
                if (! $applied) {
                    $q->whereRaw('1 = 0');
                }
            });
        }

        return $query->distinct('servers.id')->get();
    }

    /**
     * @return array<int, int>
     */
    protected function extractIds(array $targets, string $type): array
    {
        return collect($targets)
            ->where('target_type', $type)
            ->pluck('target_id')
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
