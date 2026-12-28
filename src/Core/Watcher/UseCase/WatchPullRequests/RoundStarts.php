<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Doctrine\DBAL\Exception;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Budget\Contract\StartRefused;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\NoFreeReviewSlot;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Plugin\Forge\Contract\ChangeLabels;
use Intakt\Plugin\Forge\Contract\ClosedPullRequestStop;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\PullRequestClosed;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

final readonly class RoundStarts
{
    // A closure and no admission object, as in StartedRounds, because the container would try to autowire an admission as a service.
    /**
     * @param (Closure(): bool)|null                $take
     * @param (Closure(Closure(): void): void)|null $withCyclesLeft
     */
    public function __construct(
        private MessageBusInterface $commands,
        private StartedRounds $rounds,
        private WatcherLedger $ledger,
        private ChangeLabels $labels,
        private StartGuard $guard,
        private ReviewLaneAdmission $lane,
        private ReviewLaneQueue $reviewLane,
        private ClosedPullRequestStop $closed,
        private ReviewSlots $slots,
        private ReviewProxy $proxy,
        private ?Closure $take = null,
        private ?Closure $withCyclesLeft = null,
    ) {
    }

    // A copy for one head, so the shared service never holds one head's admission for the next; null when the lane did not admit that head on what the watcher read.
    public function admittedAs(?AdmittedReviewHead $admitted): self
    {
        $take = $admitted instanceof AdmittedReviewHead ? fn (): bool => $this->lane->takeAdmitted($admitted) : null;
        $withCyclesLeft = $admitted instanceof AdmittedReviewHead ? fn (Closure $start) => $this->lane->startWithCyclesLeft($admitted, $start) : null;

        return new self($this->commands, $this->rounds, $this->ledger, $this->labels, $this->guard, $this->lane, $this->reviewLane, $this->closed, $this->slots, $this->proxy, $take, $withCyclesLeft);
    }

    // Queues the round before the ledger line, so a ledger that is down cannot cost a round; the stored round owes its line until the ledger takes it. A refused start returns with nothing stored, so the head stays due and the next tick asks again.
    public function startFor(WatchedProject $project, HeadDecision $decision, WatchedTask $task): void
    {
        if (!$this->guard->decideRound()->admits()) {
            return;
        }

        try {
            $start = $this->startAfterTheRead($project, $decision, $task);
        } catch (PullRequestClosed|ReviewProxyUnavailable) {
            return;
        }

        // The command bus unwraps the handler's own exception, so a refusal by the review start arrives bare; it is a wait and no head failure, because the gate can turn between this tick's question and the round's own, and only the round knows whether its panel needs the proxy image. A pull request closed since the listing is no failure either: the start logged it, and the next listing no longer names it.
        try {
            $this->inAFreeSlot(fn () => $this->withCyclesLeft(fn () => $this->rounds
                ->takingAfterStart(fn () => $this->take($project, $decision->change))
                ->readingAgainAt($decision->readAgainAt)
                ->startOnce($project->name, $decision->change, fn (): QueuedRound => $this->queueAdmitted($project, $decision->change, $start))));
        } catch (ReviewProxyUnavailable $refusal) {
            // Again, because the rollback of the start took the build that the round's own check queued.
            $this->proxy->queueBuildAfter($refusal);

            return;
        } catch (StartRefused|StaleReviewAdmission|PullRequestClosed|NoFreeReviewSlot) {
            return;
        }

        $this->recordQueued($project->name);
    }

    // Before the admission, so a head the lane parked or no longer holds (a CI rerun on a red head, a stale round's head) can be admitted in this same tick. One conditional write, so a newer head queued meanwhile is never replaced.
    public function offer(WatchedProject $project, HeadDecision $decision): void
    {
        try {
            $this->rounds->offerUnlessStarted($project->name, $decision->change, fn () => $this->reviewLane->requeueUnlessSuperseded($project->name, $decision->change->id, $decision->change->head));
        } catch (Exception) {
            // The lane logged a failed write, and a failed pending row lock is a wait like a busy lane; the head stays due, so the next tick offers it again.
        }
    }

    public function canWaitForAdmission(WatchedProject $project, OpenChange $change): bool
    {
        return $this->rounds->canWaitForAdmission($project->name, $change);
    }

    public function startsAfresh(WatchedProject $project, OpenChange $change): bool
    {
        return $this->rounds->startsAfresh($project->name, $change);
    }

    // On every admitted head and not only on one that waited, because main may have booted since the last look, which ends the wait (issue #6133); by the admission and not by the commit, so a boot that ended late never decides for a newer entry or a later look. A head the lane did not admit was not booted, and the lane ended its wait when it left it out.
    public function noteWaitForMain(HeadDecision $decision, ?AdmittedReviewHead $admitted): void
    {
        if (!$admitted instanceof AdmittedReviewHead) {
            return;
        }

        $decision->waitsForMain() ? $this->lane->startWaitForMain($admitted) : $this->lane->endWaitForMain($admitted);
    }

    // Every round of the project still owing its line, so a line whose append failed is written by a later tick even when no head is due.
    public function recordQueued(string $project): void
    {
        foreach ($this->rounds->notYetRecorded($project) as $round) {
            $this->rounds->recordOnce($round, $this->ledger->roundQueued(...));
        }
    }

    public function recordQueuedAt(WatchedProject $project, OpenChange $change): void
    {
        $round = $this->rounds->roundAt($project->name, $change);

        if (true === $round?->owesQueuedLine()) {
            $this->rounds->recordOnce($round, $this->ledger->roundQueued(...));
        }
    }

    // Marked as read open, so the round start does not read the pull request again inside the transaction; a change that names no pull request leaves the read to the start.
    /**
     * @return Closure(Labels): StartReviewAtHead
     */
    private function startAfterTheRead(WatchedProject $project, HeadDecision $decision, WatchedTask $task): Closure
    {
        $start = static fn (Labels $labels): StartReviewAtHead => $project->startAt($decision->change, $task, $labels);
        if (!$this->readBeforeTheStartTransaction($project, $decision, $task)) {
            return $start;
        }

        return static fn (Labels $labels): StartReviewAtHead => $start($labels)->afterAnOpenRead();
    }

    // The task and the pull request's state, read before the start transaction, because on SQLite that transaction holds the write lock and a forge read inside it would keep every other writer busy for as long as the forge takes. Not read for a head that already has its round or that the lane has not admitted, because that start queues nothing and a failed read would back off a head that only has to settle.
    private function readBeforeTheStartTransaction(WatchedProject $project, HeadDecision $decision, WatchedTask $task): bool
    {
        if (!$this->take instanceof Closure || $this->rounds->hasStartedAt($project->name, $decision->change)) {
            return false;
        }

        // Before the reads, because a head that waits for the image needs none; the panel is known only once the change is read, so a project where some panel needs no image goes on to the round's own check.
        $this->proxy->requireReadyForEveryPanelOf($project->name);

        new ReflectionClass(WatchedTask::class)->initializeLazyObject($task);

        return $this->closed->readOpen($project->name, $decision->change->id, $decision->change->head);
    }

    // Inside the start's transaction, so the lane's queue entry leaves only with a round that commits; a push, a hand-over or a newer look since the admission rolls the round back.
    private function take(WatchedProject $project, OpenChange $change): void
    {
        if (!$this->take instanceof Closure || !($this->take)()) {
            throw StaleReviewAdmission::for($project->name, $change);
        }
    }

    // Refused before any round is queued, so a head with a round already started is still suppressed by the start's own read, while a head the lane has not admitted queues nothing.
    /**
     * @param Closure(Labels): StartReviewAtHead $start
     */
    private function queueAdmitted(WatchedProject $project, OpenChange $change, Closure $start): QueuedRound
    {
        if (!$this->take instanceof Closure) {
            throw StaleReviewAdmission::for($project->name, $change);
        }

        return $this->queue($project, $change, $start);
    }

    // Around the whole start transaction, so the lane counts the change's review cycles again with its verdict publications held until the round commits; a head the lane has not admitted starts without it, because its start queues nothing.
    /**
     * @param Closure(): void $start
     */
    private function withCyclesLeft(Closure $start): void
    {
        if (!$this->withCyclesLeft instanceof Closure) {
            $start();

            return;
        }

        ($this->withCyclesLeft)($start);
    }

    // Outermost, so the review slots are counted again before the change's publications are held and stay counted until the round commits; a head the lane has not admitted starts without it, because its start queues nothing.
    /**
     * @param Closure(): void $start
     */
    private function inAFreeSlot(Closure $start): void
    {
        if (!$this->take instanceof Closure) {
            $start();

            return;
        }

        $this->slots->startInAFreeSlot($start);
    }

    /**
     * @param Closure(Labels): StartReviewAtHead $start
     */
    private function queue(WatchedProject $project, OpenChange $green, Closure $start): QueuedRound
    {
        $queued = $this->commands->dispatch($start($this->labels->steeringOf($project->name, $green)))->last(HandledStamp::class)?->getResult();

        return $queued instanceof QueuedRound ? $queued : throw new RuntimeException('The review start did not answer the queued round.');
    }
}
