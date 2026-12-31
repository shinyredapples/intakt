<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

// The protected part of a head's change: the paths on no hard floor, with a digest, because an answer about them holds only while the same change would reach main, and apart from them what the head hits of the floors.
final readonly class ProtectedDiff
{
    public function __construct(
        public Paths $paths,
        public string $digest,
        public ?FloorDecision $floor = null,
    ) {
    }
}
