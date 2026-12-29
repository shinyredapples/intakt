<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\CheckLandingSlots;

use DateTimeImmutable;
use Doctrine\DBAL\Exception;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingNotRecorded;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockFailure;
use Symfony\Component\Messenger\Exception\ExceptionInterface;

// A stalled holder must give way (docs/design/02-principles.md, wait ceiling).
#[AsCommandHandler(handles: CheckLandingSlots::class)]
final readonly class CheckLandingSlotsHandler
{
    public const string WAIT_CEILING = '20 minutes';

    public function __construct(
        private LandingSlots $slots,
        private LandingTurns $turns,
        private LandingJobLocks $locks,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(): void
    {
        $ceiling = $this->clock->now()->modify('-'.self::WAIT_CEILING);

        foreach ($this->slots->held() as $holder) {
            $this->check($holder, $ceiling);
        }
    }

    // One project's failure must not prevent the rest from recovering. Retry it next minute.
    private function check(LandingSlot $holder, DateTimeImmutable $ceiling): void
    {
        try {
            if ($holder->takenAt instanceof DateTimeImmutable && $holder->takenAt <= $ceiling) {
                $this->release($holder, LandingRelease::WaitCeiling);

                return;
            }

            $this->releaseIfItsJobDied($holder);
        } catch (Exception|LandingNotRecorded|ExceptionInterface|LockFailure $failure) {
            $this->logger->error('Could not check a project\'s landing slot.', ['project' => $holder->project, 'change' => $holder->change, 'head' => $holder->head, 'exception' => $failure]);
        }
    }

    // A new turn of the same head must survive a stale check.
    private function release(LandingSlot $holder, LandingRelease $why): void
    {
        $this->slots->inTurnOf($holder->project, fn (): bool => $this->turns->releaseTurn($holder, $why));
    }

    // Only a started job with a free lock is dead, because a queued job has no lock yet.
    private function releaseIfItsJobDied(LandingSlot $holder): void
    {
        if (!$holder->jobStartedAt instanceof DateTimeImmutable) {
            return;
        }

        $lock = $this->locks->lockOf($holder->project);
        if (!$lock->acquire()) {
            return;
        }

        try {
            $this->slots->inTurnOf($holder->project, fn (): bool => $this->stillMarksItsJobStarted($holder) && $this->turns->releaseTurn($holder, LandingRelease::JobDied));
        } finally {
            $lock->release();
        }
    }

    // Read again under the slot lock, because a job that finished after the first read cleared its mark and freed its lock, and a turn that waits for its prepared merge must stay.
    private function stillMarksItsJobStarted(LandingSlot $read): bool
    {
        $holder = $this->slots->holderOf($read->project);

        return $holder?->turn === $read->turn && $holder->jobStartedAt instanceof DateTimeImmutable;
    }
}
