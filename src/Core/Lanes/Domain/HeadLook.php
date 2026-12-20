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
    // Read before CI and never folded from it, because a forge runs no pull request workflow on a head that conflicts with main, so waiting for its CI would hold it for nothing: see docs/design/05-architecture/08-merge.md#waiting-for-ci.
    case Conflicting = 'conflicting';

    // Through CiState, so the lane and the watcher judge a head alike.
    public static function of(CiState $ci): self
    {
        return match ($ci->decidingState()) {
            null => self::NoRuns,
            CiRunState::Failed, CiRunState::Cancelled => self::Failed,
            CiRunState::Queued, CiRunState::Unfinished => self::Pending,
            CiRunState::Succeeded => self::Finished,
        };
    }
}
