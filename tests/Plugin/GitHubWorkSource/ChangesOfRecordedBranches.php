<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\SentBackHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\KindsOfReworks;

// Lists as open changes the pull requests the recorded branches list, none of them sent back, so the order of a test is the one it scripted.
final readonly class ChangesOfRecordedBranches implements OpenChanges, SentBackHeads
{
    public function __construct(private RecordedPullRequestBranches $branches)
    {
    }

    public static function kindsOf(RecordedPullRequestBranches $branches): KindsOfReworks
    {
        $double = new self($branches);

        return new KindsOfReworks($double, $double);
    }

    public function listOpen(string $project, ?string $validator): OpenChangeListing
    {
        return OpenChangeListing::listed(array_map(static fn (BranchPullRequest $pull): OpenChange => new OpenChange(new ChangeId('https://github.com/acme/app/pull/'.$pull->number), new CommitId(str_repeat('a', 40)), $pull->updatedAt), $this->branches->listed()), null);
    }

    public function isSentBack(string $project, OpenChange $change): bool
    {
        return false;
    }
}
