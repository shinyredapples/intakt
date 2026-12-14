<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;

// Carries the commit and the origin with the gate's name, because a gate failing on one head or one pull request must not be read as failing on another (docs/design/05-architecture/08-merge.md#blockers).
final readonly class FailedCiGate
{
    // The failure's moment too, because a pass that ran before it may have met none of what made the gate fail, such as an advisory published in between.
    public function __construct(
        public string $gate,
        public CommitId $head,
        public CiRunOrigin $origin,
        public DateTimeImmutable $failedAt,
    ) {
    }
}
