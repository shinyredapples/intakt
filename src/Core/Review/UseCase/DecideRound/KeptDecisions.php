<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\DecideRound;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\KeptReviews;

// The decision of the round whose verdicts a clean merge of main kept, because judging the same findings again could answer differently about a change nobody touched.
final readonly class KeptDecisions
{
    public function __construct(
        private KeptReviews $kept,
        private StoredVerdicts $verdicts,
        private RoundLedgerReading $ledger,
    ) {
    }

    // Null unless every reviewer of the round stands by its kept verdict, because one new verdict makes it a new decision. The reviewed round is found once for all of them, because a look at git that fails in between would leave a vote out. Without the P1 keys, because a finding that was only carried along did not come back.
    public function of(ReviewRound $round): ?VerdictStepDone
    {
        $reviewed = $this->kept->keptBy($round);
        $decided = $reviewed instanceof ReviewRound ? $this->ledger->judgeDoneOf($reviewed->id()->toRfc4122()) : null;

        if (!$reviewed instanceof ReviewRound || !$decided instanceof VerdictStepDone) {
            return null;
        }

        $votes = $this->votesKeptFrom($reviewed, $round, $decided);

        return null === $votes ? null : $decided->keptIn($round->id()->toRfc4122(), $votes);
    }

    // Null when one reviewer does not stand by its verdict, because the whole round is then decided anew. A reviewer without a counted vote there has none here either.
    /**
     * @return ?array<string, Decision>
     */
    private function votesKeptFrom(ReviewRound $reviewed, ReviewRound $round, VerdictStepDone $decided): ?array
    {
        $votes = [];

        foreach ($round->reviewers() as $reviewer) {
            $before = $this->kept->reviewerIn($reviewed, $reviewer);

            if (!$before instanceof RoundReviewer || !$this->standsByTheVerdictOf($before, $reviewer)) {
                return null;
            }

            $votes[$reviewer->id()->toRfc4122()] = $decided->votes[$before->id()->toRfc4122()] ?? null;
        }

        return array_filter($votes, static fn (?Decision $vote): bool => $vote instanceof Decision);
    }

    private function standsByTheVerdictOf(RoundReviewer $before, RoundReviewer $reviewer): bool
    {
        $stored = $this->verdicts->ofReviewer($reviewer);
        $kept = $this->kept->reviewOf($before, $reviewer->round())?->verdict;

        return $stored instanceof Verdict && $kept instanceof Verdict && $this->saying($stored) === $this->saying($kept);
    }

    // Everything but the class, because that one is given anew on every head.
    private function saying(Verdict $verdict): string
    {
        return json_encode([$verdict->verdict, $verdict->findings, $verdict->follow_ups], JSON_THROW_ON_ERROR);
    }
}
