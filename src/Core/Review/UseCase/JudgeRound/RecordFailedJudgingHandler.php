<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\JudgeRound;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\RoundJudgingFailed;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\RunReviewRound\LiveRoundProgress;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

// Under the round's lock, then the change's as a judging takes them, and in one transaction with the Doctrine queue, so the record and the queued publication commit together, and a judging that fails for good again after a worker restarted records and publishes nothing more.
#[AsCommandHandler]
final readonly class RecordFailedJudgingHandler
{
    public function __construct(
        private ReviewRounds $rounds,
        private RoundLedger $ledger,
        private FailedJudgings $failedJudgings,
        private StoredFindings $findings,
        private RecordRecurringP1s $recurringP1s,
        private MessageBusInterface $commands,
        private LoggerInterface $logger,
        private LiveRoundProgress $progress,
        private EventDispatcherInterface $events,
    ) {
    }

    public function __invoke(RecordFailedJudging $command): void
    {
        $recorded = false;
        $checkoutRoot = '';

        $this->rounds->withLockedRound(Uuid::fromString($command->roundId), function (ReviewRound $round) use (&$recorded, &$checkoutRoot): void {
            $this->findings->lockChangeOf($round);

            if (!$this->isStillUnjudged($round)) {
                return;
            }

            $this->ledger->judgingFailed($round);
            // Recorded with the failure, because the failed round no longer waits and the later rounds it held back have no other judging that would decide them.
            $this->recurringP1s->of($round);
            $this->commands->dispatch(new PublishVerdict($round->id()->toRfc4122()));
            $recorded = true;
            $checkoutRoot = $round->checkoutRoot();
        });

        // After the commit, so a log that cannot be written does not take the record and the queued publication back; the round's change is published even then, because the round no longer runs and an open page that lists it as running would keep doing so.
        if ($recorded) {
            try {
                $this->logger->error('The judging of round {round} failed for good; the round stays unjudged and is published as not reviewed.', ['round' => $command->roundId]);
            } finally {
                $this->publishThenAnnounce($command->roundId, $checkoutRoot);
            }
        }
    }

    // A round another worker judged meanwhile keeps its verdict, and one whose failure is recorded was published already; a parked copy of the judging says neither, so it does not count here.
    private function isStillUnjudged(ReviewRound $round): bool
    {
        return RoundState::Complete === $round->state() && !$this->failedJudgings->isRecorded($round->id()->toRfc4122());
    }

    // Announced even when the progress cannot be published, because a redelivery finds the failure recorded and announces nothing, so the listener that removes the checkout would never run.
    private function publishThenAnnounce(string $roundId, string $checkoutRoot): void
    {
        try {
            $this->progress->publishLatest(Uuid::fromString($roundId));
        } finally {
            // Announced only after a committed record, like RoundJudged, because a listener removes the checkout that a judging still in time would read.
            $this->events->dispatch(new RoundJudgingFailed($roundId, $checkoutRoot));
        }
    }
}
