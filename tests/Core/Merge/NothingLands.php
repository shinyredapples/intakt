<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge;

use Closure;
use Doctrine\DBAL\Exception;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Contract\PushedCommit;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;

// For a lane under test whose heads never reach landing, so the push's release of a landing head finds none and no head is a prepared merge.
final class NothingLands implements LandingQueue
{
    public function handReadyHead(string $project, ChangeId $change, CommitId $head): void
    {
    }

    public function handListedHead(string $project, OpenChange $listed, string $sentByRound): void
    {
    }

    public function release(string $project, ChangeId $change, LandingRelease $why): bool
    {
        return false;
    }

    // As landing reports it, so the lane under test sees the same failure.
    public function receivePush(PushedCommit $pushed, Closure $review): bool
    {
        try {
            $review();
        } catch (Exception $failure) {
            throw LandingNotChanged::of($pushed->project, $failure);
        }

        return false;
    }

    public function releaseClosed(string $project, array $open): array
    {
        return [];
    }
}
