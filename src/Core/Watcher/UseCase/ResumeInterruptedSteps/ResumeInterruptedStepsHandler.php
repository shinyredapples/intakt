<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Doctrine\DBAL\Connection;
use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\OutageEnded;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Outage\Contract\StepResumed;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\InterruptedStep;
use Intakt\Core\Review\Contract\InterruptedSteps;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Uid\Uuid;

// An outage is a wait: a failed check counts nothing and backs off nothing, and the first passing check resumes every waiting step, so the poll is the only clock.
#[AsCommandHandler(handles: ResumeInterruptedSteps::class)]
final readonly class ResumeInterruptedStepsHandler
{
    // One name for every poll, because two polls that both read the outage open would end it twice and resume each step twice.
    public const string LOCK = 'watcher-resume-interrupted-steps';

    public function __construct(
        private WatcherLedger $ledger,
        private InterruptedSteps $steps,
        private Connectivity $connectivity,
        private LockFactory $locks,
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(): void
    {
        $lock = $this->locks->createLock(self::LOCK);

        // Tried without waiting, because the next poll comes in seconds and reads the same state.
        if (!$lock->acquire(false)) {
            return;
        }

        try {
            $this->resumeOnceOnline();
        } finally {
            $lock->release();
        }
    }

    private function resumeOnceOnline(): void
    {
        $outage = $this->ledger->openOutage();
        $waiting = $this->stepsNotYetResumed();

        // The probe runs only while there is something to end or resume, so a healthy install sends no probe at all.
        if (!$outage instanceof Uuid && [] === $waiting) {
            return;
        }

        if (Reachability::Online !== $this->connectivity->reachability()) {
            return;
        }

        // One transaction, so the online state, each resume message and its step_resumed row are stored together or not at all.
        $this->connection->transactional(fn () => $this->endAndResume($outage, $waiting));
    }

    /**
     * @return list<InterruptedStep>
     */
    private function stepsNotYetResumed(): array
    {
        return array_values(array_filter($this->steps->waiting(), fn (InterruptedStep $step): bool => !$this->ledger->resumeSent($step)));
    }

    /**
     * @param list<InterruptedStep> $waiting
     */
    private function endAndResume(?Uuid $outage, array $waiting): void
    {
        // Read again after the check, because an outage a reviewer recorded during it is newer than this check's answer and waits for a check of its own.
        if (!$this->sameOutage($outage, $this->ledger->openOutage())) {
            return;
        }

        // Names the outage it ends, because a database that reads only committed rows lets a reviewer commit a newer began row between that read and this write, and the newer outage must stay open.
        if ($outage instanceof Uuid) {
            $this->ledger->outageEnded($outage, OutageEnded::online($this->clock->now()));
        }

        foreach ($waiting as $step) {
            $this->resume($step);
        }
    }

    private function sameOutage(?Uuid $before, ?Uuid $now): bool
    {
        return $before instanceof Uuid ? $now instanceof Uuid && $before->equals($now) : !$now instanceof Uuid;
    }

    private function resume(InterruptedStep $step): void
    {
        $this->steps->resume($step);
        $this->ledger->stepResumed(new StepResumed($step->step, $step->session, $step->interruption));
    }
}
