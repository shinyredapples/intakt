<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\CiRerun;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Domain\TransientCiFailure;
use Intakt\Core\Lanes\Infrastructure\CiReruns;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\FailedJobReruns;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

// One rerun per head, decided under a lock of that head held through the forge's answer, so a second look neither asks again nor sends the head back while the first one's request is on its way: docs/design/05-architecture/08-merge.md.
final readonly class RetryTransientCi
{
    private const string LOCK = 'lanes.ci_rerun.';

    /**
     * @param array<int|string, bool> $owners
     */
    public function __construct(
        private FailedJobReruns $forge,
        private CiReruns $reruns,
        private ReviewLaneHeads $heads,
        private LockFactory $locks,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire(param: LanesServices::RERUN_TRANSIENT_CI)]
        private array $owners,
    ) {
    }

    public function __invoke(ReviewLaneHead $red, int $look, FailedJobsResult $failed): RerunDecision
    {
        // Checked before anything is read or claimed, because a project whose CI reruns another controller owns must see no request from Intakt in either order of the two.
        if (!($this->owners[$red->project] ?? true)) {
            return RerunDecision::GoesBack;
        }

        // Taken before the failure is classified, because a second look whose excerpt could not be read must still find the first look's request in flight or confirmed, not send the head back. Not waited for, because the look that holds it decides this head, and this one finds the head due again next turn.
        $lock = $this->locks->createLock(self::LOCK.hash('sha256', json_encode([$red->project, $red->change, $red->head], JSON_THROW_ON_ERROR)));
        if (!$lock->acquire(false)) {
            return RerunDecision::Undecided;
        }

        try {
            return $this->decided($red, $look, $failed);
        } finally {
            $lock->release();
        }
    }

    private function decided(ReviewLaneHead $red, int $look, FailedJobsResult $failed): RerunDecision
    {
        $earlier = $this->reruns->of($red);
        if ($earlier instanceof CiRerun) {
            // A read of the very attempt already rerun is late, not a second failure, because the forge may list the old attempt for a moment after it confirmed.
            return $earlier->awaits($failed) ? RerunDecision::Waits : RerunDecision::GoesBack;
        }

        $signature = TransientCiFailure::of($failed);
        if (!$signature instanceof TransientCiFailure) {
            return RerunDecision::GoesBack;
        }

        // Checked under the lock, because a later look that found the head green or running during the failed-job read must not be answered with a rerun of what it no longer sees.
        if (!$this->heads->isLatestLook($red, $look) || !$this->reruns->claim(CiRerun::claimedFor($red, $failed, $this->clock->now()))) {
            return RerunDecision::Undecided;
        }

        return $this->requested($red, $failed, $signature);
    }

    // Asked only after the claim is stored, so a request that fails, or a worker that stops mid-way, spends the head's one rerun instead of asking twice.
    private function requested(ReviewLaneHead $red, FailedJobsResult $failed, TransientCiFailure $signature): RerunDecision
    {
        try {
            foreach ($failed->runs as $run) {
                $this->forge->rerunFailedJobsOf($red->project, $run);
            }
        } catch (ForgeWriteFailed|ForgeRateLimited $failure) {
            $this->logger->warning('The forge did not rerun the transiently failed CI of a red head, so it goes back as red CI.', ['project' => $red->project, 'change' => $red->change, 'head' => $red->head, 'signature' => $signature->value, 'reason' => $failure->getMessage()]);

            return RerunDecision::GoesBack;
        }

        $now = $this->clock->now();
        $this->reruns->recordRequested($red, $now, fn () => $this->heads->restartPending($red, $now));
        $this->logger->info('A red head failed transiently, so its failed CI jobs run once more and it waits for them.', ['project' => $red->project, 'change' => $red->change, 'head' => $red->head, 'signature' => $signature->value]);

        return RerunDecision::Waits;
    }
}
