<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\MainCheckDurations;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockExpiredException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Throwable;

// The check durations of each open pull request's head, recorded so the status shows them from the database alone, and slow ones on two consecutive heads reported in an issue; a failed read leaves the rest of the tick as it was, because the durations only inform the owner.
final readonly class PullRequestChecks
{
    // Ten ticks, because a check runs for up to twenty minutes and an attempt measured ten minutes late still shows long before the next one; each listing costs a request of the installation's hour that the heads also need.
    public const int LISTING_SECONDS = 600;

    private const string LEFT_TO_THE_NEXT_TICK = 'The check durations of the open pull requests of {project} stay as recorded until the next tick, because they could not be read or recorded.';

    private const string LISTING_NOT_SCHEDULED = 'The check durations of pull request {change} of {project} are not listed in this tick, because the time of its next listing could not be saved.';

    public function __construct(
        private MainCheckDurations $durations,
        private FindChangedPullRequests $find,
        private WatcherLedger $ledger,
        private LockFactory $locks,
        #[Autowire(service: WatcherServices::PULL_REQUEST_CHECK_LISTINGS)]
        private CacheItemPoolInterface $listings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private SlowPullRequestChecks $slowChecks,
    ) {
    }

    // Over the pull requests the last listing recorded as open, so this costs no listing of its own; held through the check, the append and the report, so two overlapping ticks of a project write one line per attempt of each pull request and report a slow pair once.
    public function recordNewOf(WatchedProject $project): void
    {
        $lock = $this->locks->createLock('watcher-pull-request-checks-'.hash('sha256', $project->name));

        if (!$this->acquired($lock, $project)) {
            return;
        }

        try {
            $this->recordOrLeave($lock, $project);
            // Renewed once more, because the reads can outlast the lock's lifetime and another tick that took it reports the same slow heads.
            $lock->refresh();
            // Also after failed reads, because the report needs only what the ledger holds.
            $this->slowChecks->reportNewest($project);
        } catch (LockConflictedException|LockExpiredException|LockAcquiringException $failure) {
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

    /**
     * @throws LockConflictedException
     * @throws LockExpiredException
     * @throws LockAcquiringException
     */
    private function recordOrLeave(LockInterface $lock, WatchedProject $project): void
    {
        try {
            foreach ($this->find->openOf($project->name) as $change) {
                // Renewed before each head's listing slot is taken, because listings without new runs renew nothing else and the traversal can outlast the lock's lifetime; a lock another tick took in the meantime ends this tick before both list the same head.
                $lock->refresh();

                if ($this->isDue($project, $change)) {
                    $this->recordUnrecorded($lock, $project, $change);
                }
            }
        } catch (ForgeRateLimited|WatcherEventNotRecorded $failure) {
            $this->leftToTheNextTick($project, $failure);
        }
    }

    // Once per head in LISTING_SECONDS, so a settled head costs a listing every ten ticks instead of every tick; a new head has a slot of its own and is listed on its first tick. Taken before the listing, so a failing listing is not retried on every tick either.
    private function isDue(WatchedProject $project, OpenChange $change): bool
    {
        $item = $this->listings->getItem(self::listingKey($project->name, $change));
        $now = $this->clock->now()->getTimestamp();
        $due = $item->get();

        if ($item->isHit() && is_int($due) && $now < $due) {
            return false;
        }

        // Skipped when the due time cannot be saved, because a pool that refuses every write would otherwise admit a listing of every open pull request on every tick and spend the installation's hour the heads need.
        if (!$this->listings->save($item->set($now + self::LISTING_SECONDS)->expiresAfter(self::LISTING_SECONDS))) {
            $this->logger->warning(self::LISTING_NOT_SCHEDULED, ['project' => $project->name, 'change' => $change->id->value]);

            return false;
        }

        return true;
    }

    // Length-prefixed, because a project name and a change address both come from outside and a joined key could name another head.
    private static function listingKey(string $project, OpenChange $change): string
    {
        $parts = array_map(static fn (string $part): string => strlen($part).':'.$part, [$project, $change->id->value, $change->head->hash]);

        return 'watcher-pull-request-check-listing-'.hash('sha256', implode('', $parts));
    }

    // A pull request whose runs cannot be listed waits for the next tick without holding back the others; a rate limit still ends the reads, because the forge refuses every further one.
    /**
     * @throws ForgeRateLimited
     * @throws WatcherEventNotRecorded
     * @throws LockConflictedException
     * @throws LockExpiredException
     * @throws LockAcquiringException
     */
    private function recordUnrecorded(LockInterface $lock, WatchedProject $project, OpenChange $change): void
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
                $this->recordOne($lock, $project, $attempt);
            }
        }
    }

    // An attempt whose jobs cannot be read stays unrecorded for the next tick and does not hold back the older attempts.
    /**
     * @throws ForgeRateLimited
     * @throws WatcherEventNotRecorded
     * @throws LockConflictedException
     * @throws LockExpiredException
     * @throws LockAcquiringException
     */
    private function recordOne(LockInterface $lock, WatchedProject $project, PullRequestAttempt $attempt): void
    {
        try {
            $check = $this->durations->checkOf($project->name, $attempt->run);
        } catch (ForgeReadFailed $failure) {
            $this->leftToTheNextTick($project, $failure);

            return;
        }

        // Renewed after the read, because the traversal of every open pull request can outlast the lock's lifetime; a lock another tick took in the meantime ends this tick, and the ledger is asked again, because that tick may have recorded the attempt and given the lock back.
        $lock->refresh();

        if (!$this->ledger->pullRequestCheckRecorded($attempt)) {
            // Before the measured line, which ends the reads of this attempt, so a stop between the two does not lose a slow head.
            $this->slowChecks->measured($attempt, $check);
            $this->ledger->pullRequestCheckMeasured($attempt, $check);
        }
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
