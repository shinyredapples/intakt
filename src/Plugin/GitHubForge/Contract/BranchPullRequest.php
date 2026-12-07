<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The author and update time travel with the branch, because a pull request found by its branch counts only once its author and last editor are checked as of that update. The body travels too, because an edit in the second of an earlier listing keeps the update time, so only the text tells which tasks the pull request closes now. The address and the head travel too, because the pick ranks the work on that head without another listing. Whether it is a draft travels too, because the limit on heads in flight leaves drafts out; not a draft unless given.
#[Exclude]
final readonly class BranchPullRequest
{
    public function __construct(
        public int $number,
        public string $branch,
        public string $author,
        public DateTimeImmutable $updatedAt,
        public string $body,
        public string $url,
        public CommitId $head,
        public bool $draft = false,
    ) {
    }
}
