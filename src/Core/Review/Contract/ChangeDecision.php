<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ai\Contract\Tier;

// Decided from the verdicts and the policy alone, because a model's prose must never decide an outcome; in the contract, because the dashboard and the task report decide the same outcome from the ledger.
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
     * @param list<Finding>|list<VerdictStepDoneFinding> $actList
     */
    public function published(Decision $decision, array $actList): Decision
    {
        $openP1 = array_any($actList, static fn (Finding|VerdictStepDoneFinding $finding): bool => Severity::P1 === $finding->severity);

        return Decision::Approve === $decision && $openP1 ? Decision::Changes : $decision;
    }

    // A reviewer without a verdict votes as blocked, so a failed review can never help a quorum; a verdict counts as the judge step counted it, and as it was given when that step counted no vote for it (a round judged before votes were counted).
    public function voteOf(?Decision $given, ?Decision $counted): Decision
    {
        return $given instanceof Decision ? $counted ?? $given : Decision::Blocked;
    }

    // Blocked for a reviewer of the round that left no vote at all, because it too must not help a quorum.
    /**
     * @param list<PanelVerdict> $votes
     *
     * @return list<PanelVerdict>
     */
    public function withSilentReviewers(array $votes, int $reviewers): array
    {
        $silent = array_fill(0, max(0, $reviewers - count($votes)), new PanelVerdict(Tier::Standard, new Verdict(Decision::Blocked, [], [], [])));

        return [...$votes, ...$silent];
    }

    // Here, because a reader of the ledger must keep no rule of its own for what a round published; null without a recorded quorum, because a policy must never be guessed.
    /**
     * @param array<string, VerdictReceived> $verdicts
     */
    public function publishedFromRows(ReviewStarted $started, array $verdicts, VerdictStepDone $judged): ?Decision
    {
        if (!$started->quorum instanceof QuorumPolicy) {
            return null;
        }

        $votes = array_map(fn (VerdictReceived $verdict): PanelVerdict => new PanelVerdict($verdict->tier, new Verdict($this->voteOf($verdict->decision, $judged->votes[$verdict->reviewer] ?? null), [], [], []), ReviewLane::ofRole($verdict->role)), array_values($verdicts));
        $actList = array_values(array_filter($judged->findings, static fn (VerdictStepDoneFinding $finding): bool => $judged->act->contains($finding->id)));

        return $this->published($this->of($started->quorum, $this->withSilentReviewers($votes, $started->reviewers)), $actList);
    }
}
