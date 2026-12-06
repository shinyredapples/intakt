<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;

enum HeadLook: string
{
    case Finished = 'finished';
    case Pending = 'pending';
    // Kept apart from Pending, because a head whose CI never started must not age into admission (the missed CI start is its own path).
    case NoRuns = 'no_runs';
    case Unread = 'unread';

    // A failed run finishes the head even while others still run, because a failure is final; an unreplaced cancelled run waits like the watcher's admission does, for the run that replaces it.
    public static function of(CiState $ci): self
    {
        $ci = $ci->withoutReplacedRuns();

        return match (true) {
            $ci->isEmpty() => self::NoRuns,
            $ci->has(CiRunState::Failed) => self::Finished,
            $ci->has(CiRunState::Queued), $ci->has(CiRunState::Unfinished), $ci->has(CiRunState::Cancelled) => self::Pending,
            default => self::Finished,
        };
    }

    public function looksAgain(): bool
    {
        return self::Finished !== $this;
    }
}
