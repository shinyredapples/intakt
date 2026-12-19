<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\MainCheckDurations;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Throwable;

// The check durations of each open pull request's head, recorded so the status shows them from the database alone; a failed read leaves the rest of the tick as it was, because the durations only inform the owner.
final readonly class PullRequestChecks
{
    private const string LEFT_TO_THE_NEXT_TICK = 'The check durations of the open pull requests of {project} stay as recorded until the next tick, because they could not be read or recorded.';

    public function __construct(
        private MainCheckDurations $durations,
        private FindChangedPullRequests $find,
        private WatcherLedger $ledger,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    // Over the pull requests the last listing recorded as open, so this costs no listing of its own; held through the check and the append, so two overlapping ticks of a project write one line per attempt.
    public function recordNewOf(WatchedProject $project): void
    {
        $lock = $this->locks->createLock('watcher-pull-request-checks-'.hash('sha256', $project->name));

        if (!$this->acquired($lock, $project)) {
            return;
        }

        try {
            foreach ($this->find->openOf($project->name) as $change) {
                $this->recordUnrecorded($project, $change);
            }
        } catch (ForgeRateLimited|WatcherEventNotRecorded $failure) {
            $this->leftToTheNextTick($project, $failure);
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

    // A pull request whose runs cannot be listed waits for the next tick without holding back the others; a rate limit still ends the reads, because the forge refuses every further one.
    /**
     * @throws ForgeRateLimited
     * @throws WatcherEventNotRecorded
     */
    private function recordUnrecorded(WatchedProject $project, OpenChange $change): void
    {
        try {
            $runs = $this->durations->completedRunsOfChange($project->name, $change);
        } catch (ForgeReadFailed|ChangeNotFound $failure) {
            $this->leftToTheNextTick($project, $failure);

            return;
        }

        // Asked of the ledger just before each read, so an attempt the listing names twice is recorded once.
        foreach ($runs as $run) {
            $attempt = new PullRequestAttempt($project->name, $change, $run);

            if (!$this->ledger->pullRequestCheckRecorded($attempt)) {
                $this->recordOne($project, $attempt);
            }
        }
    }

    // An attempt whose jobs cannot be read stays unrecorded for the next tick and does not hold back the older attempts.
    /**
     * @throws ForgeRateLimited
     * @throws WatcherEventNotRecorded
     */
    private function recordOne(WatchedProject $project, PullRequestAttempt $attempt): void
    {
        try {
            $check = $this->durations->checkOf($project->name, $attempt->run);
        } catch (ForgeReadFailed $failure) {
            $this->leftToTheNextTick($project, $failure);

            return;
        }

        $this->ledger->pullRequestCheckMeasured($attempt, $check);
    }

    private function leftToTheNextTick(WatchedProject $project, Throwable $failure): void
    {
        $this->logger->warning(self::LEFT_TO_THE_NEXT_TICK, ['project' => $project->name, 'exception' => $failure]);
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
