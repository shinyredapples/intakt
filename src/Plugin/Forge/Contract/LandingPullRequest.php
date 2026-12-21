<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\Labels;

// All from one read, so the state, head, base and labels describe the same moment of the pull request. The branch is null when the head lives in another repository, because Intakt may push only to a branch of the project it lands on.
final readonly class LandingPullRequest
{
    public function __construct(
        public BranchChangeState $state,
        public CommitId $head,
        public string $base,
        public DateTimeImmutable $updatedAt,
        public Labels $labels,
        public ?string $branch,
    ) {
    }
}
