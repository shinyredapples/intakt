<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource;

use Intakt\Core\Build\Contract\BlockerMerge;
use Intakt\Core\Build\Contract\BlockerMergeRoute;
use Intakt\Core\Build\Contract\BlockerMerges;
use Intakt\Core\Build\Contract\SentBackHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Contract\BaseConflicts;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\KindsOfReworks;
use LogicException;

// No head is sent back, conflicts with its base or owes a merge of main after a blocker, so the order of a test is the one it scripted.
final readonly class ChangesOfRecordedBranches implements SentBackHeads, BaseConflicts, BlockerMerges
{
    public static function kindsOf(): KindsOfReworks
    {
        $double = new self();

        return new KindsOfReworks($double, $double, $double);
    }

    public function isSentBack(string $project, OpenChange $change): bool
    {
        return false;
    }

    public function conflictsWithBase(string $project, BranchPullRequest $pull): bool
    {
        return false;
    }

    public function record(BlockerMerge $merge, BlockerMergeRoute $route): bool
    {
        throw new LogicException('The work source never hands a head on.');
    }

    public function isRecordedFor(string $project, ChangeId $change, CommitId $head): bool
    {
        return false;
    }

    public function isOutstanding(string $project, OpenChange $change): bool
    {
        return false;
    }
}
