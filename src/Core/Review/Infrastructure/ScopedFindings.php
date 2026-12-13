<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\ResolvedFinding;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;

// Plain code keeps a missing-caller claim the task's decisions move to a named successor from blocking a new head, because a prompt alone lets every reviewer raise it again under a new id at a new line; read from the task and the diff of each round, so nothing new is stored and a changed boundary ends it at once.
final readonly class ScopedFindings
{
    private const string DECISIONS_HEADING = '/^#{1,6}[ \t]+(?:[^\n]*?[ \t])?decisions\b[^\n]*$/im';
    private const string HEADING = '/^#{1,6}[ \t]/m';
    private const string ITEM_START = '/^[ \t]*(?:\d+[.)]|[-*+])[ \t]+/m';
    private const string SUCCESSOR = '/(?<![\w&])#\d+(?!\w)/';
    private const string COMMENT = '~^\s*(?://|/\*|\*|#)~';
    private const string DECLARATION = '/\b(?:function|class|interface|trait|enum|const|case)\s+(?:\w+\s+)?&?%s(?!\w)/i';
    private const string WORD = '/(?<![\w$])%s(?!\w)/';
    private const string TEST_OR_DOCS = '~(?:^|/)(?:tests|docs)/|Test\.php$|\.md$~i';

    public function __construct(
        private FindingKeys $keys = new FindingKeys(),
        private DiffPaths $paths = new DiffPaths(),
    ) {
    }

    // The recorded findings of earlier rounds whose missing-caller claim a decision of the task moves to a successor it names by number, while the diff adds no production caller of the symbol (docs/architecture/review-flow.md#scope-a-decision-moves-to-a-successor).
    /**
     * @param list<Finding> $recorded
     *
     * @return list<Finding>
     */
    public function outOfScope(ChangeUnderReview $change, array $recorded): array
    {
        $decisions = $this->successorDecisionsIn($change->task);
        $added = $this->productionLinesAddedIn($change->diff);

        return array_values(array_filter($recorded, fn (Finding $finding): bool => $this->staysOutOfScope($finding, $decisions, $added)));
    }

    // A P3, never dropped, because the claim stays a follow-up for the successor; before the guards and before the verdict is stored, so the read and cut-input guards, the panel and the ledger count the same severities.
    public function lowered(ReviewBrief $brief, Verdict $verdict): Verdict
    {
        $claims = array_values(array_filter(array_map($this->keys->missingCallerClaimOf(...), $brief->scoped)));

        if ([] === $claims) {
            return $verdict;
        }

        $closed = $this->openIdsRepeatedAsMoved($brief, $verdict, $claims);
        $findings = array_map(fn (Finding $finding): Finding => $this->asFollowUp($finding, $claims, $closed), $verdict->findings);

        return $verdict->withFindings($findings)->withResolved([...$verdict->resolved, ...array_map(static fn (string $id): ResolvedFinding => new ResolvedFinding($id), $closed)]);
    }

    // Resolved and started again as a P3, because the ledger keeps the severity an open finding was first stored with, and the counted vote reads the ledger's. Not an id the verdict also resolves, so the id check still refuses the contradiction, and never an id that was not open, which the id check refuses as well.
    /**
     * @param list<string> $claims
     *
     * @return list<string>
     */
    private function openIdsRepeatedAsMoved(ReviewBrief $brief, Verdict $verdict, array $claims): array
    {
        $open = array_map(static fn (Finding $finding): string => $finding->id, $brief->open);
        $resolved = array_map(static fn (ResolvedFinding $finding): string => $finding->id, $verdict->resolved);
        $repeated = array_filter($verdict->findings, fn (Finding $finding): bool => $finding->repeat && in_array($this->keys->missingCallerClaimOf($finding), $claims, true));
        $ids = array_map(static fn (Finding $finding): string => $finding->id, $repeated);

        return array_values(array_unique(array_diff(array_intersect($ids, $open), $resolved)));
    }

    /**
     * @param list<string> $claims
     * @param list<string> $closed
     */
    private function asFollowUp(Finding $finding, array $claims, array $closed): Finding
    {
        if (!in_array($this->keys->missingCallerClaimOf($finding), $claims, true)) {
            return $finding;
        }

        $lowered = $finding->withSeverity(Severity::P3);

        return $finding->repeat && in_array($finding->id, $closed, true) ? $lowered->asNewFinding() : $lowered;
    }

    // Each item of every Decisions section that names an issue by number, because a decision that names no successor moves nothing.
    /**
     * @return list<string>
     */
    private function successorDecisionsIn(string $task): array
    {
        $items = [];

        foreach ($this->decisionSectionsIn($task) as $section) {
            $split = preg_split(self::ITEM_START, $section);
            $items = [...$items, ...array_filter(false === $split ? [] : $split, static fn (string $item): bool => 1 === preg_match(self::SUCCESSOR, $item))];
        }

        return array_values($items);
    }

    /**
     * @return list<string>
     */
    private function decisionSectionsIn(string $task): array
    {
        preg_match_all(self::DECISIONS_HEADING, $task, $headings, PREG_OFFSET_CAPTURE);

        return array_map(static function (array $heading) use ($task): string {
            $body = preg_split(self::HEADING, substr($task, $heading[1] + strlen($heading[0])), 2);

            return false === $body ? '' : $body[0];
        }, $headings[0]);
    }

    // Lines of files outside tests and docs, because a caller there is no production caller; a file whose path the diff does not name counts, so an unreadable header never keeps the exception alive.
    /**
     * @return list<string>
     */
    private function productionLinesAddedIn(string $diff): array
    {
        $files = preg_split('~^(?=diff --git )~m', $diff);
        $lines = [];

        foreach (false === $files ? [] : $files as $file) {
            $path = array_last($this->paths->in($file));
            $lines = [...$lines, ...(null !== $path && 1 === preg_match(self::TEST_OR_DOCS, $path) ? [] : $this->addedLinesOf($file))];
        }

        return $lines;
    }

    // Only lines after the first hunk header, because the file header's "+++" line is no added line.
    /**
     * @return list<string>
     */
    private function addedLinesOf(string $file): array
    {
        $hunks = preg_split('~^(?=@@)~m', $file, 2);
        $body = false === $hunks || !isset($hunks[1]) ? '' : $hunks[1];
        $added = array_filter(explode("\n", $body), static fn (string $line): bool => str_starts_with($line, '+'));

        return array_values(array_map(static fn (string $line): string => substr($line, 1), $added));
    }

    /**
     * @param list<string> $decisions
     * @param list<string> $added
     */
    private function staysOutOfScope(Finding $finding, array $decisions, array $added): bool
    {
        $name = $this->keys->calledNameOf($finding);

        if (null === $name) {
            return false;
        }

        $word = sprintf(self::WORD, preg_quote($name, '/'));

        return array_any($decisions, static fn (string $decision): bool => 1 === preg_match($word, $decision))
            && !array_any($added, fn (string $line): bool => $this->calls($line, $name, $word));
    }

    // Any mention outside a comment or the declaration counts as a caller, because a call written in another form must end the exception rather than keep it.
    private function calls(string $line, string $name, string $word): bool
    {
        return 1 !== preg_match(self::COMMENT, $line)
            && 1 === preg_match($word, $line)
            && 1 !== preg_match(sprintf(self::DECLARATION, preg_quote($name, '/')), $line);
    }
}
