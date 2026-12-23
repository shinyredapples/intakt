<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\MainCheckAlert;
use Intakt\Plugin\Forge\Contract\MainCheckAlerts;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

// The one issue of a project about slow checks, which main and its pull requests share, so what counts as slow and who may write the issue have one home.
final readonly class SlowCheckIssue
{
    // Strictly over this, so the owner hears of a slow check before CI's time limit cancels one.
    public const int WARNING_MINUTES = 17;

    public function __construct(
        private MainCheckAlerts $alerts,
        private SlowCheckLedger $ledger,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    public static function isAbout(MainCheckDuration $check): bool
    {
        return $check->seconds > self::WARNING_MINUTES * 60;
    }

    // Held from the read of the recorded issue to the record of the new report, because main and the pull requests are measured under locks of their own and would otherwise each file an issue. Tried without waiting, because a tick has a time budget; a busy lock leaves the report to the next tick.
    /**
     * @param Closure(int): void $record
     *
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     * @throws WatcherEventNotRecorded
     * @throws LockAcquiringException
     */
    public function publish(string $project, MainCheckAlert $alert, Closure $record): void
    {
        $lock = $this->locks->createLock('watcher-slow-check-issue-'.hash('sha256', $project));

        if (!$lock->acquire(false)) {
            return;
        }

        try {
            $record($this->alerts->publish($project, $alert, $this->ledger->newestSlowCheckIssue($project)));
        } finally {
            $this->released($lock, $project);
        }
    }

    // Logged instead of thrown, because the report may already be recorded; the lock's own lifetime frees it.
    private function released(LockInterface $lock, string $project): void
    {
        try {
            $lock->release();
        } catch (LockReleasingException $failure) {
            $this->logger->warning('The lock of the slow-check issue of {project} could not be given back, so the next publication waits until it runs out.', ['project' => $project, 'exception' => $failure]);
        }
    }
}
