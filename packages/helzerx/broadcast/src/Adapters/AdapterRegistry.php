<?php

namespace HelzerX\Broadcast\Adapters;

class AdapterRegistry
{
    /** @var array<string, GameBroadcastAdapterInterface> */
    protected array $adapters = [];

    public function register(GameBroadcastAdapterInterface $adapter): void
    {
        $this->adapters[$adapter->getKey()] = $adapter;
    }

    public function resolve(string $key): GameBroadcastAdapterInterface
    {
        return $this->adapters[$key]
            ?? $this->adapters['wings_stdin']
            ?? throw new \InvalidArgumentException("Unknown broadcast adapter: {$key}");
    }

    /** @return array<string, GameBroadcastAdapterInterface> */
    public function all(): array
    {
        return $this->adapters;
    }
}
