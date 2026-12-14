<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RecoverOwnerFindings;

use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;

// Filled from each round's stored findings, because a round the forge took before migration Version20261213100000 kept no owner findings, and reading it as none would end the owner's wait while its pull request still shows them (issue #5046). Not in the migration, because the rule needs the judge's record from the ledger and the merged act list, which only the services read.
final readonly class OwnerFindingsRecovery
{
    public function __construct(
        private ReviewRounds $rounds,
        private VerdictForTheLoop $verdicts,
    ) {
    }

    public function recover(): int
    {
        $recovered = 0;

        foreach ($this->rounds->idsPublishedBeforeOwnerFindingsWereKept() as $roundId) {
            $round = $this->rounds->stored($roundId->toRfc4122());

            // Computed before the row lock, because a judged round's act list no longer changes, and the ledger is read on its own connection.
            if ($round->publishedBeforeOwnerFindingsWereKept() && $this->rounds->recoverOwnerFindings($round->id(), $this->verdicts->recoveredOwnerFindingsOf($round))) {
                ++$recovered;
            }
        }

        return $recovered;
    }
}
