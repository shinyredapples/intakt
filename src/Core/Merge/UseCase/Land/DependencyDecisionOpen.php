<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;

// The owner was told that a dependency change the policy sends to them merges only with their approval, so the review budget's `merge` cannot land it either (docs/design/05-architecture/08-merge.md).
final readonly class DependencyDecisionOpen
{
    public function __construct(
        private HandedOverChanges $handed,
        private WatchedHeads $heads,
    ) {
    }

    // Judged on the approved head and never on landing's own merge of main, because the owner is asked and answers there. Only its own approval counts, because landing does not look at the newest answer on an earlier head yet, and a head whose dependency change was never read waits as well.
    public function holds(Land $land): bool
    {
        $approved = new ListedHead($land->project, $land->change, $land->head);

        return $this->handed->isHandedToIntakt($land->project, $land->change)
            && !$this->heads->showsNoDependencyDecision($approved)
            && !$this->heads->isApprovedItself($approved);
    }
}
