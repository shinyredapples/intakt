<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// One turn's choice, taken whole under the lane lock, because which pending heads stay to be looked at again is known only after the backups filled the slots a stale choice left.
final readonly class ReviewLaneChoice
{
    /**
     * @param list<LookedHead>     $chosen
     * @param list<LookedHead>     $backups
     * @param list<ReviewLaneHead> $pending the pending heads that were not chosen
     */
    public function __construct(
        public array $chosen,
        public array $backups,
        public array $pending,
    ) {
    }
}
