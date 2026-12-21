<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewRoundRecovery;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\DecideRound\FailedVerdictSteps;
use Intakt\Core\Review\UseCase\DecideRound\QueueVerdictStepOfCompletedRound;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Intakt\Core\ReviewerForLoop\Contract\ProjectModes;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

// The claim and the queue entries are one transaction under the round's row lock (the Doctrine queue shares it), so two passes at one deadline queue one retry and a crash between them loses neither the entries nor the next deadline. The round keeps the one deadline of ReviewRound::claimPublicationRetry(), armed when it opens and again when it is judged, so an unpublished round is retried until it is published or its head is superseded.
final readonly class RecoverReviewRound implements ReviewRoundRecovery
{
    public function __construct(
        private ProjectModes $modes,
        private ReviewRounds $rounds,
        private FailedVerdictSteps $failedJudgings,
        private QueueVerdictStepOfCompletedRound $judgings,
        private ReviewerMessagesInQueue $queued,
        private ClockInterface $clock,
        private MessageBusInterface $commands,
    ) {
    }

    public function recoverFor(string $project, OpenChange $change): void
    {
        if (ProjectMode::ReviewerForLoop !== $this->modes->of($project)) {
            return;
        }

        $round = $this->newestOfHead($project, $change);
        if ($round instanceof ReviewRound && $this->isOwed($round)) {
            $this->claimAndQueue($project, $change, $round->id());
        }
    }

    private function newestOfHead(string $project, OpenChange $change): ?ReviewRound
    {
        return array_find($this->rounds->ofEverySpelling($project, $change->id->value), static fn (ReviewRound $stored): bool => $stored->headHash() === $change->head->hash);
    }

    // A judged round is left out because the publication recovery owns it, and only the newest round of the head counts because an older one was superseded.
    private function isOwed(ReviewRound $round): bool
    {
        return ReplayMark::Live === $round->replayMark() && RoundState::Judged !== $round->state() && $round->publicationRetryIsDue($this->clock->now());
    }

    // Checked again under the lock, because another pass may have claimed it, or a worker finished the round, since the read; under the change's lock too, which a round opening holds until it commits, so a round of the same head opened since the read is seen and the older one is left alone.
    private function claimAndQueue(string $project, OpenChange $change, Uuid $roundId): void
    {
        $this->rounds->withLockedRoundAndChange($roundId, function (ReviewRound $locked) use ($project, $change): void {
            if ($this->isOwed($locked) && true === $this->newestOfHead($project, $change)?->id()->equals($locked->id())) {
                $locked->claimPublicationRetry($this->clock->now());
                $this->queueMissingWorkOf($locked);
            }
        });
    }

    private function queueMissingWorkOf(ReviewRound $round): void
    {
        if (RoundState::Complete === $round->state()) {
            $this->queueJudgingOf($round);

            return;
        }

        $this->rounds->completeLocked($round);

        if (RoundState::Collecting === $round->state()) {
            $this->queueUnfinishedReviewersOf($round);
        }
    }

    // Not for a judging that failed for good, because a recorded failure is the end the round's outcome already carries, and not for one still in the queue, because a worker will take it.
    private function queueJudgingOf(ReviewRound $round): void
    {
        $id = $round->id()->toRfc4122();

        if (!$this->failedJudgings->hasFailed($id) && !$this->queued->holdsJudgingOf($id)) {
            $this->commands->dispatch($this->judgings->verdictStepOf($id));
        }
    }

    private function queueUnfinishedReviewersOf(ReviewRound $round): void
    {
        foreach ($round->reviewers() as $reviewer) {
            if ($this->isLost($reviewer)) {
                $this->commands->dispatch(new ReviewWithReviewer($reviewer->id()->toRfc4122()));
            }
        }
    }

    // Not an interrupted reviewer, whose resume the outage poll sends, not a running one inside its hold, because a worker is reviewing it, and not one whose message still waits in the queue, because a worker or the start gate will take it.
    private function isLost(RoundReviewer $reviewer): bool
    {
        $unfinished = match ($reviewer->state()) {
            ReviewerState::Queued => true,
            ReviewerState::Running => $reviewer->holdHasEnded() || !$this->isHeld($reviewer),
            ReviewerState::Interrupted, ReviewerState::Verdict, ReviewerState::Failed, ReviewerState::Blocked => false,
        };

        return $unfinished && !$this->queued->holdsOneFor($reviewer->id()->toRfc4122());
    }

    private function isHeld(RoundReviewer $reviewer): bool
    {
        $until = $reviewer->heldUntil();

        return $until instanceof DateTimeImmutable && $until > $this->clock->now();
    }
}
