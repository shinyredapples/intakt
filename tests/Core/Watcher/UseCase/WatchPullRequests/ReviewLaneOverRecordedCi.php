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
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\SendBackRedCi;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\QueuePushedHead;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Tests\Core\Lanes\UseCase\AdmitToReviewLane\QueuedCycleHandOvers;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoBlockerDetection;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoMainConflicts;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoMainToHold;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoTransientRetries;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\UncountedFailedJobs;
use Intakt\Tests\Core\Merge\NothingLands;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

// The review lane a hand-wired watcher queues its pushes in and asks for admission, over the CI the test recorded, so its ticks start only the rounds the lane admits.
final readonly class ReviewLaneOverRecordedCi
{
    public function __construct(
        private HeadChecks $checks,
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private PublicationHolds $holds,
        private LockFactory $laneLock,
        private CiStartNudges $nudges,
        private ChangeRequests $requests,
        private ChangeHeads $changes,
    ) {
    }

    public function queue(): QueuePushedHead
    {
        return new QueuePushedHead($this->heads(), $this->clock, $this->logger, new NothingLands());
    }

    public function admission(): AdmitToReviewLane
    {
        $look = new LookAtQueuedHead($this->checks, $this->heads(), $this->clock, $this->logger, new HandleMissedCiStart($this->nudges, $this->heads(), new InMemoryLedger(), $this->logger), new SendBackRedCi(new UncountedFailedJobs(), $this->heads(), new InMemoryLedger(), $this->requests, $this->holds, StoredSerializerFactory::create(), $this->logger, NoTransientRetries::create($this->entities), NoMainToHold::create()), $this->changes, NoBlockerDetection::create(), NoBlockerDetection::holding(), NoMainConflicts::create($this->heads()));
        $cycles = new ReviewCycles($this->requests, $this->holds, $this->heads(), new InMemoryLedger(), new QueuedCycleHandOvers(), $this->logger, 3);

        return new AdmitToReviewLane($look, $this->heads(), new ReviewAdmission(), $cycles, $this->laneLock, $this->clock);
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->entities);
    }
}
