<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

// Takes no review slot and no lane lock, because a wait for CI holds nothing: see docs/design/05-architecture/08-merge.md.
final readonly class LookAtQueuedHead
{
    // 30 seconds because it is the first delay of the pending-aware re-checks in docs/design/05-architecture/08-merge.md.
    private const int LOOK_AGAIN_AFTER_SECONDS = 30;

    public function __construct(
        private HeadChecks $forge,
        private ReviewLaneHeads $heads,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ReviewLaneHead $queued): HeadLook
    {
        $ci = $this->read($queued);
        $look = $ci instanceof CiState ? HeadLook::of($ci) : HeadLook::Unread;
        $newestRun = $ci instanceof CiState ? $this->newestRunOf($ci) : null;
        $now = $this->clock->now();

        if (HeadLook::Pending === $look) {
            $this->heads->recordPending($queued, $now);
        }

        if (HeadLook::Finished === $look && $newestRun instanceof DateTimeImmutable) {
            $this->heads->recordFinished($queued, $now, $newestRun);
        }

        // Only red clears the mark, because a failed read or a running rerun is no proof that a head an earlier look found green turned red.
        if (HeadLook::Failed === $look && $newestRun instanceof DateTimeImmutable) {
            $this->heads->recordFailed($queued, $newestRun);
        }

        if ($look->looksAgain()) {
            $this->heads->lookAgainAt($queued, $this->lookAgainAfter($now));
        }

        return $look;
    }

    private function read(ReviewLaneHead $queued): ?CiState
    {
        try {
            $ci = $this->forge->ciStateOf($queued->project, $queued->commitId());
        } catch (ForgeReadFailed $failure) {
            $this->logger->warning('Could not read the CI of a queued head.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'reason' => $failure->getMessage()]);

            return null;
        }

        return $this->answersFor($queued, $ci) ? $ci : null;
    }

    // Orders two reads by what the forge saw rather than by when each turn wrote, because a rerun or a late workflow always starts after the runs an older read saw.
    private function newestRunOf(CiState $ci): ?DateTimeImmutable
    {
        return array_reduce($ci->runs, static fn (?DateTimeImmutable $newest, CiRun $run): DateTimeImmutable => !$newest instanceof DateTimeImmutable || $run->startedAt > $newest ? $run->startedAt : $newest);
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

    private function lookAgainAfter(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->modify(sprintf('+%d seconds', self::LOOK_AGAIN_AFTER_SECONDS));
    }
}
