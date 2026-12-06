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
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

#[AsCommandHandler(handles: ResumeInterruptedSteps::class)]
final readonly class ResumeInterruptedStepsHandler
{
    private const string LOCK = 'resume-interrupted-steps';

    public function __construct(
        private InterruptedSteps $interrupted,
        private Connectivity $connectivity,
        private WatcherLedger $ledger,
        private MessageBusInterface $commands,
        private ClockInterface $clock,
        private LockFactory $locks,
    ) {
    }

    // Skipped while another poll runs, because two polls reading the same waiting steps would both queue them; the next poll is seconds away.
    /**
     * @throws WatcherEventNotRecorded
     */
    public function __invoke(): void
    {
        $lock = $this->locks->createLock(self::LOCK);
        if (!$lock->acquire()) {
            return;
        }

        try {
            $this->resumeOnThePassingCheck();
        } finally {
            $lock->release();
        }
    }

    /**
     * @throws WatcherEventNotRecorded
     */
    private function resumeOnThePassingCheck(): void
    {
        $waiting = $this->interrupted->waiting();
        $open = $this->ledger->openOutage();

        if (([] === $waiting && null === $open) || Reachability::Offline === $this->connectivity->reachability()) {
            return;
        }

        // Before the resumes, so a resume that fails to queue is tried again by the next poll without ending the outage twice.
        if (null !== $open) {
            $this->ledger->outageEnded($open, $this->clock->now());
        }

        $failure = null;
        foreach ($waiting as $step) {
            try {
                $this->commands->dispatch(new ResumeInterruptedStep($step));
                // Boundary: one resume that keeps failing must not park the other steps; the first failure is raised after the loop so the worker reports it, and every failed step is still waiting for the next poll.
            } catch (Throwable $failed) {
                $failure ??= $failed;
            }
        }

        if ($failure instanceof Throwable) {
            throw $failure;
        }
    }
}
