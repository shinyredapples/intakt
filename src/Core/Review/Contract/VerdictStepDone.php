<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

// Excluded because the PHPStan rule intakt.flagParameter accepts the boolean `fallback` only as data a readonly value object marked #[Exclude] stores.
#[Exclude]
final readonly class VerdictStepDone
{
    /**
     * @param list<VerdictStepDoneFinding> $findings
     * @param list<DroppedFinding>         $dropped
     * @param array<string, Decision>      $votes
     */
    public function __construct(
        public string $round,
        public FindingIds $act,
        public FindingIds $followUps,
        public array $findings,
        // Empty by default, because a judge_done row written before drop reasons were recorded holds no dropped findings.
        public array $dropped = [],
        // Empty by default, because a judge_done row written before the verdict step named causes links no findings.
        public SameCause $sameCause = new SameCause(),
        // Each reviewer's vote as the quorum counts it, by reviewer id, so the console, the loop and the review page decide one outcome; empty by default, because a judge_done row written before votes were counted holds none.
        public array $votes = [],
        // Each P1 finding's key by finding id, null for one that gets none, so a later round can tell the same finding on unchanged files; empty by default, because a judge_done row written before keys were recorded holds none.
        public P1Keys $p1Keys = new P1Keys(),
        // True when the fallback for an answer that cannot be read stood in for the verdict step (it acts on every P1 and P2 and marks no P3), so the dashboard counts no fallback's marks as the verdict step's calls; null on a row written before it was recorded.
        public ?bool $fallback = null,
        // The model path by default, because before plain code ended the step every judge_done row with findings came from a model call.
        public VerdictPath $path = VerdictPath::Model,
        // The P2s a split approval left open, so the pull request text names them; empty by default, because a judge_done row written before split approvals were counted holds none.
        public FindingIds $openP2s = new FindingIds(),
        // What the round budget decided for a rejection at the budget, so the build and the merge read one route; null while heads are left, for any other outcome, and on a row written before the budget was applied. Left out of the row when null, so a release that cannot read it sees every row it wrote unchanged.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?BudgetOutcome $budget = null,
        // The round whose decision this one keeps, because its head only merged main into that round's head; such a round is no new reviewed head and no new review cycle. Null for a round that judged its head itself, and left out of the row then, as the budget is.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?string $keptFrom = null,
    ) {
    }

    // The same decision for a later round that kept its verdicts. Without the P1 keys, because a finding that was only carried along did not come back.
    /**
     * @param array<string, Decision> $votes
     */
    public function keptIn(string $round, array $votes): self
    {
        return clone ($this, ['round' => $round, 'votes' => $votes, 'p1Keys' => new P1Keys(), 'keptFrom' => $this->round]);
    }
}
