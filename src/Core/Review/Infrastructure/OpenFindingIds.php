<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\ResolvedFinding;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Contract\VerdictUnreadableStage;
use Intakt\Core\Review\Domain\GoalpostRule;

// Plain code checks the ids, because only the request knows which findings the ledger holds, open or closed; an id the reviewer invented would otherwise close or revive a finding that never existed. One home for the reviewer in the app's own process and the one in a review job.
final readonly class OpenFindingIds
{
    // A capital letter and a short number, because FindingLedger numbers its findings that way and such an id is too short to hold a key.
    private const string LEDGER_ID = '/^[A-Z]\d{1,9}$/';

    public function __construct(
        private ScopedFindings $scoped = new ScopedFindings(),
    ) {
    }

    // Refused like unreadable output, because a counted vote under a reserved id would send the head back with findings the ledger drops; key-safe, because only Intakt's own ids are named.
    /**
     * @throws VerdictUnreadable
     */
    public function refuseClaimedFailureIds(Verdict $verdict): void
    {
        $claimed = [...$verdict->claimedFailureIds()];

        if ([] !== $claimed) {
            throw VerdictUnreadable::becauseKeySafe(sprintf('the verdict names finding ids reserved for failed reviews: %s.', implode(', ', $claimed)));
        }
    }

    // Lowered here as the round lowers it before storing, because the cut-input guard and the vendor's read guard refuse what can count as approval, and a P2 the goalpost rule or the accepted scope turns into a P3 can.
    public function asTheRoundCounts(ReviewBrief $brief, Verdict $verdict): Verdict
    {
        return $this->scoped->counted($brief, $verdict, new GoalpostRule());
    }

    // A closed id is one the ledger gave, so it is no reason to refuse the verdict (#6279): resolving it again changes nothing, and a repeat of it opens the finding again, because a reviewer that still sees the problem must not be silenced by another one's resolution.
    /**
     * @throws VerdictUnreadable
     */
    public function checkedAgainst(ReviewBrief $brief, Verdict $verdict): Verdict
    {
        $issued = $this->idsOf($brief->earlier());
        $repeated = $this->idsOf(array_filter($verdict->findings, static fn (Finding $finding): bool => $finding->repeat));
        $resolved = array_map(static fn (ResolvedFinding $resolved): string => $resolved->id, $verdict->resolved);
        $unknown = array_unique([...array_diff($resolved, $issued), ...array_diff($repeated, $issued)]);

        if ([] !== $unknown) {
            throw $this->unknownIds($unknown);
        }

        // Refused, because the ledger cannot tell which of the two the reviewer meant; key-safe, because every id named here is one the ledger gave.
        $contradicted = array_unique(array_intersect($resolved, $repeated));

        return [] === $contradicted ? $this->resolvingOnlyOpen($brief, $verdict) : throw VerdictUnreadable::becauseKeySafe(sprintf('the verdict marks ids both resolved and repeat: %s.', implode(', ', $contradicted)));
    }

    /**
     * @param array<Finding> $findings
     *
     * @return list<string>
     */
    private function idsOf(array $findings): array
    {
        return array_values(array_map(static fn (Finding $finding): string => $finding->id, $findings));
    }

    // The ids are the model's own text, so they are recorded only when each has the short shape of a ledger id, which leaves no room for a key; otherwise only the stage is.
    /**
     * @param array<string> $unknown
     */
    private function unknownIds(array $unknown): VerdictUnreadable
    {
        $reason = sprintf('the verdict names ids that were not open: %s.', implode(', ', $unknown));

        return [] === preg_grep(self::LEDGER_ID, $unknown, PREG_GREP_INVERT) ? VerdictUnreadable::becauseKeySafe($reason) : VerdictUnreadable::because($reason, VerdictUnreadableStage::NotLedgerIds);
    }

    // Dropped and not passed on, because the round would otherwise record a finding as resolved by a reviewer that found it closed already.
    private function resolvingOnlyOpen(ReviewBrief $brief, Verdict $verdict): Verdict
    {
        $open = $this->idsOf($brief->open);

        return $verdict->withResolved(array_values(array_filter($verdict->resolved, static fn (ResolvedFinding $resolved): bool => in_array($resolved->id, $open, true))));
    }
}
