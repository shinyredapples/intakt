<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ChangedHeads;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

#[CoversClass(ChangedHeads::class)]
final class QueueFailureStatusTest extends TestCase
{
    public function testTheStatusPassStillSeesAnOpenChangeAfterQueueFailure(): void
    {
        $fixture = new WatchPullRequestsHandlerTest('testAPullRequestWhoseHeadIsNotDueTakesTheStatusOfItsStoredRoundOnTheNextPass');
        new ReflectionMethod($fixture, 'setUp')->invoke($fixture);
        new ReflectionMethod($fixture, 'startRoundOnGreenHead')->invoke($fixture);
        $listing = new ReflectionProperty($fixture, 'listing')->getValue($fixture);
        $db = new ReflectionProperty($fixture, 'entities')->getValue($fixture)->getConnection();
        $labels = new ReflectionProperty($fixture, 'statusLabels')->getValue($fixture);
        self::assertSame(['status:in-review'], $labels->on('7'));

        new ReflectionProperty($fixture, 'roundStatus')->setValue($fixture, ReviewStatus::WaitingOnYou);
        $db->executeStatement("CREATE TRIGGER reject_queue BEFORE UPDATE ON review_lane_head
            BEGIN SELECT RAISE(ABORT, 'queue temporarily unavailable'); END");
        $pending = new ReflectionClass($fixture)->getConstant('PENDING');
        $listing->opens('alpha', RecordedForge::change('7', $pending, '2026-11-02T10:00:30Z'));
        new ReflectionMethod($fixture, 'tick')->invoke($fixture);

        self::assertSame(['status:waiting-on-you'], $labels->on('7'));
    }
}
