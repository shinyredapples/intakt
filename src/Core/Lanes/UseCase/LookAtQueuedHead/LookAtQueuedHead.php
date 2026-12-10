<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\NoRunsLook;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\RedCiCause;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

// Takes no review slot and no lane lock, because a wait for CI holds nothing; it moves no look-again time either, because the admission step decides that: see docs/design/05-architecture/08-merge.md.
final readonly class LookAtQueuedHead
{
    public function __construct(
        private HeadChecks $forge,
        private ReviewLaneHeads $heads,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private HandleMissedCiStart $missedStart,
        private SendBackRedCi $sendBack,
        private OpenChanges $changes,
    ) {
    }

    public function __invoke(ReviewLaneHead $queued): HeadLook
    {
        // Taken before the read, because a look that starts later sees CI at least as new, so its number orders two looks that write in the other order than they read; times the forge reports cannot, since a re-run on GitHub keeps its creation time.
        $number = $this->heads->startLook($queued);
        $ci = $this->read($queued);

        // A look without a number found its entry replaced or taken, so it has nothing to write.
        if (null !== $number) {
            $this->record($queued, $ci, $number);
        }

        return $this->lookOf($ci);
    }

    private function read(ReviewLaneHead $queued): ?CiState
    {
        try {
            $ci = $this->forge->ciStateOf($queued->project, $queued->commitId());
        } catch (ForgeReadFailed $failure) {
            $this->logger->warning('Could not read the CI of a queued head.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'reason' => $failure->getMessage()]);

            return null;
        }

        if (!$this->answersFor($queued, $ci)) {
            return null;
        }

        return CiRunState::Cancelled !== $ci->decidingState() || $this->isStillTheHeadOf($queued) ? $ci : null;
    }

    // A push after the head was queued cancels its run and starts the replacement on the new head, out of the CI read's sight, so the cancellation sends back only a head that a listing read after the CI read still names; any other answer counts as no read, and the next listing queues the new head.
    private function isStillTheHeadOf(ReviewLaneHead $queued): bool
    {
        try {
            $open = $this->changes->listOpen($queued->project, null)->changes();
        } catch (ForgeReadFailed|ForgeRateLimited $failure) {
            $this->logger->warning('Could not list the pull requests to confirm a cancelled queued head.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'reason' => $failure->getMessage()]);

            return false;
        }

        if (array_any($open, static fn (OpenChange $change): bool => ChangeAddress::sameChange($change->id->value, $queued->change) && $change->head->equals($queued->commitId()))) {
            return true;
        }

        $this->logger->info('A cancelled queued head is no longer its pull request\'s head, so it is not sent back.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head]);

        return false;
    }

    // The forge's answer is untrusted, so an answer about another head counts as no read at all.
    private function answersFor(ReviewLaneHead $queued, CiState $ci): bool
    {
        if ($ci->head->equals($queued->commitId())) {
            return true;
        }

        $this->logger->warning('The forge answered the CI of another head.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'answered' => $ci->head->hash]);

        return false;
    }

    // The clock is read once, after the forge read, so every time the look writes is no earlier than what it saw.
    private function record(ReviewLaneHead $queued, ?CiState $ci, int $number): void
    {
        $now = $this->clock->now();

        match ($this->lookOf($ci)) {
            HeadLook::Pending => $this->heads->recordPending($queued, $now, $number),
            HeadLook::Finished => $this->heads->recordFinished($queued, $now, $number),
            // Only red clears the mark, because a failed read or a running rerun is no proof that a head an earlier look found green turned red.
            HeadLook::Failed => $this->sendBackRed($queued, $number, CiRunState::Cancelled === $ci?->decidingState() ? RedCiCause::CiCancelled : RedCiCause::CiFailed),
            HeadLook::NoRuns => ($this->missedStart)(new NoRunsLook($queued, $number, $now)),
            HeadLook::Unread => null,
        };
    }

    private function lookOf(?CiState $ci): HeadLook
    {
        return $ci instanceof CiState ? HeadLook::of($ci) : HeadLook::Unread;
    }

    // Marked first, so a send-back that cannot happen now still leaves the head out of the review cap.
    private function sendBackRed(ReviewLaneHead $queued, int $number, RedCiCause $cause): void
    {
        $this->heads->recordFailed($queued, $number);
        ($this->sendBack)($queued, $number, $cause);
    }
}
