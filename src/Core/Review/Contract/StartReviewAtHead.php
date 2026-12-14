<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\CommandMessage;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Pins the commit the round reviews, because a caller that checked a head (the watcher read its CI) must get a round on that commit, not on wherever the branch points by then.
#[Exclude]
final readonly class StartReviewAtHead implements CommandMessage
{
    // True when the caller read the pull request open right before it dispatched the start, outside any transaction, so the start does not read it again while the caller holds the database's write lock.
    public function __construct(
        public StartReview $start,
        public CommitId $head,
        public bool $readOpen = false,
    ) {
    }

    public function afterAnOpenRead(): self
    {
        return new self($this->start, $this->head, true);
    }
}
