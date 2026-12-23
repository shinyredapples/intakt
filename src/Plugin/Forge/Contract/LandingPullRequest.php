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
        // Opened by a bot account other than Intakt's own App and the Maintainer's, because such a bot rebases its branch itself and a push of Intakt's would take the branch from it.
        public bool $ofAnotherBot,
    ) {
    }
}
