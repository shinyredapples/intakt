<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Infrastructure\CiReruns;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\RetryTransientCi;
use Intakt\Plugin\Forge\Contract\FailedCiRun;
use Intakt\Plugin\Forge\Contract\FailedJobReruns;
use LogicException;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// For the lane tests whose red heads show no transient failure: a rerun the forge was asked for would fail the test loudly.
final class NoTransientRetries
{
    public static function create(EntityManagerInterface $entities): RetryTransientCi
    {
        return new RetryTransientCi(self::noReruns(), new CiReruns($entities), new ReviewLaneHeads($entities), new LockFactory(new InMemoryStore()), new MockClock(), new NullLogger(), []);
    }

    private static function noReruns(): FailedJobReruns
    {
        return new class implements FailedJobReruns {
            public function rerunFailedJobsOf(string $project, FailedCiRun $run): void
            {
                throw new LogicException('No rerun is asked for without a transient failure.');
            }
        };
    }
}
