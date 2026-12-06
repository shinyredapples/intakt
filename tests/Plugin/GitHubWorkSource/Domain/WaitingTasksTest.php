<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource\Domain;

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
        $counts = WaitingTasks::behind([$this->task(1), $this->task(2, [1]), $this->task(3, [2]), $this->task(4)], []);

        self::assertSame([1 => 2, 2 => 1, 3 => 0, 4 => 0], $counts);
    }

    public function testAWaitOnTheOpenPullRequestOfATaskCountsForThatTask(): void
    {
        $counts = WaitingTasks::behind([$this->task(1), $this->task(2, [50])], [1 => [50]]);

        self::assertSame(1, $counts[1]);
    }

    public function testAWaitOnASecondPullRequestOfATaskCountsForThatTask(): void
    {
        $counts = WaitingTasks::behind([$this->task(1), $this->task(2), $this->task(3, [52])], [1 => [50], 2 => [51, 52]]);

        self::assertSame([1 => 0, 2 => 1, 3 => 0], $counts);
    }

    public function testAWaitOnAPullRequestThatClosesTwoTasksCountsForBoth(): void
    {
        $counts = WaitingTasks::behind([$this->task(1), $this->task(2), $this->task(3, [50])], [1 => [50], 2 => [50]]);

        self::assertSame([1 => 1, 2 => 1, 3 => 0], $counts);
    }

    public function testATaskBehindADiamondOfWaitsCountsOnce(): void
    {
        $counts = WaitingTasks::behind([$this->task(1), $this->task(2, [1]), $this->task(3, [1]), $this->task(4, [2, 3])], []);

        self::assertSame([1 => 3, 2 => 1, 3 => 1, 4 => 0], $counts);
    }

    public function testATaskWaitingOnItsOwnPullRequestDoesNotCountItself(): void
    {
        $counts = WaitingTasks::behind([$this->task(1, [50])], [1 => [50]]);

        self::assertSame([1 => 0], $counts);
    }

    public function testAWaitCycleCountsEachTaskOnce(): void
    {
        $counts = WaitingTasks::behind([$this->task(1, [2]), $this->task(2, [1]), $this->task(3, [1])], []);

        self::assertSame([1 => 2, 2 => 2, 3 => 0], $counts);
    }

    /**
     * @param list<int> $waitsFor
     */
    private function task(int $number, array $waitsFor = []): QueuedIssue
    {
        return new QueuedIssue(new ItemReading(Issues::task($number), $waitsFor, [], []));
    }
}
