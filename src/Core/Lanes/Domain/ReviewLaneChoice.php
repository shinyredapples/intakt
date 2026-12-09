<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// One turn's choice, taken whole under the lane lock, because which of the pending heads that were not chosen stay to be looked at again is known only after the backups filled the slots a stale choice left.
final readonly class ReviewLaneChoice
{
    /**
     * @param list<LookedHead>     $chosen
     * @param list<LookedHead>     $backups
     * @param list<ReviewLaneHead> $pending
     */
    public function __construct(
        public array $chosen,
        public array $backups,
        public array $pending,
    ) {
    }

    // Keeps the number of slots, so the next candidates in order fill the slots the left-out heads would have taken; a left-out head is no pending head to look at again either.
    /**
     * @param list<LookedHead> $leftOut
     */
    public function without(array $leftOut): self
    {
        $isKept = static fn (ReviewLaneHead $head): bool => !in_array($head, array_map(static fn (LookedHead $looked): ReviewLaneHead => $looked->head, $leftOut), true);
        $candidates = array_values(array_filter([...$this->chosen, ...$this->backups], static fn (LookedHead $looked): bool => $isKept($looked->head)));
        $slots = count($this->chosen);

        return new self(array_slice($candidates, 0, $slots), array_slice($candidates, $slots), array_values(array_filter($this->pending, $isKept)));
    }
}
