<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Git\Contract\CleanMainMerges;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\RecordedIdentityMalformed;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\Standing;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\TrackedFinding;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Plugin\Forge\Contract\HeadMove;
use Intakt\Plugin\Forge\Contract\HeadMoveKind;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Symfony\Component\Process\Exception\ExceptionInterface;

// The reviews a clean merge of main keeps, because git added nothing to the reviewed change that a reviewer could judge: docs/design/05-architecture/08-merge.md
final readonly class KeptReviews
{
    public function __construct(
        private ReviewRounds $rounds,
        private StoredVerdicts $verdicts,
        private RoundLedgerReading $ledger,
        private SettledHeads $settled,
        private CleanMainMerges $merges = new CleanMainMerges(),
    ) {
    }

    // The newest judged round of the head main was merged into, or null when the head is another kind of push, when the task, the check command or the panel changed since, or when this head was judged already: a second review of one head is asked for on purpose. Null while anything newer stands against that round. Null too while the head of any judged round of the change cannot be read, because that round may be the one that counts.
    public function keptBy(ReviewRound $round): ?ReviewRound
    {
        try {
            return $this->standingBefore($round, $round->identity());
        } catch (RecordedIdentityMalformed) {
            return null;
        }
    }

    public function reviewFor(RoundReviewer $reviewer): ?VendorReview
    {
        $reviewed = $this->keptBy($reviewer->round());
        $before = $reviewed instanceof ReviewRound ? $this->reviewerIn($reviewed, $reviewer) : null;

        return $before instanceof RoundReviewer ? $this->reviewOf($before, $reviewer->round()) : null;
    }

    // Of a round the caller found once with keptBy(), because a second look could fail or find a newer round, and one decision would then mix two answers.
    public function reviewerIn(ReviewRound $reviewed, RoundReviewer $reviewer): ?RoundReviewer
    {
        return array_find($reviewed->reviewers(), static fn (RoundReviewer $before): bool => $before->roleName() === $reviewer->roleName());
    }

    // What the reviewer said of the reviewed head, for the round of the head that keeps it, or null when that round has to be judged anew. Without its class, which belongs to the head it was given on, and without the findings it resolved, because the change's ledger closed those with that round. With the substitute that gave it, because its catch-up review is still owed once this head lands.
    public function reviewOf(RoundReviewer $before, ReviewRound $round): ?VendorReview
    {
        $verdict = $this->verdicts->ofReviewer($before);

        if (!$verdict instanceof Verdict || $verdict->isFailedReview()) {
            return null;
        }

        $findings = $this->repeatedIn($round, $before, $verdict);
        if (null === $findings) {
            return null;
        }

        $kept = $verdict->withFindings($findings)->withResolved([])->withClassOf(null);
        $proof = $this->ledger->proofsOf($before->round()->id()->toRfc4122())[$before->id()->toRfc4122()] ?? null;

        return new VendorReview(null === $proof ? $kept : $kept->provedBy($proof), $before->substitute());
    }

    /**
     * @throws RecordedIdentityMalformed
     */
    private function standingBefore(ReviewRound $round, VerdictIdentity $identity): ?ReviewRound
    {
        $merged = $this->mergedHeadOf($round->checkoutRoot(), $identity);
        if (null === $merged || $this->rounds->latestJudgedAt($round->project(), $round->change(), $identity->commits->head->hash) instanceof ReviewRound) {
            return null;
        }

        $reviewed = $this->rounds->latestJudgedAt($round->project(), $round->change(), $merged);

        // Settled first, because that reads the rounds again and so shows a withdrawal another worker committed since.
        return $reviewed instanceof ReviewRound && $this->settled->isSettled($reviewed) && $this->stands($reviewed, $identity) && !$this->repeatsARole($reviewed) ? $reviewed : null;
    }

    // Null when git cannot tell, also when the checkout is gone, because a full review is always right and a verdict kept on a guess is not.
    private function mergedHeadOf(string $checkout, VerdictIdentity $identity): ?string
    {
        try {
            return $this->merges->mergedHeadIn($checkout, $identity->commits->head->hash, $identity->commits->base->hash);
        } catch (ExceptionInterface|RepositoryAttributesRefused) {
            return null;
        }
    }

    private function stands(ReviewRound $reviewed, VerdictIdentity $identity): bool
    {
        return ReplayMark::Replay !== $reviewed->replayMark()
            && Standing::Stale !== $reviewed->standingAt($identity, new HeadMove(HeadMoveKind::CleanMergeOfBase, new Paths()))->standing;
    }

    // Because only the role tells whose vote is whose, and a panel may name one role in two of its rules. Asked of the earlier round alone, because its verdicts stand only while both rounds have the same panel.
    private function repeatsARole(ReviewRound $reviewed): bool
    {
        $roles = array_map(static fn (RoundReviewer $reviewer): string => $reviewer->roleName(), $reviewed->reviewers());

        return count(array_unique($roles)) < count($roles);
    }

    // Null when the ledger does not know each finding by an id, because one recorded anew would be a second finding beside the first.
    /**
     * @return ?list<Finding>
     */
    private function repeatedIn(ReviewRound $round, RoundReviewer $before, Verdict $verdict): ?array
    {
        if ([] === $verdict->findings) {
            return [];
        }

        $ids = [...$this->ledger->reportedIdsOf($before)];
        $known = array_map(static fn (TrackedFinding $tracked): string => $tracked->id, $this->rounds->recordedFindingsBefore($round));

        return count($ids) === count($verdict->findings) && [] === array_diff($ids, $known)
            ? array_map(static fn (Finding $finding, string $id): Finding => $finding->asRepeatOf($id), $verdict->findings, $ids)
            : null;
    }
}
