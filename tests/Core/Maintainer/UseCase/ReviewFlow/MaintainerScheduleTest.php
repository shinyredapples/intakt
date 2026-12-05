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
final class MaintainerScheduleTest extends TestCase
{
    private const array PROJECTS = ['alpha' => [], 'beta' => []];

    public function testTheMaintainerScheduleSendsAReviewFlowDueForEachProjectOnTheHour(): void
    {
        $clock = new MockClock('2026-12-07 04:30:00 UTC');
        $consumer = $this->consumer(new ArrayAdapter(), $clock);

        self::assertSame([
            '2026-12-07 04:30' => [],
            '2026-12-07 05:59' => ['alpha', 'beta'],
            '2026-12-07 06:00' => ['alpha', 'beta'],
            '2026-12-07 06:59' => [],
        ], $this->projectsReviewedAt($consumer, $clock, '2026-12-07 04:30', '2026-12-07 05:59', '2026-12-07 06:00', '2026-12-07 06:59'));
    }

    public function testAConsumerThatRestartsEveryHourStillSendsEachHoursCheckOnce(): void
    {
        $state = new ArrayAdapter();
        $clock = new MockClock('2026-12-07 05:30:00 UTC');
        $reviewed = [];

        for ($hour = 0; $hour < 3; ++$hour) {
            $reviewed = [...$reviewed, ...$this->projectsReviewed($this->consumer($state, $clock)), ...$this->projectsReviewed($this->consumer($state, $clock))];
            $clock->modify('+1 hour');
        }

        self::assertSame(['alpha', 'beta', 'alpha', 'beta'], $reviewed);
    }

    public function testHoursMissedWhileNoConsumerRanAreCheckedOnceWhenOneStartsAgain(): void
    {
        $state = new ArrayAdapter();
        $clock = new MockClock('2026-12-01 10:00:00 UTC');
        self::assertSame([], $this->projectsReviewed($this->consumer($state, $clock)));

        $clock->modify('2026-12-22 10:00:00 UTC');

        self::assertSame(['alpha', 'beta'], $this->projectsReviewed($this->consumer($state, $clock)));
    }

    private function consumer(ArrayAdapter $state, MockClock $clock): MessageGenerator
    {
        return new MessageGenerator(new MaintainerSchedule(self::PROJECTS, $state, new LockFactory(new InMemoryStore())), 'maintainer', $clock);
    }

    /**
     * @return array<string, list<string>>
     */
    private function projectsReviewedAt(MessageGenerator $consumer, MockClock $clock, string ...$times): array
    {
        $reviewed = [];
        foreach ($times as $time) {
            $clock->modify($time.' UTC');
            $reviewed[$time] = $this->projectsReviewed($consumer);
        }

        return $reviewed;
    }

    /**
     * @return list<string>
     */
    private function projectsReviewed(MessageGenerator $consumer): array
    {
        $projects = [];
        foreach ($consumer->getMessages() as $message) {
            self::assertInstanceOf(ReviewFlowDue::class, $message);
            $projects[] = $message->project;
        }
        sort($projects);

        return $projects;
    }
}
