<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;

final readonly class ReviewAdmission
{
    // So a slow pipeline is not starved by fast ones.
    public const string ADMITTED_BY_AGE_AFTER = '30 minutes';

    // Finished CI always goes before an admission by age, because that head's review can start on a known outcome; the heads come in queue order.
    /**
     * @param list<ReadHead> $heads
     */
    public function next(array $heads, DateTimeImmutable $now): ?ReadHead
    {
        return array_find($heads, static fn (ReadHead $read): bool => $read->hasFinishedCi())
            ?? $this->longestPendingPastTheAge($heads, $now);
    }

    public function admitsByAge(ReadHead $read, DateTimeImmutable $now): bool
    {
        return !$read->hasFinishedCi() && $read->pendingSince <= $now->modify('-'.self::ADMITTED_BY_AGE_AFTER);
    }

    /**
     * @param list<ReadHead> $heads
     */
    private function longestPendingPastTheAge(array $heads, DateTimeImmutable $now): ?ReadHead
    {
        $aged = array_values(array_filter($heads, fn (ReadHead $read): bool => $this->admitsByAge($read, $now)));
        usort($aged, static fn (ReadHead $a, ReadHead $b): int => $a->pendingSince <=> $b->pendingSince);

        return array_first($aged);
    }
}
