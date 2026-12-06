<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;

// Which queued head the review lane takes next (docs/design/05-architecture/08-merge.md#waiting-for-ci).
final readonly class ReviewAdmission
{
    // So a slow pipeline is not starved by fast ones.
    public const string ADMITTED_BY_AGE_AFTER = '30 minutes';

    // A head with finished CI always goes before one admitted by age, whatever their order in the queue.
    /**
     * @param list<ReadHead> $heads in queue order, oldest place first
     */
    public function next(array $heads, DateTimeImmutable $now): ?ReadHead
    {
        return array_find($heads, static fn (ReadHead $read): bool => $read->hasFinishedCi())
            ?? $this->longestPendingPastTheAge($heads, $now);
    }

    /**
     * @param list<ReadHead> $heads
     */
    private function longestPendingPastTheAge(array $heads, DateTimeImmutable $now): ?ReadHead
    {
        $limit = $now->modify('-'.self::ADMITTED_BY_AGE_AFTER);
        $aged = array_values(array_filter($heads, static fn (ReadHead $read): bool => !$read->hasFinishedCi() && $read->pendingSince <= $limit));
        usort($aged, static fn (ReadHead $a, ReadHead $b): int => $a->pendingSince <=> $b->pendingSince);

        return array_first($aged);
    }
}
