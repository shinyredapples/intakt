<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;

// Carries the commit and the origin with the gate's name, because a gate failing on one head or one pull request must not be read as failing on another (docs/design/05-architecture/08-merge.md#blockers).
final readonly class FailedCiGate
{
    // `failedAt` is the second the gate step completed, because a pass that started before it says nothing about what made it fail. `base` is null on a branch's own run, which tests the head alone.
    public function __construct(
        public string $gate,
        public CommitId $head,
        public CiRunOrigin $origin,
        public DateTimeImmutable $failedAt,
        public ?TestedBase $base = null,
    ) {
    }
}
