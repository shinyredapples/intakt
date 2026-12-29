<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\Labels;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// All from one read, so the state, head, base and labels describe the same moment of the pull request. The branch is null when the head lives in another repository, because Intakt may push only to a branch of the project it lands on.
#[Exclude]
final readonly class LandingPullRequest
{
    public function __construct(
        public BranchChangeState $state,
        public CommitId $head,
        public string $base,
        public DateTimeImmutable $updatedAt,
        public Labels $labels,
        public ?string $branch,
        // A digest of what people change on a pull request and a push does not, because a push moves the update time as an edit does and only this tells the two apart.
        public string $content,
        // Opened by Intakt's own App, because only such a pull request lands by moving main; anyone else's lands by the forge's merge call, so its author keeps the credit and a bot keeps its branch.
        public bool $openedByIntakt,
        // Apart from the digest, because a pull request that already was a draft at the hand-over never changes it.
        public bool $isDraft,
    ) {
    }
}
