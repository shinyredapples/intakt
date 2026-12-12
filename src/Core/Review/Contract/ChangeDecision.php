<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Decided from the verdicts and the policy alone, because a model's prose must never decide an outcome; in the contract, because the dashboard shows the same outcome from the ledger.
final readonly class ChangeDecision
{
    // The quorum counts the code lane only and every docs vote must approve on top, so the Technical writer blocks like a Code reviewer but its approval never stands in for one.
    /**
     * @param list<PanelVerdict> $votes
     */
    public function of(QuorumPolicy $quorum, array $votes): Decision
    {
        $code = array_values(array_filter($votes, static fn (PanelVerdict $vote): bool => ReviewLane::Code === $vote->lane));
        $docs = array_filter($votes, static fn (PanelVerdict $vote): bool => ReviewLane::Docs === $vote->lane);

        if ($quorum->isMet($code) && array_all($docs, static fn (PanelVerdict $vote): bool => $vote->approves())) {
            return Decision::Approve;
        }

        return array_any($votes, static fn (PanelVerdict $vote): bool => Decision::Changes === $vote->verdict->verdict) ? Decision::Changes : Decision::Blocked;
    }

    // The loop reads an open P1 as changes whatever the JSON says, so an approval whose act list holds one is published as changes; one rule for the published verdict and the round budget, so both see the same rejection.
    /**
     * @param list<Finding> $actList
     */
    public function published(Decision $decision, array $actList): Decision
    {
        $openP1 = array_any($actList, static fn (Finding $finding): bool => Severity::P1 === $finding->severity);

        return Decision::Approve === $decision && $openP1 ? Decision::Changes : $decision;
    }
}
