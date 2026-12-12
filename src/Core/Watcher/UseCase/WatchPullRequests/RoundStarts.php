<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Budget\Contract\StartRefused;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\ChangeLabels;
use Intakt\Plugin\Forge\Contract\OpenChange;
use ReflectionClass;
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
    ) {
    }

    // Queues the round before the ledger line, so a ledger that is down cannot cost a round; the stored round owes its line until the ledger takes it. A refused start returns with nothing stored, so the head stays due and the next tick asks again.
    public function startFor(WatchedProject $project, HeadDecision $decision, WatchedTask $task): void
    {
        if (!$this->guard->decideRound()->admits()) {
            return;
        }

        $this->readTaskBeforeTheStartTransaction($project, $decision, $task);

        // The command bus unwraps the handler's own exception, so a refusal by the review start arrives bare; it is a wait and no head failure, because the gate can turn between this tick's question and the round's own.
        try {
            $this->rounds->startOnce($project->name, $decision->change, fn (): QueuedRound => $this->queue($project, $decision->change, $task));
        } catch (StartRefused) {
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

    // Read before the start transaction, because on SQLite that transaction holds the write lock and a forge read inside it would keep every other writer busy for as long as the forge takes. Not read for a head that already has its round, because that start queues nothing and a failed read would back off a head that only has to settle.
    private function readTaskBeforeTheStartTransaction(WatchedProject $project, HeadDecision $decision, WatchedTask $task): void
    {
        if (!$this->rounds->hasStartedAt($project->name, $decision->change)) {
            new ReflectionClass(WatchedTask::class)->initializeLazyObject($task);
        }
    }

    private function queue(WatchedProject $project, OpenChange $green, WatchedTask $task): QueuedRound
    {
        $labels = $this->labels->steeringOf($project->name, $green);
        $queued = $this->commands->dispatch($project->startAt($green, $task, $labels))->last(HandledStamp::class)?->getResult();

        return $queued instanceof QueuedRound ? $queued : throw new RuntimeException('The review start did not answer the queued round.');
    }
}
