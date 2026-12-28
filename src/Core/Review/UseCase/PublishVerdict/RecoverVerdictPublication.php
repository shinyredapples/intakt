<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\VerdictPublicationRecovery;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\DecideRound\UnjudgedRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

// The claim and the queue entry are one transaction under the round's row lock (the Doctrine queue shares it), so two passes at one deadline queue one retry and a crash between them loses neither the entry nor the next deadline.
final readonly class RecoverVerdictPublication implements VerdictPublicationRecovery
{
    public function __construct(
        private PublishedReviews $published,
        private ReviewRounds $rounds,
        private UnjudgedRounds $unjudged,
        private OwnerAsks $ownerAsks,
        private ClockInterface $clock,
        private MessageBusInterface $commands,
    ) {
    }

    // The verdict before the withdrawal, because the withdrawal belongs to a later round and must be the status that stays.
    public function recoverFor(string $project, OpenChange $change): void
    {
        if (!$this->published->arePublishedFor($project, $change->id->value)) {
            return;
        }

        $this->recoverVerdictAt($project, $change);
        $this->recoverWithdrawalAt($project, $change);
    }

    private function recoverVerdictAt(string $project, OpenChange $change): void
    {
        $round = $this->rounds->latestJudgedAt($project, $change->id->value, $change->head->hash);
        if ($round instanceof ReviewRound) {
            $this->claimAndQueueWhile($this->owesItsVerdict(...), $round);
        }
    }

    // Only a recorded publication counts, because a refused write leaves the forge as it was; one that put the owner's request off owes it still, because no event tells that the head became ready.
    private function owesItsVerdict(ReviewRound $round): bool
    {
        return $this->isDue($round) && (!$round->publishedAt() instanceof DateTimeImmutable || $this->ownerAsks->isStillOwedFor($round));
    }

    // Never for a replay, because it publishes no review and so has none to retry.
    private function isDue(ReviewRound $round): bool
    {
        return ReplayMark::Live === $round->replayMark() && $round->publicationRetryIsDue($this->clock->now());
    }

    // Checked again under the lock, because another pass may have claimed it, or a publication recorded, since the read.
    /**
     * @param Closure(ReviewRound): bool $isOwed
     */
    private function claimAndQueueWhile(Closure $isOwed, ReviewRound $round): void
    {
        if (!$isOwed($round)) {
            return;
        }

        $this->rounds->withLockedRound($round->id(), function (ReviewRound $locked) use ($isOwed): void {
            if ($isOwed($locked)) {
                $retry = $locked->claimPublicationRetry($this->clock->now());
                $this->commands->dispatch(new PublishVerdict($locked->id()->toRfc4122(), $retry));
            }
        });
    }

    // The newest round of the head that ended with a judgment or a withdrawal, because an older one says nothing the head's status should still show.
    private function recoverWithdrawalAt(string $project, OpenChange $change): void
    {
        $round = array_find(
            $this->rounds->ofEverySpelling($project, $change->id->value),
            fn (ReviewRound $round): bool => $round->headHash() === $change->head->hash && (RoundState::Judged === $round->state() || $this->isWithdrawnForGood($round)),
        );
        if ($round instanceof ReviewRound) {
            $this->claimAndQueueWhile($this->owesItsWithdrawal(...), $round);
        }
    }

    // A round that can still be reviewed or judged is left out until its withdrawal is recorded, because the round recovery takes such a round up at the same deadline, and its judging queues the withdrawal again.
    private function isWithdrawnForGood(ReviewRound $round): bool
    {
        return $round->hasStaleVerdicts() && ($round->publishedAt() instanceof DateTimeImmutable || $this->unjudged->endedUnjudged($round->id(), $round->state()));
    }

    private function owesItsWithdrawal(ReviewRound $round): bool
    {
        return $this->isDue($round) && RoundState::Judged !== $round->state() && !$round->publishedAt() instanceof DateTimeImmutable && $this->isWithdrawnForGood($round);
    }
}
