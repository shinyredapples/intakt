<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;

enum HeadLook: string
{
    case Finished = 'finished';
    // Kept apart from Finished, because red CI goes back to the builder, so the head never waits for a reviewer: see docs/design/05-architecture/03-choosing-work.md.
    case Failed = 'failed';
    case Pending = 'pending';
    // Kept apart from Pending, because a head whose CI never started must not age into admission (the missed CI start is its own path).
    case NoRuns = 'no_runs';
    case Unread = 'unread';

    // A failed run fails the head even while others still run, because a failure is final; an unreplaced cancelled run waits like the watcher's admission does, for the run that replaces it.
    public static function of(CiState $ci): self
    {
        $ci = $ci->withoutReplacedRuns();

        return match (true) {
            $ci->isEmpty() => self::NoRuns,
            $ci->has(CiRunState::Failed) => self::Failed,
            $ci->has(CiRunState::Queued), $ci->has(CiRunState::Unfinished), $ci->has(CiRunState::Cancelled) => self::Pending,
            default => self::Finished,
        };
    }

    public function looksAgain(): bool
    {
        return !in_array($this, [self::Finished, self::Failed], true);
    }
}
