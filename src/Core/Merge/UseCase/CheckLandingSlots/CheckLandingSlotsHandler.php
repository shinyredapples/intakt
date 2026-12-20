<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\CheckLandingSlots;

use DateTimeImmutable;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Symfony\Component\Clock\ClockInterface;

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
    ) {
    }

    public function __invoke(): void
    {
        $ceiling = $this->clock->now()->modify('-'.self::WAIT_CEILING);

        foreach ($this->slots->held() as $holder) {
            if (null !== $holder->takenAt && $holder->takenAt <= $ceiling) {
                $this->release($holder, LandingRelease::WaitCeiling);

                continue;
            }

            $this->releaseIfItsJobDied($holder);
        }
    }

    private function release(LandingSlot $holder, LandingRelease $why): void
    {
        $this->slots->inTurnOf($holder->project, fn (): bool => $this->turns->release(new ChangeHead($holder->project, (string) $holder->change, $holder->head), $why));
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
