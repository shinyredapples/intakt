<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Carries the commit and the origin with the gate's name, because a gate failing on one head or one pull request must not be read as failing on another (docs/design/05-architecture/08-merge.md#blockers).
final readonly class FailedCiGate
{
    public function __construct(
        public string $gate,
        public CommitId $head,
        public CiRunOrigin $origin,
    ) {
    }
}
