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

// Every waiting phase has a ceiling (docs/design/02-principles.md, a wait has a ceiling), so a holder that never lands cannot keep every other head of its project from landing.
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

    // One project at a time, because a release or a landing lock that keeps failing in one project must not keep the projects after it from recovering their slots; the next check tries it again.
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

    // By the take that was read, so a holder that gave the slot back and took it again since this check read it keeps its new take.
    private function release(LandingSlot $holder, LandingRelease $why): void
    {
        $this->slots->inTurnOf($holder->project, fn (): bool => $this->turns->releaseTurn($holder, $why));
    }

    // Only a job that started counts, because a landing job still queued behind other work holds no lock yet and has not died; a lock another worker holds is a job still running.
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
            $this->release($holder, LandingRelease::JobDied);
        } finally {
            $lock->release();
        }
    }
}
