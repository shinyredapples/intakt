<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Error;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ChangedHeads;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

#[CoversClass(ChangedHeads::class)]
final class InterruptedQueueHandoffTest extends TestCase
{
    public function testTheNextTickQueuesTheLatestHeadAfterAnInterruptionBeforeQueueing(): void
    {
        $fixture = new WatchPullRequestsHandlerTest('testTheLatestPushedHeadOfAChangeReplacesTheOneQueuedBeforeInTheReviewLane');
        new ReflectionMethod($fixture, 'setUp')->invoke($fixture);
        $listing = new ReflectionProperty($fixture, 'listing')->getValue($fixture);
        $db = new ReflectionProperty($fixture, 'entities')->getValue($fixture)->getConnection();
        $handler = new ReflectionProperty($fixture, 'handler')->getValue($fixture);
        $normal = new ReflectionProperty($handler, 'changed')->getValue($handler);
        $head = static fn (string $sha) => RecordedForge::change('1', $sha, '2026-11-02T09:00:00Z');
        $listing->opens('alpha', $head('a'));
        $normal->enqueue('alpha');

        $stop = new Error('interrupted at handoff');
        $queue = self::createStub(ReviewLaneQueue::class);
        $queue->method('queue')->willThrowException($stop);
        $arguments = array_map(
            static fn (string $name) => new ReflectionProperty($normal, $name)->getValue($normal),
            ['find', 'pending', 'ledger', 'connection', 'handedToIntakt'],
        );
        $interrupted = new ChangedHeads(...[...$arguments, $queue]);
        $listing->opens('alpha', $head('b'));

        try {
            $interrupted->enqueue('alpha');
            self::fail('Expected interruption');
        } catch (Error $failure) {
            self::assertSame($stop, $failure);
        }

        $normal->enqueue('alpha');
        self::assertSame(str_repeat('b', 40), $db->fetchOne('SELECT head FROM review_lane_head'));
    }
}
