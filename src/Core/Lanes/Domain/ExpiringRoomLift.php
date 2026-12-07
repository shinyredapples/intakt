<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Each fresh build started past the limit and still running holds one typical build of the room, and one more is kept above them, because a start on room that runs out leaves a build the limit was meant to hold (docs/design/05-architecture/06-budget-and-model-planner.md, the pool has expiring room).
final readonly class ExpiringRoomLift
{
    public function __construct(
        private ?float $typicalBuilds,
    ) {
    }

    public function admitsAFreshBuildBeside(int $startedPastTheLimit): bool
    {
        return null !== $this->typicalBuilds && $this->typicalBuilds > $startedPastTheLimit + 1;
    }
}
