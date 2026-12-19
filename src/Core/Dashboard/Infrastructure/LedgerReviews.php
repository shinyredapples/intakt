<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\BuildTask;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\ReviewSummary;

final readonly class LedgerReviews
{
    public function __construct(
        private LedgerReviewPages $pages,
        private CurrentBuildTasks $buildTasks,
    ) {
    }

    // Read through the review pages' rounds, so the list shows the outcome and findings the review page decides and never decides them a second time.
    /**
     * @return list<ReviewSummary>
     */
    public function newestFirst(): array
    {
        return array_reverse(array_map(static fn (ReviewedRound $round): ReviewSummary => new ReviewSummary($round), $this->pages->listedRoundsInStartOrder()));
    }

    /**
     * @return list<ReviewedRound>
     */
    public function firstRoundOfEachProject(): array
    {
        return $this->pages->firstRoundOfEachProject();
    }

    // Every task the board shows, active or ended, from the kept build state, because the filter on every page would otherwise replay each build step the ledger holds.
    /**
     * @return list<string>
     */
    public function builtProjects(): array
    {
        return array_values(array_unique(array_map(static fn (BuildTask $task): string => $task->project, $this->buildTasks->all())));
    }
}
