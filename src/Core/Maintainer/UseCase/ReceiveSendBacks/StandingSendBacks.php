<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\ReceiveSendBacks;

use Intakt\Core\Maintainer\Domain\SentBackPullRequest;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;

// The Maintainer's side of the owner's send-back; a task's head goes to the Developer through intakt:build:rework. Read from the ledger on every call and stored nowhere, so a later approval of the owner or a new head ends a send-back without a second record.
final readonly class StandingSendBacks
{
    public function __construct(
        private ListedHeads $listed,
        private WatchedHeads $watched,
        private ChangeAuthorship $authorship,
        private ChangeHeads $heads,
    ) {
    }

    /**
     * @return list<SentBackPullRequest>
     *
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function ofTheMaintainer(string $project): array
    {
        $confirmed = array_filter($this->listed->openHeadsOf($project), fn (ListedHead $listed): bool => null !== $this->noteOn($listed) && $this->isTheMaintainersOpenHead($listed));
        $standing = [];

        foreach ($confirmed as $listed) {
            // Read again after the forge answered, because the watcher may have recorded the owner's approval meanwhile.
            $note = $this->noteOn($listed);

            if (null !== $note) {
                $standing[] = new SentBackPullRequest($listed, $note);
            }
        }

        return $standing;
    }

    // Null for no send-back and empty for one without a word, because the owner may send a head back without a note.
    private function noteOn(ListedHead $listed): ?string
    {
        $decision = $this->watched->ownerDecisionOn($listed);

        return OwnerDecisionKind::Changes === $decision?->kind ? $decision->note : null;
    }

    // The forge confirms the head too, because a push or a close since the newest listing makes the note one for work that is no longer there.
    private function isTheMaintainersOpenHead(ListedHead $listed): bool
    {
        $change = new ChangeId($listed->change);

        return $this->authorship->isCreatedByMaintainer($change) && $this->heads->isHeadOf($listed->project, $change, new CommitId($listed->head));
    }
}
