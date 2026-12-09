<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\AdmitToReviewLane;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\ReviewCycles;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\QueuePushedHead;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

// The review lane as the install wires it, over a test's recorded CI and clock, so a watcher tick queues and admits heads through the production path.
final readonly class InstalledReviewLane
{
    // Three, the install's default review cycle limit less one, so no test head runs out of cycles.
    private const int REVIEW_CYCLE_LIMIT = 3;

    public function __construct(
        private EntityManagerInterface $entities,
        private HeadChecks $checks,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private LockFactory $locks,
        private PublicationHolds $publications,
        private ChangeRequests $requests,
        private CiStartNudges $nudges,
    ) {
    }

    public function queue(): QueuePushedHead
    {
        return new QueuePushedHead($this->heads(), $this->clock, $this->logger);
    }

    public function admission(): AdmitToReviewLane
    {
        $look = new LookAtQueuedHead($this->checks, $this->heads(), $this->clock, $this->logger, new HandleMissedCiStart($this->nudges, $this->heads(), new InMemoryLedger(), $this->logger));
        $cycles = new ReviewCycles($this->requests, $this->publications, $this->heads(), new InMemoryLedger(), $this->logger, self::REVIEW_CYCLE_LIMIT);

        return new AdmitToReviewLane($look, $this->heads(), new ReviewAdmission(), $cycles, $this->locks, $this->clock);
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->entities);
    }
}
