<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The round's votes as the quorum counts them, with the P2s a split approval leaves open, so the judge step records both together and every reader decides one outcome; a value built per round, not a service.
#[Exclude]
final readonly class CountedVotes
{
    private const int FIRST_REVIEWED_HEAD_UNDER_THE_SPLIT = 2;

    /**
     * @param array<string, Decision> $votes by reviewer id
     */
    public function __construct(
        public array $votes,
        public FindingIds $openP2s = new FindingIds(),
    ) {
    }

    // From the second reviewed head, one Code reviewer's changes of untagged P2 and P3 findings only, beside a Code reviewer that approved and no other Code vote short of approval, counts as approval and leaves its P2s open (docs/design/05-architecture/07-reviews.md, review convergence); a repeated round on the first head never converges this way.
    /**
     * @param array<string, ?Verdict> $codeVerdicts each Code reviewer's verdict as given, by reviewer id, null for one without a verdict
     * @param list<Finding>           $actList
     */
    public function withSplitApproval(int $reviewedHead, array $codeVerdicts, array $actList): self
    {
        $dissenters = array_keys(array_filter($this->votes, static fn (Decision $vote, string $id): bool => array_key_exists($id, $codeVerdicts) && Decision::Approve !== $vote, ARRAY_FILTER_USE_BOTH));
        $dissenter = 1 === count($dissenters) ? $dissenters[0] : null;

        if ($reviewedHead < self::FIRST_REVIEWED_HEAD_UNDER_THE_SPLIT
            || null === $dissenter
            || !$this->everyCodeReviewerVoted($codeVerdicts)
            || !$this->asksOnlyForUntaggedP2OrP3($dissenter, $codeVerdicts[$dissenter])
            || !$this->anotherApproved($dissenter, $codeVerdicts)
            || !$this->onlyUntaggedP2OrP3($actList)) {
            return $this;
        }

        $open = array_filter($actList, static fn (Finding $finding): bool => Severity::P2 === $finding->severity);

        return new self([...$this->votes, $dissenter => Decision::Approve], new FindingIds(...array_map(static fn (Finding $finding): string => $finding->id, array_values($open))));
    }

    // A Code reviewer without a counted vote failed or never answered, and a vote that is missing can never help a quorum.
    /**
     * @param array<string, ?Verdict> $codeVerdicts
     */
    private function everyCodeReviewerVoted(array $codeVerdicts): bool
    {
        return array_all(array_keys($codeVerdicts), fn (string $id): bool => array_key_exists($id, $this->votes));
    }

    // Changes as counted, so a vote the judge left blocked (a finding it never marked, a failed review) never converges.
    private function asksOnlyForUntaggedP2OrP3(string $dissenter, ?Verdict $given): bool
    {
        return Decision::Changes === $this->votes[$dissenter] && $given instanceof Verdict && Decision::Changes === $given->verdict && $this->onlyUntaggedP2OrP3($given->findings);
    }

    // An approval as given, never a changes verdict of P3s counted as one, so the split needs a reviewer that approved the head outright and passed every check an approval meets.
    /**
     * @param array<string, ?Verdict> $codeVerdicts
     */
    private function anotherApproved(string $dissenter, array $codeVerdicts): bool
    {
        return array_any($codeVerdicts, static fn (?Verdict $given, string $id): bool => $id !== $dissenter && Decision::Approve === $given?->verdict);
    }

    /**
     * @param list<Finding> $findings
     */
    private function onlyUntaggedP2OrP3(array $findings): bool
    {
        return array_all($findings, static fn (Finding $finding): bool => Severity::P1 !== $finding->severity && !$finding->isTagged());
    }
}
