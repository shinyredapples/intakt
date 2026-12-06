<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource\Domain;

use Closure;
use Intakt\Plugin\GitHubWorkSource\Domain\ItemReading;
use Intakt\Plugin\GitHubWorkSource\Domain\QueuedIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\WaitingTasks;
use Intakt\Tests\Plugin\GitHubWorkSource\Issues;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WaitingTasks::class)]
#[UsesClass(QueuedIssue::class)]
#[UsesClass(ItemReading::class)]
final class WaitingTasksTest extends TestCase
{
    public function testEveryTaskBehindATaskThroughTheWholeChainCounts(): void
    {
        $counts = WaitingTasks::behind([$this->task(1), $this->task(2, [1]), $this->task(3, [2]), $this->task(4)], $this->asWritten());

        self::assertSame([1 => 2, 2 => 1, 3 => 0, 4 => 0], $counts);
    }

    public function testAWaitCountsForEveryTaskItStandsFor(): void
    {
        $counts = WaitingTasks::behind([$this->task(1), $this->task(2), $this->task(3, [50])], static fn (QueuedIssue $waiting, int $number): array => 50 === $number ? [1, 2] : [$number]);

        self::assertSame([1 => 1, 2 => 1, 3 => 0], $counts);
    }

    public function testAWaitThatStandsForNoTaskCountsForNone(): void
    {
        $counts = WaitingTasks::behind([$this->task(1), $this->task(2, [50])], static fn (QueuedIssue $waiting, int $number): array => []);

        self::assertSame([1 => 0, 2 => 0], $counts);
    }

    public function testATaskBehindADiamondOfWaitsCountsOnce(): void
    {
        $counts = WaitingTasks::behind([$this->task(1), $this->task(2, [1]), $this->task(3, [1]), $this->task(4, [2, 3])], $this->asWritten());

        self::assertSame([1 => 3, 2 => 1, 3 => 1, 4 => 0], $counts);
    }

    public function testATaskWaitingOnItselfDoesNotCountItself(): void
    {
        $counts = WaitingTasks::behind([$this->task(1, [1])], $this->asWritten());

        self::assertSame([1 => 0], $counts);
    }

    public function testAWaitCycleCountsEachTaskOnce(): void
    {
        $counts = WaitingTasks::behind([$this->task(1, [2]), $this->task(2, [1]), $this->task(3, [1])], $this->asWritten());

        self::assertSame([1 => 2, 2 => 2, 3 => 0], $counts);
    }

    /**
     * @return Closure(QueuedIssue, int): list<int>
     */
    private function asWritten(): Closure
    {
        return static fn (QueuedIssue $waiting, int $number): array => [$number];
    }

    /**
     * @param list<int> $waitsFor
     */
    private function task(int $number, array $waitsFor = []): QueuedIssue
    {
        return new QueuedIssue(new ItemReading(Issues::task($number), $waitsFor, [], []));
    }
}
