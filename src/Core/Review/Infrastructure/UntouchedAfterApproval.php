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
        private DiffHunks $hunks = new DiffHunks(new DiffPaths()),
    ) {
    }

    public function applyTo(ReviewBrief $brief, Verdict $verdict): Verdict
    {
        if (!$this->followsOwnApproval($brief->since)) {
            return $verdict;
        }

        $hunks = $this->hunks->in($brief->change->diff);

        return $verdict->withFindings(array_map(fn (Finding $finding): Finding => $this->isNewP2OnUntouchedCode($finding, $hunks) ? $finding->withSeverity(Severity::P3) : $finding, $verdict->findings));
    }

    private function followsOwnApproval(?ScopedReReview $since): bool
    {
        return $since instanceof ScopedReReview && Decision::Approve === $since->earlier->verdict;
    }

    // A repeat keeps the severity its open finding has, and a finding that names no line is not shown to be on untouched code, so both keep theirs.
    /**
     * @param list<array{string, int, int}> $hunks
     */
    private function isNewP2OnUntouchedCode(Finding $finding, array $hunks): bool
    {
        if (Severity::P2 !== $finding->severity || $finding->repeat || null === $finding->file || null === $finding->line) {
            return false;
        }

        return !array_any($hunks, static fn (array $hunk): bool => $hunk[0] === $finding->file && $finding->line >= $hunk[1] && $finding->line <= $hunk[2]);
    }
}
