<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\InterruptedSteps;
use Intakt\Core\Review\Contract\ResumeInterruptedStep;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherEventNotRecorded;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommandHandler(handles: ResumeInterruptedSteps::class)]
final readonly class ResumeInterruptedStepsHandler
{
    public function __construct(
        private InterruptedSteps $interrupted,
        private Connectivity $connectivity,
        private WatcherLedger $ledger,
        private MessageBusInterface $commands,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws WatcherEventNotRecorded
     */
    public function __invoke(): void
    {
        $waiting = $this->interrupted->waiting();

        if ([] === $waiting || Reachability::Offline === $this->connectivity->reachability()) {
            return;
        }

        $this->ledger->outageEnded($this->clock->now());

        foreach ($waiting as $step) {
            $this->commands->dispatch(new ResumeInterruptedStep($step));
        }
    }
}
