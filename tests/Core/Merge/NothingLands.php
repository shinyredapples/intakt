<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge;

use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// For a lane under test whose heads never reach landing, so the push's release of a landing head finds none and no head is a prepared merge.
final class NothingLands implements LandingQueue
{
    public function handReadyHead(string $project, ChangeId $change, CommitId $head): void
    {
    }

    public function release(string $project, ChangeId $change, LandingRelease $why): bool
    {
        return false;
    }

    public function releaseOnPush(string $project, ChangeId $change, CommitId $pushed): bool
    {
        return false;
    }

    public function isPreparedMerge(string $project, ChangeId $change, CommitId $head): bool
    {
        return false;
    }

    public function releaseClosed(string $project, array $open): array
    {
        return [];
    }
}
