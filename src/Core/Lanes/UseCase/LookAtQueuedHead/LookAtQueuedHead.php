<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

// Takes no review slot and no lane lock, because a wait for CI holds nothing, and moves no look-again time, because the admission decides which heads wait: see docs/design/05-architecture/08-merge.md.
final readonly class LookAtQueuedHead
{
    public function __construct(
        private HeadChecks $forge,
        private ReviewLaneHeads $heads,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ReviewLaneHead $queued): HeadLook
    {
        $look = $this->lookAt($queued);

        if (HeadLook::Pending === $look) {
            $this->heads->recordPending($queued, $this->clock->now());
        }

        return $look;
    }

    private function lookAt(ReviewLaneHead $queued): HeadLook
    {
        try {
            $ci = $this->forge->ciStateOf($queued->project, $queued->commitId());
        } catch (ForgeReadFailed $failure) {
            $this->logger->warning('Could not read the CI of a queued head.', ['project' => $queued->project, 'change' => $queued->change, 'head' => $queued->head, 'reason' => $failure->getMessage()]);

            return HeadLook::Unread;
        }

        return $this->answersFor($queued, $ci) ? HeadLook::of($ci) : HeadLook::Unread;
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
}
