<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Review\Contract\CatchUpEnded;
use Intakt\Core\Review\Contract\CatchUpTaskSettled;
use Intakt\Core\Review\Contract\CatchUpTaskUnfiled;
use Intakt\Core\Review\Infrastructure\LandedRepository;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ReviewTextHoldsSecret;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

// Called only under the lock of RunCatchUpHandler, because the ledger alone says which rejections still owe a task.
final readonly class CatchUpTasks
{
    public function __construct(
        private DueCatchUps $due,
        private LandedRepository $repository,
        private WorkSource $tasks,
        private RoundLedger $ledger,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    // Every rejection without a settled task and not only the newest, because a worker that died after it recorded one filed nothing or did not say so.
    public function fileOwed(): void
    {
        foreach ($this->due->histories() as $catchUp) {
            $owed = $catchUp->owedTask();

            if (true === $owed?->mayBeTriedAt($this->clock->now())) {
                $this->file($owed);
            }
        }
    }

    // This run's rejection alone, because fileOwed() went through every other one at the start of this message and a refused or rate-limited forge gets its next try with a later message. Read back, because only the stored findings are redacted.
    public function fileOwedBy(CatchUpEnded $ended): void
    {
        foreach ($this->due->histories() as $catchUp) {
            $owed = $catchUp->owedTask();

            if ($owed?->rejection->run === $ended->run) {
                $this->file($owed);

                return;
            }
        }
    }

    private function file(OwedTask $owed): void
    {
        $due = $owed->due;
        $rejection = $owed->rejection;

        try {
            $this->repository->confirm($due->project, $due->change);
            $settled = CatchUpTaskSettled::filed($rejection, $this->tasks->fileFollowUp($due->project, CatchUpTaskText::of($due, $rejection, $this->clock->now())));
        } catch (ReviewTextHoldsSecret $held) {
            $settled = CatchUpTaskSettled::refused($rejection, $held->getMessage());
        } catch (ForgeRateLimited|ForgeReadFailed|ForgeWriteFailed $failed) {
            // Never a failed run, because the reviewer did its part and only the forge did not; a later message tries again.
            $this->logger->warning('The task of the catch-up review of {change} by {role} is not filed yet: {reason}', ['change' => $due->change, 'role' => $due->role, 'reason' => $failed->getMessage()]);
            $this->recordOnceOverdue($owed, $failed->getMessage());

            return;
        }

        $this->ledger->catchUpTaskSettled($settled);
    }

    // Not in the first hour, because a forge that is back within it needs neither a longer wait nor the owner. After the try and not before it, because a worker that died during a try may have filed the task, which the next message must find instead of an hour later.
    private function recordOnceOverdue(OwedTask $owed, string $reason): void
    {
        $now = $this->clock->now();

        if ($owed->isOverdueAt($now)) {
            $this->ledger->catchUpTaskUnfiled(CatchUpTaskUnfiled::of($owed->rejection, $reason, $now));
        }
    }
}
