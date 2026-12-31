<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\DecidedFindings;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\DroppedFinding;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FollowUp;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The vote a reviewer's verdict counts as for the quorum, so a round that ends as changes always names what to change (issue #1860, D4); a value built per round, not a service.
#[Exclude]
final readonly class CountedVote
{
    /** @var list<string> */
    private array $setAsideIds;

    /** @var list<string> */
    private array $actIds;

    /** @var list<DroppedFinding> */
    private array $refuted;

    // The reported findings are under the ledger's ids, because the judge's lists name those; the earlier ids are the ones the ledger gave before the round, of open and closed findings, the only ids a repeat can name.
    /**
     * @param list<Finding> $reported
     * @param list<string>  $earlierIds
     */
    public function __construct(
        private array $reported,
        private array $earlierIds,
        DecidedFindings $judged,
    ) {
        $this->setAsideIds = array_map(static fn (Finding $finding): string => $finding->id, [
            ...array_map(static fn (FollowUp $followUp): Finding => $followUp->finding, $judged->followUps),
            ...$judged->rejected,
        ]);
        $this->actIds = array_map(static fn (Finding $finding): string => $finding->id, $judged->actList);
        $this->refuted = array_values(array_filter($judged->dropped, static fn (DroppedFinding $dropped): bool => $dropped->isRefuted()));
    }

    // A changes verdict counts as changes only with a finding on the act list, as approval when each of its findings is either a P3, or one about an unchanged line, that the judge deferred or rejected, or a claim the head's declaration refuted, and otherwise as blocked, because the builder would be sent back with nothing to act on; a changes verdict without findings, which the vendor already refuses, counts as given.
    public function of(Verdict $verdict): Decision
    {
        if (Decision::Changes !== $verdict->verdict) {
            return $verdict->verdict;
        }

        // Blocked, because the ledger records no finding of a failed review, so its changes vote could only send the builder back with nothing to act on; a model can name a reserved id itself.
        if ($verdict->isFailedReview()) {
            return Decision::Blocked;
        }

        if ([] === $verdict->findings) {
            return $verdict->verdict;
        }

        $matches = array_map($this->reportedAs(...), $verdict->findings);
        $all = array_merge([], ...$matches);

        return match (true) {
            array_any($all, fn (Finding $reported): bool => in_array($reported->id, $this->actIds, true)) => Decision::Changes,
            array_all($verdict->findings, fn (Finding $finding, int $at): bool => $this->isSetAside($finding, $matches[$at], $verdict->proof())) => Decision::Approve,
            default => Decision::Blocked,
        };
    }

    // A repeat of an earlier id by that id alone, because the ledger keeps it under that id; a new finding by every field the ledger keeps except its id and the repeat flag (severity, file, line, symbol, text, requirement, fixable_by, regression, gate_gap, evidence by its probe and output, and the search target by its kind and value), because the ledger gives it an id of its own (the stored verdict already holds the severity the goalpost rule left it), so another reviewer's finding differing in any kept field never counts for this one. The ledger does not record which reviewer reported which id, so two reports alike in every kept field both match, and every match stays in view so no act mark is missed.
    /**
     * @return list<Finding>
     */
    private function reportedAs(Finding $finding): array
    {
        if ($finding->repeat && in_array($finding->id, $this->earlierIds, true)) {
            return array_values(array_filter($this->reported, static fn (Finding $reported): bool => $finding->id === $reported->id));
        }

        return array_values(array_filter($this->reported, static fn (Finding $reported): bool => $finding->severity === $reported->severity
            && $finding->file === $reported->file
            && $finding->line === $reported->line
            && $finding->symbol === $reported->symbol
            && $finding->text === $reported->text
            && $finding->requirement === $reported->requirement
            && $finding->fixable_by === $reported->fixable_by
            && $finding->regression === $reported->regression
            && $finding->gate_gap === $reported->gate_gap
            && $finding->evidence?->probe === $reported->evidence?->probe
            && $finding->evidence?->output === $reported->evidence?->output
            && $finding->search_target?->kind === $reported->search_target?->kind
            && $finding->search_target?->value === $reported->search_target?->value));
    }

    // By the judge's own defer or reject mark, or by the head's declaration of the name the finding says is missing, because a finding the quote check dropped was never judged and a judge answer that could not be read marks nothing, and neither may turn a changes verdict into an approval; the mark from the ledger's finding, because its severity is the one the judge and the act list go by. A P1 or P2 is set aside only as one about an unchanged line, and only for a verdict with an approval's proof, because a reviewer that read nothing or cut input must never count as approving (a P3-only verdict without one was refused already).
    /**
     * @param list<Finding> $matches
     */
    private function isSetAside(Finding $finding, array $matches, ?ApprovalProof $proof): bool
    {
        return [] !== $matches && array_all($matches, fn (Finding $reported): bool => (in_array($reported->id, $this->setAsideIds, true) && (Severity::P3 === $reported->severity || $proof instanceof ApprovalProof)) || $this->isRefutedFor($finding, $reported));
    }

    // Only for the reviewer whose finding it is, by the same text, the same search target and the same cited file as the refuted one, because another reviewer repeating the id may claim something the declaration does not disprove, and the cited file's namespace and imports decide which name a target resolves to.
    private function isRefutedFor(Finding $finding, Finding $reported): bool
    {
        return array_any($this->refuted, static fn (DroppedFinding $refuted): bool => $refuted->id === $reported->id
            && $refuted->text === $finding->text
            && $refuted->file === $finding->file
            && $reported->text === $finding->text
            && $reported->file === $finding->file
            && $finding->search_target?->kind === $reported->search_target?->kind
            && $finding->search_target?->value === $reported->search_target?->value);
    }
}
