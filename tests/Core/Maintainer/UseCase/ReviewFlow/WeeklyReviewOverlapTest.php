<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\UseCase\ReviewFlow;

use Intakt\Core\Maintainer\UseCase\ReviewFlow\MaintainerSchedule;
use Intakt\Core\Maintainer\UseCase\ReviewFlow\ReviewFlowDue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Scheduler\Generator\MessageGenerator;

#[CoversClass(MaintainerSchedule::class)]
#[UsesClass(ReviewFlowDue::class)]
final class WeeklyReviewOverlapTest extends TestCase
{
    private const array PROJECTS = ['alpha' => [], 'beta' => []];

    // The second poll runs while the first holds the lock between reading the checkpoint and saving it, the order in which two consumers without a lock would both send the week.
    public function testTwoConsumersSharingTheScheduleLockSendTheDueWeeklyReviewOnce(): void
    {
        $state = new ArrayAdapter();
        $locks = new LockFactory(new InMemoryStore());
        $clock = new MockClock('2026-12-07 05:59:00 UTC');
        $first = $this->consumer($state, $clock, $locks);
        $second = $this->consumer($state, $clock, $locks);
        self::assertSame([[], []], [$this->projectsReviewed($first->getMessages()), $this->projectsReviewed($second->getMessages())]);
        $clock->modify('+1 minute');

        $firstPoll = $first->getMessages();
        self::assertTrue($firstPoll->valid());
        $whileTheFirstSends = $this->projectsReviewed($second->getMessages());
        $sentByTheFirst = $this->projectsReviewed($firstPoll);
        $afterTheFirstSaved = $this->projectsReviewed($second->getMessages());

        self::assertSame([['alpha', 'beta'], [], []], [$sentByTheFirst, $whileTheFirstSends, $afterTheFirstSaved]);
    }

    private function consumer(ArrayAdapter $state, MockClock $clock, LockFactory $locks): MessageGenerator
    {
        return new MessageGenerator(new MaintainerSchedule(self::PROJECTS, $state, $locks), 'maintainer', $clock);
    }

    /**
     * @param iterable<object> $messages
     *
     * @return list<string>
     */
    private function projectsReviewed(iterable $messages): array
    {
        $projects = [];
        foreach ($messages as $message) {
            self::assertInstanceOf(ReviewFlowDue::class, $message);
            $projects[] = $message->project;
        }
        sort($projects);

        return $projects;
    }
}
