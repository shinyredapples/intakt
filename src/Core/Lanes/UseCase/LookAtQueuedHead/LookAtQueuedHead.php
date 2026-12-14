<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\NoRunsLook;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeIdEmpty;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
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
        private ChangeHeads $changes,
        private MarkConfirmedBlocker $blockers,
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
        } catch (ForgeReadFailed|ForgeRateLimited $failure) {
            // A forge pause counts as no read like a failed one, so one head the pause refuses keeps no other head of the turn from being admitted.
            $this->logger->warning('Could not read the CI of a queued head.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'reason' => $failure->getMessage()]);

            return null;
        }

        return $this->answersFor($queued, $ci) && (CiRunState::Cancelled !== $ci->decidingState() || $this->isStillTheHeadOf($queued)) ? $ci : null;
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

    // A push after the head was queued cancels its run, so the head must still be its pull request's.
    private function isStillTheHeadOf(ReviewLaneHead $queued): bool
    {
        try {
            $still = $this->changes->isHeadOf($queued->project, new ChangeId($queued->change), $queued->commitId());
        } catch (ForgeReadFailed|ForgeRateLimited|ChangeIdEmpty $failure) {
            $this->logger->warning('Could not confirm a cancelled queued head.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'reason' => $failure->getMessage()]);

            return false;
        }

        if (!$still) {
            $this->logger->info('A cancelled queued head moved on, so it is not sent back.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head]);
        }

        return $still;
    }

    // The clock is read once, after the forge read, so every time the look writes is no earlier than what it saw.
    private function record(ReviewLaneHead $queued, ?CiState $ci, int $number): void
    {
        $now = $this->clock->now();

        match ($this->lookOf($ci)) {
            HeadLook::Pending => $this->heads->recordPending($queued, $now, $number),
            HeadLook::Finished => $ci instanceof CiState ? $this->recordGreen($queued, $now, $number, $ci) : null,
            // Only red clears the mark, because a failed read or a running rerun is no proof that a head an earlier look found green turned red.
            HeadLook::Failed => $ci instanceof CiState ? $this->sendBackRed($queued, $number, $ci) : null,
            HeadLook::NoRuns => ($this->missedStart)(new NoRunsLook($queued, $number, $now)),
            HeadLook::Unread => null,
        };
    }

    private function lookOf(?CiState $ci): HeadLook
    {
        return $ci instanceof CiState ? HeadLook::of($ci) : HeadLook::Unread;
    }

    // Only the look whose write first finds the head green asks main's CI, so a green head waiting for a review slot costs no forge reads on every turn, and a green look that a newer red look outran marks nothing.
    private function recordGreen(ReviewLaneHead $queued, DateTimeImmutable $now, int $number, CiState $ci): void
    {
        if ($this->heads->recordFinished($queued, $now, $number)) {
            ($this->blockers)($queued, $ci);
        }
    }

    // Marked first, so a send-back that cannot happen now still leaves the head out of the review cap.
    private function sendBackRed(ReviewLaneHead $queued, int $number, CiState $ci): void
    {
        $this->heads->recordFailed($queued, $number);
        ($this->sendBack)($queued, $number, $ci);
    }
}
