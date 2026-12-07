<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;

// Decided from the head's stored times alone, so two turns that read the same row decide alike: see docs/design/05-architecture/08-merge.md, "A missed CI start is detected".
enum MissedCiStart: string
{
    case Wait = 'wait';
    case ReadOnce = 'read_once';
    case HandOver = 'hand_over';
    // Ten minutes, the design's set time, because a forge starts a run within seconds of a push and a slow runner queue still shows a queued run.
    public const int AFTER_SECONDS = 600;
    // Thirty minutes without runs, so a pull request the forge cannot answer for (removed, renamed, a long rate limit) still reaches the Maintainer instead of being read every turn for good.
    public const int READS_GIVE_UP_AFTER_SECONDS = 1800;
    // As long as the wait before the read, far beyond any forge answer, so only a turn that died while reading loses its claim to the next look.
    public const int READ_CLAIM_LAPSES_AFTER_SECONDS = 600;

    // A look that found no run for the first time counts from now, because its time is not stored before the look.
    public static function of(ReviewLaneHead $head, DateTimeImmutable $now): self
    {
        if (!$head->ciNudgedAt instanceof DateTimeImmutable) {
            return self::hasPassed($head->noRunsSince ?? $now, $now, self::AFTER_SECONDS) ? self::ReadOnce : self::Wait;
        }

        return self::hasPassed($head->ciNudgedAt, $now, self::AFTER_SECONDS) ? self::HandOver : self::Wait;
    }

    public static function givesUpReading(ReviewLaneHead $head, DateTimeImmutable $now): bool
    {
        return self::hasPassed($head->noRunsSince ?? $now, $now, self::READS_GIVE_UP_AFTER_SECONDS);
    }

    private static function hasPassed(DateTimeImmutable $since, DateTimeImmutable $now, int $seconds): bool
    {
        return $now->getTimestamp() - $since->getTimestamp() >= $seconds;
    }
}
