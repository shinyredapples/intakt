<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\UseCase\ReviewFlow;

use Intakt\Core\Maintainer\UseCase\ReviewFlow\MaintainerSchedule;
use Intakt\Core\Maintainer\UseCase\ReviewFlow\ReviewFlow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Scheduler\Generator\MessageGenerator;

#[CoversClass(MaintainerSchedule::class)]
#[UsesClass(ReviewFlow::class)]
final class MaintainerScheduleTest extends TestCase
{
    private const array PROJECTS = ['alpha' => [], 'beta' => []];

    public function testTheMaintainerScheduleSendsAReviewFlowForEachProjectOnceAWeek(): void
    {
        $clock = new MockClock('2026-12-01 10:00:00 UTC');
        $consumer = $this->consumer(new ArrayAdapter(), $clock);
        self::assertSame([], $this->projectsReviewed($consumer));

        $clock->modify('2026-12-07 05:59:00 UTC');
        self::assertSame([], $this->projectsReviewed($consumer));

        $clock->modify('2026-12-07 06:00:00 UTC');
        self::assertSame(['alpha', 'beta'], $this->projectsReviewed($consumer));

        $clock->modify('2026-12-13 23:00:00 UTC');
        self::assertSame([], $this->projectsReviewed($consumer));
    }

    public function testAConsumerThatRestartsEveryHourStillReachesTheWeeklyRun(): void
    {
        $state = new ArrayAdapter();
        $clock = new MockClock('2026-12-01 10:00:00 UTC');
        $reviewed = [];

        for ($hour = 0; $hour < 24 * 7; ++$hour) {
            $reviewed = [...$reviewed, ...$this->projectsReviewed($this->consumer($state, $clock))];
            $clock->modify('+1 hour');
        }

        self::assertSame(['alpha', 'beta'], $reviewed);
    }

    public function testWeeksMissedWhileNoConsumerRanAreReviewedOnceWhenOneStartsAgain(): void
    {
        $state = new ArrayAdapter();
        $clock = new MockClock('2026-12-01 10:00:00 UTC');
        self::assertSame([], $this->projectsReviewed($this->consumer($state, $clock)));

        $clock->modify('2026-12-22 10:00:00 UTC');

        self::assertSame(['alpha', 'beta'], $this->projectsReviewed($this->consumer($state, $clock)));
    }

    private function consumer(ArrayAdapter $state, MockClock $clock): MessageGenerator
    {
        return new MessageGenerator(new MaintainerSchedule(self::PROJECTS, $state), 'maintainer', $clock);
    }

    /**
     * @return list<string>
     */
    private function projectsReviewed(MessageGenerator $consumer): array
    {
        $projects = [];
        foreach ($consumer->getMessages() as $message) {
            self::assertInstanceOf(ReviewFlow::class, $message);
            $projects[] = $message->project;
        }
        sort($projects);

        return $projects;
    }
}
