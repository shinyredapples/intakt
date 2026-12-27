<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Doctrine\DBAL\Exception;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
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

// Takes no review slot and no lane lock, because a wait for CI holds nothing, and a head that conflicts with main never waits for CI at all; it moves no look-again time either, because the admission step decides that: see docs/design/05-architecture/08-merge.md.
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
        private HoldForOpenBlocker $holds,
        private TakeConflictPath $conflictPath,
    ) {
    }

    public function __invoke(ReviewLaneHead $queued): HeadLook
    {
        return $this->lookedAt($queued)->look;
    }

    public function lookedAt(ReviewLaneHead $queued): LookedHead
    {
        // Taken before the read, because a look that starts later sees CI at least as new, so its number orders two looks that write in the other order than they read; times the forge reports cannot, since a re-run on GitHub keeps its creation time.
        $number = $this->heads->startLook($queued);

        return $this->found($queued, $number)->numbered($number);
    }

    private function found(ReviewLaneHead $queued, ?int $number): LookedHead
    {
        if (($this->conflictPath)($queued, $number)) {
            return new LookedHead($queued, HeadLook::Conflicting, null, $queued->blocker);
        }

        $ci = $this->read($queued);

        // A look without a number found its entry replaced or taken, so it has nothing to write.
        $looked = null !== $number ? $this->record($queued, $ci, $number) : new LookedHead($queued, $this->lookOf($ci), null, $queued->blocker);

        // After the first-green write and outside its lock, because the forge reads are slow and only the one look that recorded the first green asks, so a later green look of the same head marks nothing again and goes first by the recorded mark.
        $confirmed = $looked->firstGreenAt instanceof DateTimeImmutable && $this->confirmedBlocker($queued, $looked->firstGreenAt);

        return $confirmed ? new LookedHead($looked->head, $looked->look, $looked->firstGreenAt, true) : $looked;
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
    private function record(ReviewLaneHead $queued, ?CiState $ci, int $number): LookedHead
    {
        $now = $this->clock->now();

        $look = $this->lookOf($ci);

        if (HeadLook::Finished === $look) {
            return new LookedHead($queued, $look, $this->firstGreen($queued, $now, $number), $queued->blocker);
        }

        // Only red clears the mark, because a failed read or a running rerun is no proof that a head an earlier look found green turned red.
        if (HeadLook::Failed === $look && $ci instanceof CiState) {
            return $this->sendBackRed($queued, $number, $ci);
        }

        match ($look) {
            HeadLook::Pending => $this->heads->recordPending($queued, $now, $number),
            HeadLook::NoRuns => ($this->missedStart)(new NoRunsLook($queued, $number, $now)),
            HeadLook::Failed, HeadLook::Unread, HeadLook::Conflicting => null,
        };

        return new LookedHead($queued, $look, null, $queued->blocker);
    }

    private function firstGreen(ReviewLaneHead $queued, DateTimeImmutable $now, int $number): ?DateTimeImmutable
    {
        return $this->heads->recordFinished($queued, $now, $number) ? $now : null;
    }

    private function lookOf(?CiState $ci): HeadLook
    {
        return $ci instanceof CiState ? HeadLook::of($ci) : HeadLook::Unread;
    }

    // Recorded only after the marks are written, so a head goes first only while people can see why.
    private function confirmedBlocker(ReviewLaneHead $queued, DateTimeImmutable $greenAt): bool
    {
        if (!($this->blockers)($queued, $greenAt)) {
            return false;
        }

        try {
            $this->heads->recordBlocker($queued);
        } catch (Exception $failure) {
            // The first green is already written, so a thrown write would stop the project's admission and no later look would ask again; the head keeps its ordinary place instead.
            $this->logger->error('Could not record a confirmed blocker in the review lane, so it goes in ordinary order.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'exception' => $failure]);

            return false;
        }

        return true;
    }

    // Marked first, so a send-back that cannot happen now, or a head an open blocker holds, still stays out of the review cap. A held head stays queued and due with no rerun, so the next look decides again once the blocker is no longer open. A head that waits on a rerun of its failed jobs is read again, because the rerun restarted its pending time, and admission by age must count from there.
    private function sendBackRed(ReviewLaneHead $queued, int $number, CiState $ci): LookedHead
    {
        $this->heads->recordFailed($queued, $number);
        $held = ($this->holds)($queued, $number, $ci);
        $waiting = !$held && ($this->sendBack)($queued, $number, $ci) ? $this->heads->current($queued) : null;

        return $waiting instanceof ReviewLaneHead
            ? new LookedHead($waiting, HeadLook::Pending, null, $waiting->blocker)
            : new LookedHead($queued, HeadLook::Failed, null, $queued->blocker);
    }
}
