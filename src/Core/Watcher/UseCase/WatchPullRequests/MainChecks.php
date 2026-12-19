<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\MainCheckDurations;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Throwable;

// The check durations of main's recent runs, recorded so the status shows them from the database alone; a failed read leaves the rest of the tick as it was, because the durations only inform the owner.
final readonly class MainChecks
{
    public function __construct(
        private MainCheckDurations $durations,
        private WatcherLedger $ledger,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    // Held through the check and the append, so two overlapping ticks of a project write one line per attempt.
    public function recordNewOf(WatchedProject $project): void
    {
        $lock = $this->locks->createLock('watcher-main-checks-'.hash('sha256', $project->name));

        if (!$this->acquired($lock, $project)) {
            return;
        }

        try {
            $this->recordUnrecorded($project);
        } catch (ForgeReadFailed|ForgeRateLimited|WatcherEventNotRecorded $failure) {
            $this->leftToTheNextTick($project, $failure);
        } finally {
            $lock->release();
        }
    }

    // Tried without waiting, because a tick has a time budget; a busy lock leaves the runs to the next tick.
    private function acquired(LockInterface $lock, WatchedProject $project): bool
    {
        try {
            return $lock->acquire(false);
        } catch (LockAcquiringException $failure) {
            $this->leftToTheNextTick($project, $failure);

            return false;
        }
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws WatcherEventNotRecorded
     */
    private function recordUnrecorded(WatchedProject $project): void
    {
        $runs = array_filter($this->durations->completedRunsOn($project->name, $project->source->base), fn (MainCiRun $run): bool => !$this->ledger->mainCheckRecorded($project->name, $run));

        foreach ($runs as $run) {
            $this->ledger->mainCheckMeasured($project->name, $run, $this->durations->checkOf($project->name, $run));
        }
    }

    private function leftToTheNextTick(WatchedProject $project, Throwable $failure): void
    {
        $this->logger->warning('The check durations of the main branch of {project} stay as recorded until the next tick, because they could not be read or recorded.', ['project' => $project->name, 'exception' => $failure]);
    }
}
