<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RecoverOwnerFindings;

use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;

// Filled from each round's stored findings, because a round the forge took before migration Version20261213100000 kept no owner findings, and reading it as none would end the owner's wait while its pull request still shows them (issue #5046). Not in the migration, because the rule needs the judge's record from the ledger and the merged act list, which only the services read.
final readonly class OwnerFindingsRecovery
{
    public function __construct(
        private ReviewRounds $rounds,
        private VerdictForTheLoop $verdicts,
        private ChangePublications $publications,
        private RoundLedger $ledger,
    ) {
    }

    public function recover(): int
    {
        $recovered = 0;

        foreach ($this->rounds->idsPublishedBeforeOwnerFindingsWereKept() as $roundId) {
            $round = $this->rounds->stored($roundId->toRfc4122());

            if ($round->publishedBeforeOwnerFindingsWereKept() && $this->recoveredWhilePublicationsWait($round)) {
                ++$recovered;
            }
        }

        return $recovered;
    }

    // The ledger line of each round whose kept owner findings are open and that has none, because the release that published it stored them before the line existed, and the watcher awaits the owner's approval only of a round with its line. Under the change's publication lock, as recover() writes, so a later publication of the head keeps its line last.
    public function listUnlisted(): int
    {
        $listed = 0;

        foreach ($this->rounds->idsPublishedWithOpenOwnerFindings() as $roundId) {
            $round = $this->rounds->stored($roundId->toRfc4122());
            $written = false;
            $this->publications->whileHeld($round->project(), $round->change(), function () use ($round, &$written): void {
                $written = !$this->ledger->listsOwnerFindingsOf($round) && $this->rounds->listUnlistedOwnerFindings($round->id());
            });
            $listed += (int) $written;
        }

        return $listed;
    }

    // Under the change's publication lock, which every publication holds through its record, because a later round of the head published between the recovery's check for it and its ledger line would leave the older round's line last, and the watcher would take it as the head's findings. Not waited for: a busy change fails the run with PublicationBusy, and a run started again finds the rounds left, since each recovered one was committed.
    private function recoveredWhilePublicationsWait(ReviewRound $round): bool
    {
        // Computed before the locks, because a judged round's act list no longer changes, and the ledger is read on its own connection.
        $ownerFindings = $this->verdicts->recoveredOwnerFindingsOf($round);
        $recovered = false;
        $this->publications->whileHeld($round->project(), $round->change(), function () use ($round, $ownerFindings, &$recovered): void {
            $recovered = $this->rounds->recoverOwnerFindings($round->id(), $ownerFindings);
        });

        return $recovered;
    }
}
