<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

// The protected part of a head's change: its paths, with a digest, because an answer about them holds only while the same change would reach main.
final readonly class ProtectedDiff
{
    public function __construct(
        public Paths $paths,
        public string $digest,
    ) {
    }
}
