<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Budget\Contract\StartRefused;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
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
        private ReviewLaneQueue $reviewLane,
    ) {
    }

    // Queues the round before the ledger line, so a ledger that is down cannot cost a round; the stored round owes its line until the ledger takes it. A refused start returns with nothing stored, so the head stays due and the next tick asks again.
    public function startFor(WatchedProject $project, HeadDecision $decision, AdmittedReviewHead $admitted): void
    {
        if (!$this->guard->decideRound()->admits()) {
            return;
        }

        // The command bus unwraps the handler's own exception, so a refusal by the review start arrives bare; it is a wait and no head failure, because the gate can turn between this tick's question and the round's own. An overtaken admission is a wait too, because the lane admits the head again on a later turn.
        try {
            $this->rounds->takingAfterStart($this->takeOf($admitted))->waitingUntil($decision->readAgainAt)->startOnce($project->name, $decision->change, fn (): QueuedRound => $this->queue($project, $decision->change));
        } catch (StartRefused|AdmissionOvertaken) {
            return;
        }

        $this->recordQueued($project->name);
    }

    // For a green head the lane did not admit. A standing round took it from the queue already, so a listing that moved only its title ends its wait as a start would. A stale round on the same head (its approvals withdrawn) left no turn in the lane, so the head is queued again, unless a listing queued a newer head meanwhile, and the lane admits its fresh round on a later tick. Without a round the head stays due, because the lane holds it or the next listing queues it.
    public function waitForTheLane(WatchedProject $project, HeadDecision $decision): void
    {
        if (true === $this->rounds->roundAt($project->name, $decision->change)?->isStale()) {
            $this->reviewLane->queueAgainUnlessReplaced($project->name, $decision->change->id, $decision->change->head);

            return;
        }

        $this->rounds->endTheWaitWhereStarted($project->name, $decision->change);
    }

    // Every round of the project still owing its line, so a line whose append failed is written by a later tick even when no head is due.
    public function recordQueued(string $project): void
    {
        foreach ($this->rounds->notYetRecorded($project) as $round) {
            $this->rounds->recordOnce($round, $this->ledger->roundQueued(...));
        }
    }

    // A refused take throws, so the start's transaction rolls the round back instead of committing a round whose head the lane still holds or gave to a newer turn.
    /**
     * @return Closure(): void
     */
    private function takeOf(AdmittedReviewHead $admitted): Closure
    {
        return static function () use ($admitted): void {
            if (!$admitted->take()) {
                throw AdmissionOvertaken::of($admitted);
            }
        };
    }

    private function queue(WatchedProject $project, OpenChange $green): QueuedRound
    {
        $labels = $this->labels->steeringOf($project->name, $green);
        $queued = $this->commands->dispatch($project->startAt($green, $labels))->last(HandledStamp::class)?->getResult();

        return $queued instanceof QueuedRound ? $queued : throw new RuntimeException('The review start did not answer the queued round.');
    }
}
