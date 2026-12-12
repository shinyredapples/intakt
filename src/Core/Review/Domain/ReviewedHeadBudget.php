<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\DecidedFindings;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FollowUp;
use Intakt\Core\Review\Contract\Severity;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The round budget of docs/design/05-architecture/07-reviews.md#review-convergence, so a change stops going round once its reviewed heads are spent; a rule built where it is used, not a service.
#[Exclude]
final readonly class ReviewedHeadBudget
{
    private const int HEADS = 3;

    // More heads while a risk is open, because a security, data loss or concurrency finding is worth the extra rounds.
    private const int HEADS_WHILE_TAGGED = 5;

    // Null while the change has heads left; at the budget a rejection goes to the Maintainer only for a P1 that both carries a tag and shows its evidence, because only a demonstrated risk is worth holding the change for, and anything else merges with its open findings as one follow-up task.
    public function outcomeOfRejection(int $reviewedHead, DecidedFindings $judged): ?BudgetOutcome
    {
        if ($reviewedHead < $this->headsFor($judged)) {
            return null;
        }

        return array_any($judged->actList, $this->isDemonstratedRisk(...)) ? BudgetOutcome::HandOver : BudgetOutcome::Merge;
    }

    // Only the act list and the deferred findings are open, because a P3 the verdict step rejected or left unmarked is on neither list and holds no risk open.
    private function headsFor(DecidedFindings $judged): int
    {
        $open = [...$judged->actList, ...array_map(static fn (FollowUp $followUp): Finding => $followUp->finding, $judged->followUps)];

        return array_any($open, static fn (Finding $finding): bool => $finding->isTagged()) ? self::HEADS_WHILE_TAGGED : self::HEADS;
    }

    // A probe's file and the output it gave is the reviewer's failing test or reproducing input (docs/design/05-architecture/07-reviews.md, reviewers can run code), so a finding without it was only read, and a probe that printed nothing showed nothing.
    private function isDemonstratedRisk(Finding $finding): bool
    {
        return Severity::P1 === $finding->severity && $finding->isTagged() && $finding->evidence instanceof Evidence && '' !== trim($finding->evidence->probe) && '' !== trim($finding->evidence->output);
    }
}
