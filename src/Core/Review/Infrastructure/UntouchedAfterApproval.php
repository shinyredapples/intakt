<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ScopedReReview;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;

// After its own approval a reviewer reopens code the delta leaves untouched only for a P1, so plain code makes a new P2 there a P3 follow-up whatever the model gave it: docs/design/05-architecture/07-reviews.md
final readonly class UntouchedAfterApproval
{
    public function __construct(
        private DiffAddedLines $lines = new DiffAddedLines(new DiffPaths()),
    ) {
    }

    public function applyTo(ReviewBrief $brief, Verdict $verdict): Verdict
    {
        if (!$this->followsOwnApproval($brief->since)) {
            return $verdict;
        }

        $added = $this->lines->in($brief->change->diff);

        return $verdict->withFindings(array_map(fn (Finding $finding): Finding => $this->isNewP2OnUntouchedCode($finding, $added) ? $finding->withSeverity(Severity::P3) : $finding, $verdict->findings));
    }

    private function followsOwnApproval(?ScopedReReview $since): bool
    {
        return $since instanceof ScopedReReview && Decision::Approve === $since->earlier->verdict;
    }

    // A repeat keeps the severity its earlier finding has, open or closed, and a finding that names no line is not shown to be on untouched code, so both keep theirs. Only the lines the delta adds count as touched, because a hunk's context lines are approved code that only stands next to the change.
    /**
     * @param list<array{string, int}> $added
     */
    private function isNewP2OnUntouchedCode(Finding $finding, array $added): bool
    {
        if (Severity::P2 !== $finding->severity || $finding->repeat || null === $finding->file || null === $finding->line) {
            return false;
        }

        return !in_array([$finding->file, $finding->line], $added, true);
    }
}
