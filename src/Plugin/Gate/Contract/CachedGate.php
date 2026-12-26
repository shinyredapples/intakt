<?php

declare(strict_types=1);

namespace Intakt\Plugin\Gate\Contract;

// The pattern matches paths relative to the cache folder, because a gate also keeps files there that are no result, and a cache of those alone starts nothing warm.
final readonly class CachedGate
{
    public function __construct(public string $name, public string $resultPattern)
    {
    }
}
