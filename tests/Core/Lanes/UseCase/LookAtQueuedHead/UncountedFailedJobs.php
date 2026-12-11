<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedJobs;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

// For tests about a look's CI mark, not its send-back: a count that cannot be read leaves a red head queued, as it was before the lane sent red heads back.
final readonly class UncountedFailedJobs implements FailedJobs
{
    public function countOf(string $project, ChangeId $change, CommitId $head): int
    {
        throw new ForgeReadFailed('This test reads no failed jobs.');
    }

    public function resultOf(string $project, ChangeId $change, CommitId $head): FailedJobsResult
    {
        throw new ForgeReadFailed('This test reads no failed jobs.');
    }
}
