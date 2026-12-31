<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\HandBack\Contract\HeadCheckResult;

// Its own value, because a reviewer is always told the change and the open findings together and the request stays at three parts.
final readonly class ReviewBrief
{
    /**
     * @param list<Finding>                    $open
     * @param array<string, EscalationVerdict> $escalations
     * @param list<Finding>                    $scoped
     * @param list<Finding>                    $backInScope
     * @param list<Finding>                    $closed
     */
    public function __construct(
        public ChangeUnderReview $change,
        public array $open,
        // The round's number, because from the second round on the goalpost rule lowers severities, and the guards that refuse an approval must see a verdict as the round will count it; required, so no caller can leave the rule unapplied by leaving it out.
        public int $round,
        // By finding id, the kept escalation verdict of each open finding an earlier round escalated, because the reviewer that holds a rejected finding re-reviews it with the escalation's reasons.
        public array $escalations = [],
        // The gating check's result of the exact head under review, because a reviewer told what the check already proved does not run it again; none for a head with no recorded check.
        public ?HeadCheckResult $check = null,
        // The findings of earlier rounds whose missing-caller claim the task's decisions move to a named successor while the diff adds no caller, because both reviewer paths lower a repeat of one before the guards, and the round before it stores the verdict; none on the first round.
        public array $scoped = [],
        // The P3 claims, open or closed, the scope lowered when the ledger first recorded them and no longer holds, because a repeat the goalpost rule would hold at the P3 the scope gave it must count at the reviewer's severity again once the scope ended; none on the first round.
        public array $backInScope = [],
        // The reviewer's own last review of the change when the change's diff is only the delta from that review's head, because the reviewer must be told what it is shown and what it said before; none when it is shown the whole diff.
        public ?ScopedReReview $since = null,
        // The findings of earlier rounds that were closed when the round began, under their ledger ids, because a reviewer that missed the round in which another one closed a finding still knows its id: naming it is no invented id; none on the first round.
        public array $closed = [],
        // For the code lane alone, because its class is of the protected part of the whole change, also when the brief's diff is a delta; none for a change without protected paths.
        public ?ProtectedPart $protected = null,
    ) {
    }

    public function countingOnlyAClassOfWhatItShows(Verdict $verdict, PromptCut $cut): Verdict
    {
        return $this->showsWhatTheClassIsOf($cut) ? $verdict : $verdict->withoutReassuringClass();
    }

    // Open and closed alike, because a repeat of either keeps what the ledger holds under its id: its severity, its tags and its owner routing.
    /**
     * @return list<Finding>
     */
    public function earlier(): array
    {
        return [...$this->open, ...$this->closed];
    }

    // Without a diff of the protected part only a whole diff shown uncut holds what the change does to protected paths, because a part of paths alone, or of paths nobody could read, shows none of it, and the change may be recorded as handed over after a brief without a part was built.
    private function showsWhatTheClassIsOf(PromptCut $cut): bool
    {
        if (true === $this->protected?->isTooLongToShow($cut)) {
            return false;
        }

        return null !== $this->protected?->diff || (!$this->since instanceof ScopedReReview && !$cut->cuts($this->change->diff));
    }
}
