<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use DateTimeImmutable;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\OwnerAnswers;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;

// The owner was told that a dependency change the policy sends to them merges only with their approval, so the review budget's `merge` cannot land it either (docs/design/05-architecture/08-merge.md).
final readonly class DependencyDecisionOpen
{
    public function __construct(
        private HandedOverChanges $handed,
        private WatchedHeads $heads,
        private OwnerAnswers $answers,
    ) {
    }

    // Judged on the approved head and never on landing's own merge of main, because the owner is asked and answers there. The forge is asked at every look, because an approval of an earlier head counts too and the owner can take it back there after the watcher's last pass. A head whose dependency change was never read waits as well, unless the owner approved that very head.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     * @throws OwnerAnswersNotRecorded
     */
    public function holds(Land $land, DateTimeImmutable $updatedAt): bool
    {
        $approved = new ListedHead($land->project, $land->change, $land->head);

        if (!$this->handed->isHandedToIntakt($land->project, $land->change) || $this->heads->showsNoDependencyDecision($approved)) {
            return false;
        }

        if (!$this->answers->recordNewestFor($land->project, new OpenChange(new ChangeId($land->change), new CommitId($land->head), $updatedAt))) {
            throw OwnerAnswersNotRecorded::of($land->project);
        }

        return !$this->heads->isDependencyChangeApproved($approved);
    }
}
