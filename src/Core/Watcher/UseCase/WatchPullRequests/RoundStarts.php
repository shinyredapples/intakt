<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Budget\Contract\StartRefused;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\ChangeLabels;
use Intakt\Plugin\Forge\Contract\OpenChange;
use RuntimeException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

final readonly class RoundStarts
{
    public function __construct(
        private MessageBusInterface $commands,
        private StartedRounds $rounds,
        private WatcherLedger $ledger,
        private ChangeLabels $labels,
        private StartGuard $guard,
        private ReviewLaneAdmission $lane,
        private ReviewLaneQueue $reviewLane,
    ) {
    }

    // Queues the round before the ledger line, so a ledger that is down cannot cost a round; the stored round owes its line until the ledger takes it. A refused start returns with nothing stored, so the head stays due and the next tick asks again.
    public function startFor(WatchedProject $project, HeadDecision $decision, ?AdmittedReviewHead $admitted): void
    {
        if (!$this->guard->decideRound()->admits()) {
            return;
        }

        // The command bus unwraps the handler's own exception, so a refusal by the review start arrives bare; it is a wait and no head failure, because the gate can turn between this tick's question and the round's own.
        try {
            $this->rounds
                ->takingAfterStart(fn () => $this->take($project, $decision->change, $admitted))
                ->startOnce($project->name, $decision->change, fn (): QueuedRound => $this->queueAdmitted($project, $decision->change, $admitted));
        } catch (StartRefused) {
            return;
        } catch (StaleReviewAdmission) {
            $this->waitForTheLane($project, $decision->change);

            return;
        }

        $this->recordQueued($project->name);
    }

    // Every round of the project still owing its line, so a line whose append failed is written by a later tick even when no head is due.
    public function recordQueued(string $project): void
    {
        foreach ($this->rounds->notYetRecorded($project) as $round) {
            $this->rounds->recordOnce($round, $this->ledger->roundQueued(...));
        }
    }

    // Inside the start's transaction, so the lane's queue entry leaves only with a round that commits; a push, a hand-over or a newer look since the admission rolls the round back.
    private function take(WatchedProject $project, OpenChange $change, ?AdmittedReviewHead $admitted): void
    {
        if (!$admitted instanceof AdmittedReviewHead || !$this->lane->takeAdmitted($admitted)) {
            throw StaleReviewAdmission::for($project->name, $change);
        }
    }

    // Refused before any round is queued, so a head with a round already started is still suppressed by the start's own read, while a head the lane has not admitted queues nothing.
    private function queueAdmitted(WatchedProject $project, OpenChange $change, ?AdmittedReviewHead $admitted): QueuedRound
    {
        if (!$admitted instanceof AdmittedReviewHead) {
            throw StaleReviewAdmission::for($project->name, $change);
        }

        return $this->queue($project, $change);
    }

    // The head stays due, and a head whose entry a round already took (a stale round's head) is queued again; one conditional write, so a newer head queued meanwhile is never replaced. Not for a pull request a listing closed meanwhile; one that closes between this check and the write leaves an entry the next listing removes.
    private function waitForTheLane(WatchedProject $project, OpenChange $change): void
    {
        if ($this->rounds->stillWaits($project->name, $change)) {
            $this->reviewLane->requeueUnlessSuperseded($project->name, $change->id, $change->head);
        }
    }

    private function queue(WatchedProject $project, OpenChange $green): QueuedRound
    {
        $labels = $this->labels->steeringOf($project->name, $green);
        $queued = $this->commands->dispatch($project->startAt($green, $labels))->last(HandledStamp::class)?->getResult();

        return $queued instanceof QueuedRound ? $queued : throw new RuntimeException('The review start did not answer the queued round.');
    }
}
