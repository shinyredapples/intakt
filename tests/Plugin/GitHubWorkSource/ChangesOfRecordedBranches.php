<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource;

use Intakt\Core\Build\Contract\SentBackHeads;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Contract\BaseConflicts;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\KindsOfReworks;

// No head is sent back or conflicts with its base, so the order of a test is the one it scripted.
final readonly class ChangesOfRecordedBranches implements SentBackHeads, BaseConflicts
{
    public static function kindsOf(): KindsOfReworks
    {
        $double = new self();

        return new KindsOfReworks($double, $double);
    }

    public function isSentBack(string $project, OpenChange $change): bool
    {
        return false;
    }

    public function owesMergeOfMain(string $project, OpenChange $change): bool
    {
        return false;
    }

    public function conflictsWithBase(string $project, BranchPullRequest $pull): bool
    {
        return false;
    }
}
