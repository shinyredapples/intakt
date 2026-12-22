<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\MainCheckDurations;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Throwable;

// The check durations of main's recent runs, recorded so the status shows them from the database alone, and the newest slow one reported in an issue; a failed read leaves the rest of the tick as it was, because the durations only inform the owner.
final readonly class MainChecks
{
    public function __construct(
        private MainCheckDurations $durations,
        private WatcherLedger $ledger,
        private LockFactory $locks,
        private LoggerInterface $logger,
        private SlowMainChecks $slowChecks,
    ) {
    }

    // Held through the check and the append, and through the report, so two overlapping ticks of a project write one line per attempt and file one issue.
    public function recordNewOf(WatchedProject $project): void
    {
        $lock = $this->locks->createLock('watcher-main-checks-'.hash('sha256', $project->name));

        if (!$this->acquired($lock, $project)) {
            return;
        }

        try {
            $this->recordOrLeave($project);
            // Also after failed reads, because the report needs only what the ledger holds.
            $this->slowChecks->reportNewest($project);
        } finally {
            $this->released($lock, $project);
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

    private function recordOrLeave(WatchedProject $project): void
    {
        try {
            $this->recordUnrecorded($project);
        } catch (ForgeReadFailed|ForgeRateLimited|WatcherEventNotRecorded $failure) {
            $this->leftToTheNextTick($project, $failure);
        }
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws WatcherEventNotRecorded
     */
    private function recordUnrecorded(WatchedProject $project): void
    {
        // Asked of the ledger just before each read, so an attempt the listing names twice is recorded once.
        foreach ($this->durations->completedRunsOn($project->name, $project->source->base) as $run) {
            if (!$this->ledger->mainCheckRecorded($project->name, $run)) {
                $this->recordOne($project, $run);
            }
        }
    }

    // An attempt whose jobs cannot be read stays unrecorded for the next tick and does not hold back the older attempts; a rate limit still ends the reads, because the forge refuses every further one.
    /**
     * @throws ForgeRateLimited
     * @throws WatcherEventNotRecorded
     */
    private function recordOne(WatchedProject $project, MainCiRun $run): void
    {
        try {
            $check = $this->durations->checkOf($project->name, $run);
        } catch (ForgeReadFailed $failure) {
            $this->leftToTheNextTick($project, $failure);

            return;
        }

        // Before the measured line, which ends the reads of this attempt, so a stop between the two does not lose a slow check.
        $this->slowChecks->measured($project, $run, $check);
        $this->ledger->mainCheckMeasured($project->name, $run, $check);
    }

    private function leftToTheNextTick(WatchedProject $project, Throwable $failure): void
    {
        $this->logger->warning('The check durations of the main branch of {project} stay as recorded until the next tick, because they could not be read or recorded.', ['project' => $project->name, 'exception' => $failure]);
    }

    // Logged instead of thrown, because the lines are already written and a failed give-back must not stop the tick's heads; the lock's own lifetime frees it.
    private function released(LockInterface $lock, WatchedProject $project): void
    {
        try {
            $lock->release();
        } catch (LockReleasingException $failure) {
            $this->leftToTheNextTick($project, $failure);
        }
    }
}
