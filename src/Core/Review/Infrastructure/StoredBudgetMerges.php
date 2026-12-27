<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Merge\Contract\LandedChanges;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\LandedBudgetMerges;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Override;

final readonly class StoredBudgetMerges implements LandedBudgetMerges
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private ReviewRounds $rounds,
        private LandedChanges $landings,
    ) {
    }

    #[Override]
    public function newestFirst(): array
    {
        $merging = $this->roundsMergingAtTheBudget();
        $merged = [];
        foreach ($this->rounds->changesOf($merging) as [$project, $change]) {
            foreach ($this->landings->of($project, $change) as $landed) {
                if ($this->isDecidedByOneOf($landed, $merging)) {
                    $merged[] = $landed;
                }
            }
        }

        usort($merged, static fn (ChangeLanded $one, ChangeLanded $other): int => $other->landedAt <=> $one->landedAt);

        return $merged;
    }

    /**
     * @return array<string, true>
     */
    private function roundsMergingAtTheBudget(): array
    {
        $merging = [];
        foreach ($this->ledger->readOfKind(LedgerEventKind::JudgeDone) as $recorded) {
            $judged = $this->payloads->of($recorded, VerdictStepDone::class);

            if ($judged instanceof VerdictStepDone && BudgetOutcome::Merge === $judged->budget) {
                $merging[$judged->round] = true;
            }
        }

        return $merging;
    }

    // The newest judged round of the reviewed head, as the follow-up filing reads it, so a later round of that head replaces an earlier budget decision.
    /**
     * @param array<string, true> $merging
     */
    private function isDecidedByOneOf(ChangeLanded $landed, array $merging): bool
    {
        $round = $this->rounds->latestJudgedAt($landed->project, $landed->change, $landed->reviewedHead);

        return $round instanceof ReviewRound && isset($merging[$round->id()->toRfc4122()]);
    }
}
