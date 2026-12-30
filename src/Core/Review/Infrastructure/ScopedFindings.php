<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\ResolvedFinding;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\GoalpostRule;
use Intakt\Core\Review\Domain\TrackedFinding;

// Plain code keeps a missing-caller claim the task's decisions move to a named successor from blocking a new head, because a prompt alone lets every reviewer raise it again under a new id at a new line; read from the task and the diff of each round, so nothing new is stored and a changed boundary ends it at once.
final readonly class ScopedFindings
{
    public function __construct(
        private MissingCallerClaims $claims = new MissingCallerClaims(),
        private SuccessorDecisions $decisions = new SuccessorDecisions(),
        private ProductionCallers $callers = new ProductionCallers(),
        private UntouchedAfterApproval $untouched = new UntouchedAfterApproval(),
    ) {
    }

    // Worked out again on every round, because a head that adds the caller, or a task that drops or changes the successor's number since the previous round, must end the exception at once (docs/architecture/review-flow.md#a-repeated-claim-on-a-new-head).
    /**
     * @param list<Finding> $recorded
     *
     * @return list<Finding>
     */
    public function outOfScope(ChangeUnderReview $change, array $recorded, ?ChangeUnderReview $previous = null): array
    {
        return array_values(array_filter($recorded, fn (Finding $finding): bool => $this->staysOutOfScope($finding, $change, $previous)));
    }

    // The latest stored round before the given number (by default the latest of all), because the successor a decision named there is the boundary the reviewers last saw.
    /**
     * @param array<int, ChangeUnderReview> $earlier
     */
    public function previousOf(array $earlier, int $round = PHP_INT_MAX): ?ChangeUnderReview
    {
        $before = array_filter(array_keys($earlier), static fn (int $number): bool => $number < $round);

        return [] === $before ? null : $earlier[max($before)];
    }

    // The ids of the round's P3 findings that repeat a claim outOfScope() holds, because plain code marks them defer before the act list is built: a verdict step that marked one act would send the builder back for work the decisions moved to the successor.
    /**
     * @param list<Finding> $scoped
     * @param list<Finding> $findings
     *
     * @return list<string>
     */
    public function movedClaimIdsOf(array $scoped, array $findings): array
    {
        $claims = $this->keysOf($scoped);
        $moved = array_filter($findings, fn (Finding $finding): bool => Severity::P3 === $finding->severity && in_array($this->claims->keyOf($finding), $claims, true));

        return array_values(array_map(static fn (Finding $finding): string => $finding->id, $moved));
    }

    // The P3 claims the scope held at P3 when the ledger first recorded them and no longer holds now, worked out from the rounds stored before this one, because the ledger keeps only the lowered severity and a P3 a reviewer gave by itself must keep it. Closed ones too, because a repeat opens a closed finding again and the lowered severity must not come back with it.
    /**
     * @param list<TrackedFinding>          $recorded
     * @param array<int, ChangeUnderReview> $earlier
     *
     * @return list<Finding>
     */
    public function backInScope(ChangeUnderReview $change, array $recorded, array $earlier): array
    {
        $previous = $this->previousOf($earlier);
        $ended = array_filter($recorded, fn (TrackedFinding $tracked): bool => Severity::P3 === $tracked->latest->severity
            && null !== $this->claims->keyOf($tracked->latest)
            && !$this->staysOutOfScope($tracked->latest, $change, $previous)
            && $this->wasLoweredWhenFirstRecorded($tracked, $recorded, $earlier));

        return array_values(array_map(static fn (TrackedFinding $tracked): Finding => $tracked->latest->withId($tracked->id), $ended));
    }

    // A P3, never dropped, because the claim stays a follow-up for the successor; before the read and cut-input guards and before the verdict is stored, so the guards, the panel and the ledger count the same severities. A re-review after the reviewer's own approval is lowered here too, for the same reason.
    public function counted(ReviewBrief $brief, Verdict $answer, GoalpostRule $goalposts): Verdict
    {
        return $this->untouched->applyTo($brief, $this->lowered($brief, $goalposts->applyToVerdict($brief->round, $this->restored($brief, $answer), $brief->earlier())));
    }

    // Only while the successors equal the ones the previous round's decisions named, when it named any, because a decision that names another issue is a changed boundary (decision 2 of #4991); a previous round that named none lets the decision added since hold.
    private function staysOutOfScope(Finding $finding, ChangeUnderReview $change, ?ChangeUnderReview $previous): bool
    {
        $symbol = $this->claims->qualifiedSymbolOf($finding);
        $name = $this->claims->calledNameOf($finding);

        if (null === $symbol || null === $name) {
            return false;
        }

        $successors = $this->sorted($this->decisions->successorsOf($change->task, $symbol));
        $before = $previous instanceof ChangeUnderReview ? $this->sorted($this->decisions->successorsOf($previous->task, $symbol)) : [];

        return [] !== $successors
            && ([] === $before || $before === $successors)
            && !$this->callers->addedFor($change->diff, $name);
    }

    /**
     * @param list<int> $numbers
     *
     * @return list<int>
     */
    private function sorted(array $numbers): array
    {
        sort($numbers);

        return $numbers;
    }

    // As the round that first recorded it would have lowered it: a claim of the same key recorded before that round and out of scope on that round's task and diff; a round no longer stored lowered nothing, so the P3 stays. A P3 the reviewer gave on a round the scope also held is read as lowered, because nothing is stored to tell the two apart and erring that way only lets the claim block again once the scope ended (maintainer decision on #4991).
    /**
     * @param list<TrackedFinding>          $recorded
     * @param array<int, ChangeUnderReview> $earlier
     */
    private function wasLoweredWhenFirstRecorded(TrackedFinding $tracked, array $recorded, array $earlier): bool
    {
        $first = $tracked->firstRound();

        if (!isset($earlier[$first])) {
            return false;
        }

        $before = array_map(static fn (TrackedFinding $other): Finding => $other->latest, array_filter($recorded, static fn (TrackedFinding $other): bool => $other->firstRound() < $first));

        return in_array($this->claims->keyOf($tracked->latest), $this->keysOf($this->outOfScope($earlier[$first], array_values($before), $this->previousOf($earlier, $first))), true);
    }

    // A repeat of a claim the scope once held at P3 starts again under a new id at the reviewer's severity once the scope ended, because the goalpost rule and the ledger keep a finding's first severity. Only a finding of the brief's backInScope, so a claim a reviewer graded P3 by itself still keeps it.
    private function restored(ReviewBrief $brief, Verdict $answer): Verdict
    {
        $earlier = array_intersect_key($this->earlierById($brief), array_column(array_map(static fn (Finding $finding): array => [$finding->id, true], $brief->backInScope), 1, 0));
        $ended = array_filter($answer->findings, fn (Finding $finding): bool => Severity::P3 !== $finding->severity
            && $this->repeatsEarlierClaim($finding, $earlier, $this->keysOf($earlier)));

        return $this->startedAgain($brief, $answer, array_map(static fn (Finding $finding): string => $finding->id, $ended));
    }

    private function lowered(ReviewBrief $brief, Verdict $verdict): Verdict
    {
        $claims = $this->keysOf($brief->scoped);

        if ([] === $claims) {
            return $verdict;
        }

        $earlier = $this->earlierById($brief);
        $moved = fn (Finding $finding): bool => $finding->repeat && isset($earlier[$finding->id]) ? $this->repeatsEarlierClaim($finding, $earlier, $claims) : in_array($this->claims->keyOf($finding), $claims, true);
        $lowered = $verdict->withFindings(array_map(static fn (Finding $finding): Finding => $moved($finding) ? $finding->withSeverity(Severity::P3) : $finding, $verdict->findings));
        // Only a finding stored at a blocking severity, because one already held at P3 counts as a follow-up under its own id.
        $repeats = array_filter($verdict->findings, static fn (Finding $finding): bool => $finding->repeat && isset($earlier[$finding->id]) && Severity::P3 !== $earlier[$finding->id]->severity && $moved($finding));

        return $this->startedAgain($brief, $lowered, array_map(static fn (Finding $finding): string => $finding->id, $repeats));
    }

    /**
     * @return array<string, Finding>
     */
    private function earlierById(ReviewBrief $brief): array
    {
        return array_column(array_map(static fn (Finding $finding): array => [$finding->id, $finding], $brief->earlier()), 1, 0);
    }

    /**
     * @param array<Finding> $findings
     *
     * @return list<string>
     */
    private function keysOf(array $findings): array
    {
        return array_values(array_filter(array_map($this->claims->keyOf(...), $findings), static fn (?string $claim): bool => null !== $claim));
    }

    // Only under the same claim as the earlier finding of that id, because a reviewer that repeats a defect's id with a moved claim's words must not close the defect.
    /**
     * @param array<string, Finding> $earlier
     * @param list<string>           $claims
     */
    private function repeatsEarlierClaim(Finding $finding, array $earlier, array $claims): bool
    {
        $key = $this->claims->keyOf($finding);

        return $finding->repeat
            && isset($earlier[$finding->id])
            && null !== $key
            && $key === $this->claims->keyOf($earlier[$finding->id])
            && in_array($key, $claims, true);
    }

    // Resolved and started again as a new finding, because the ledger keeps the severity a finding was first stored with, and the counted vote reads the ledger's; a closed one is only started again, because it needs no resolution. Not an id the verdict also resolves, so the id check still refuses the contradiction.
    /**
     * @param array<string> $ids
     */
    private function startedAgain(ReviewBrief $brief, Verdict $verdict, array $ids): Verdict
    {
        $resolved = array_map(static fn (ResolvedFinding $finding): string => $finding->id, $verdict->resolved);
        $restarted = array_values(array_unique(array_diff($ids, $resolved)));

        if ([] === $restarted) {
            return $verdict;
        }

        $findings = array_map(static fn (Finding $finding): Finding => $finding->repeat && in_array($finding->id, $restarted, true) ? $finding->asNewFinding() : $finding, $verdict->findings);
        $open = array_map(static fn (Finding $finding): string => $finding->id, $brief->open);

        return $verdict->withFindings($findings)->withResolved([...$verdict->resolved, ...array_map(static fn (string $id): ResolvedFinding => new ResolvedFinding($id), array_values(array_intersect($restarted, $open)))]);
    }
}
