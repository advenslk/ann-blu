<?php

namespace HelzerX\Broadcast\Adapters;

class DeliveryResult
{
    public function __construct(
        public readonly bool $success,
        public readonly ?string $error = null
    ) {
    }

    public static function ok(): self
    {
        return new self(true, null);
    }

    public static function fail(string $error): self
    {
        return new self(false, mb_substr($error, 0, 500));
    }
}
