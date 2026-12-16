<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Intakt\Core\Build\Contract\RunningBuildClaims;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

// A held slot alone is not work in progress, because a parked rework keeps its slot with no build running; only a running build of a held claim keeps a deploy waiting.
final readonly class DeployIdle
{
    // One second, because a build runs for minutes, so a later look costs the deploy little and spares the database a read every few milliseconds.
    private const float RETRY_SECONDS = 1.0;

    public function __construct(
        private CurrentBuildClaims $claims,
        private RunningBuildClaims $running,
        private LockFactory $locks,
        private DeployReviewAdmissionMark $admission,
        // Monotonic, because a wall clock set back during the wait would lengthen it.
        #[Autowire(service: MonotonicClock::class)]
        private ClockInterface $clock,
    ) {
    }

    // The final idle read and the mark share one hold of the round-start lock, so a review round asked to start after that read finds the mark and waits for the deploy to end and its drain to be lifted; $deploysDrain is the token placeTheDeploysDrain() answered.
    /**
     * @param Closure(): bool $stopRequested
     */
    #[NoDiscard]
    public function closeReviewAdmissionOnceIdle(int $seconds, string $deploysDrain, Closure $stopRequested): IdleWaitEnd
    {
        $deadline = $this->clock->now()->modify(sprintf('+%d seconds', $seconds));

        while (true) {
            $end = $this->tryToClose($deadline, $deploysDrain, $stopRequested);

            if ($end instanceof IdleWaitEnd) {
                return $end;
            }

            $this->sleepUntilTheNextRead($deadline);
        }
    }

    public function isIdle(): bool
    {
        $anyRunning = false;

        // Every claim is probed on each pass, so a failing probe of a later claim surfaces while an earlier build still runs.
        foreach ($this->claims->held() as $claim) {
            $anyRunning = $this->running->isRunning($claim) || $anyRunning;
        }

        return !$anyRunning;
    }

    // Tried without waiting, because a round start holds the lock only through its count and commit, and a busy lock is one more pass of the wait.
    /**
     * @param Closure(): bool $stopRequested
     */
    private function tryToClose(DateTimeImmutable $deadline, string $deploysDrain, Closure $stopRequested): ?IdleWaitEnd
    {
        $end = $this->endedBefore($deadline, $stopRequested);

        if ($end instanceof IdleWaitEnd) {
            return $end;
        }

        $lock = $this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK);

        if (!$lock->acquire(false)) {
            return null;
        }

        try {
            if (!$this->isIdle()) {
                return null;
            }

            // Checked again after the idle read, because the read takes time and a deadline or a stop reached during it wins before the mark is written.
            return $this->endedBefore($deadline, $stopRequested) ?? $this->closeUnlessEnded($deadline, $deploysDrain, $stopRequested);
        } finally {
            $lock->release();
        }
    }

    // A stop wins over the deadline, because the owner asked for it; either one wins over idle.
    /**
     * @param Closure(): bool $stopRequested
     */
    private function endedBefore(DateTimeImmutable $deadline, Closure $stopRequested): ?IdleWaitEnd
    {
        if ($stopRequested()) {
            return IdleWaitEnd::Stopped;
        }

        return $this->clock->now() >= $deadline ? IdleWaitEnd::DeadlinePassed : null;
    }

    // Checked again after the mark's write, because the write takes time too and a deadline or a stop reached during it must keep the deploy's command from starting; the mark is taken back then, so admission stays open.
    /**
     * @param Closure(): bool $stopRequested
     */
    private function closeUnlessEnded(DateTimeImmutable $deadline, string $deploysDrain, Closure $stopRequested): IdleWaitEnd
    {
        $this->admission->close($deploysDrain);
        $end = $this->endedBefore($deadline, $stopRequested);

        if ($end instanceof IdleWaitEnd) {
            $this->admission->reopen();

            return $end;
        }

        return IdleWaitEnd::Idle;
    }

    // Capped at the time left, so a retry step never adds a full interval past the deadline.
    private function sleepUntilTheNextRead(DateTimeImmutable $deadline): void
    {
        $left = (float) $deadline->format('U.u') - (float) $this->clock->now()->format('U.u');
        $this->clock->sleep(max(0.0, min(self::RETRY_SECONDS, $left)));
    }
}
