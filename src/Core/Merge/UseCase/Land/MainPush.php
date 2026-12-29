<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\AttemptRecords;
use Intakt\Core\Merge\Infrastructure\LandingAttempts;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\LandingBranches;

// Recorded first, pushed once, then read back, because only what main shows may end the turn (docs/design/05-architecture/08-merge.md, steps 3 and 4).
final readonly class MainPush
{
    public function __construct(
        private LandingBranches $branches,
        private LandingAttempts $attempts,
        private AttemptRecords $records,
        private LandingSlots $slots,
        private TurnPush $pushes,
        private TurnEnd $ends,
        private NewerJudgment $newerJudgment,
    ) {
    }

    // Asked before anything is read again, because a pull request whose head already reached main shows as merged and would be refused as closed. True once the turn has its outcome.
    /**
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     */
    public function settlesAnEarlierPush(Land $land): bool
    {
        $attempt = $this->attempts->ofTurn($land->project, $land->turn);
        if (!$attempt instanceof LandingAttempt) {
            return false;
        }

        return $this->settles($land, $attempt, $attempt->outcome ?? $this->branches->standingOnMain($attempt->landing()));
    }

    // False while main neither moved nor refused, so the turn keeps the slot and the job comes back. The turn ends under the lock of the push, because a timed check in between would send a landed head back to review.
    /**
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     * @throws LandingTurnEnded
     */
    public function lands(Land $land, BranchMerge $landing): bool
    {
        return $this->pushes->during($land, function () use ($land, $landing): bool {
            $isFirst = $this->slots->inTurnOf($land->project, fn (): ?bool => $this->opensUnlessJudgedAgain($land, $landing));
            if (null === $isFirst) {
                return true;
            }

            $attempt = $this->attempts->of(new ChangeHead($land->project, $land->change, $landing->head), $landing->main);
            if (!$attempt instanceof LandingAttempt) {
                return false;
            }

            $standing = $isFirst ? $this->standingAfterTheOnlyPush($attempt) : $this->standingAfterAnotherPush($landing);

            return $this->settles($land, $attempt, $standing);
        });
    }

    // Null once a newer judgment ended the turn. Asked in the transaction that records the attempt, because the reads before it take long enough for a review to end; one stored after the record counts as a judgment of a head already on its way to main.
    private function opensUnlessJudgedAgain(Land $land, BranchMerge $landing): ?bool
    {
        if ($this->newerJudgment->withdraws($land)) {
            $this->ends->giveTheSlotBack($land, LandingRefusal::ReviewChanged);

            return null;
        }

        return $this->records->open($land, $landing);
    }

    private function settles(Land $land, LandingAttempt $attempt, MainStanding $standing): bool
    {
        $outcome = $this->outcomeOf($standing);
        if (null === $outcome) {
            return false;
        }

        $this->slots->inTurnOf($land->project, function () use ($land, $attempt, $standing, $outcome): void {
            $this->records->settle($attempt, $standing);
            $this->ends->giveTheSlotBack($land, $outcome);
        });

        return true;
    }

    private function outcomeOf(MainStanding $standing): LandingRelease|LandingRefusal|null
    {
        return match ($standing) {
            MainStanding::Landed => LandingRelease::Merged,
            MainStanding::Unsettled, MainStanding::NotPushed => null,
            MainStanding::Moved => LandingRefusal::MainMoved,
            MainStanding::BranchMoved => LandingRefusal::HeadMoved,
            MainStanding::PushRefused => LandingRefusal::MainPushRefused,
            MainStanding::NotFastForward => LandingRefusal::NotFastForward,
            MainStanding::Unsigned => LandingRefusal::UnsignedCommits,
        };
    }

    // A push that never ran settles its attempt and keeps the turn, because an attempt left open would later claim a person's own merge of this head as Intakt's.
    /**
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     */
    private function standingAfterTheOnlyPush(LandingAttempt $attempt): MainStanding
    {
        try {
            return $this->branches->moveMain($attempt->landing());
        } catch (ForgeRateLimited|ForgeWriteFailed $neverRan) {
            $this->slots->inTurnOf($attempt->project, fn () => $this->records->settle($attempt, MainStanding::NotPushed));

            throw $neverRan;
        }
    }

    // An earlier push can still arrive while this one runs, which the second push would read as somebody else's move or a refusal, so main is asked before it and has the last word after it. A second push that never ran leaves the attempt open for the same reason.
    private function standingAfterAnotherPush(BranchMerge $landing): MainStanding
    {
        $standing = $this->branches->standingOnMain($landing);
        if (MainStanding::Unsettled !== $standing) {
            return $standing;
        }

        return match ($this->branches->moveMain($landing)) {
            MainStanding::Landed => MainStanding::Landed,
            MainStanding::Unsettled => MainStanding::Unsettled,
            default => $this->branches->standingOnMain($landing),
        };
    }
}
