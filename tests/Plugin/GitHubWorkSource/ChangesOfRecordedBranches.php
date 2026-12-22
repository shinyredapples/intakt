<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource;

use Intakt\Core\Build\Contract\SentBackHeads;
use Intakt\Core\Build\UseCase\ReworkPullRequest\BlockerMergeRequests;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Contract\BaseConflicts;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\KindsOfReworks;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;

// No head is sent back, conflicts with its base or was handed on after a blocker, so the order of a test is the one it scripted.
final readonly class ChangesOfRecordedBranches implements SentBackHeads, BaseConflicts
{
    public static function kindsOf(): KindsOfReworks
    {
        $double = new self();

        return new KindsOfReworks($double, $double, new BlockerMergeRequests(new InMemoryLedger()));
    }

    public function isSentBack(string $project, OpenChange $change): bool
    {
        return false;
    }

    public function conflictsWithBase(string $project, BranchPullRequest $pull): bool
    {
        return false;
    }
}
