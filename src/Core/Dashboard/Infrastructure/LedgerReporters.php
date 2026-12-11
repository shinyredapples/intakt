<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\ReviewerOutcome;
use Intakt\Core\Dashboard\Domain\ReviewerProgress;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ReviewerFindingsRecorded;
use Intakt\Core\Review\Contract\Severity;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The rows are kept unread until a review page asks, because a board card never shows who reported what and decoding them is part of what makes a board read slow; excluded from the container because LedgerRounds builds one per read.
#[Exclude]
final class LedgerReporters
{
    /** @var list<RecordedEvent> */
    private array $rows = [];

    /** @var array<string, array<string, list<string>>>|null */
    private ?array $findingsByReviewer = null;

    // Null for a reviewer whose row was written before reporters' severities were recorded, because such a round must be left out of the reviewer chart, never guessed.
    /** @var array<string, array<string, array<string, string>|null>> */
    private array $severitiesByReviewer = [];

    public function __construct(
        private readonly RoundPayloads $payloads,
    ) {
    }

    public function add(RecordedEvent $recorded): void
    {
        $this->rows[] = $recorded;
    }

    // Left unrecorded unless every reviewer with a verdict has a readable row, because a round completed before the rows were written, or one whose row cannot be read, has no full record, and a partial one would turn a finding two reviewers reported into a one-reviewer catch.
    public function onto(ReviewedRound $round): ReviewedRound
    {
        $reported = $this->reportedByReviewer()[$round->round] ?? null;

        if (null === $reported) {
            return $round;
        }

        $answered = array_filter($round->outcomes, static fn (ReviewerOutcome $outcome): bool => ReviewerProgress::Answered === $outcome->progress);
        $unrecorded = array_filter($answered, static fn (ReviewerOutcome $outcome): bool => !array_key_exists($outcome->id, $reported));

        if ([] !== $unrecorded) {
            return $round;
        }

        $severities = $this->severitiesByReviewer[$round->round] ?? [];
        $rated = array_filter($severities, static fn (?array $rated): bool => null !== $rated);

        // A reviewer's row written before severities were recorded leaves out only that reviewer's severities, so the finding page still shows what the others gave.
        return [] === $rated && [] !== $reported ? $round->withFindingsByReviewer($reported) : $round->withFindingsByReviewer($reported)->withSeveritiesByReviewer($rated);
    }

    // Decoded once, on the first round a review page completes, because a read may complete many rounds; the latest row of a reviewer in a round wins, because a retried reviewer writes its row again.
    /**
     * @return array<string, array<string, list<string>>>
     */
    private function reportedByReviewer(): array
    {
        if (null !== $this->findingsByReviewer) {
            return $this->findingsByReviewer;
        }

        $this->findingsByReviewer = [];

        foreach ($this->rows as $recorded) {
            $row = $this->payloads->reviewerFindingsOf($recorded);

            if ($row instanceof ReviewerFindingsRecorded) {
                $this->findingsByReviewer[$row->round][$row->reviewer] = [...$row->findings];
                $this->severitiesByReviewer[$row->round][$row->reviewer] = null === $row->severities ? null : array_map(static fn (Severity $severity): string => $severity->value, $row->severities);
            }
        }

        return $this->findingsByReviewer;
    }
}
