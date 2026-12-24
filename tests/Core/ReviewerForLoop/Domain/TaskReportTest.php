<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\ReviewerForLoop\Domain;

use DateTimeImmutable;
use Intakt\Core\ReviewerForLoop\Domain\MergedTask;
use Intakt\Core\ReviewerForLoop\Domain\MergedTasks;
use Intakt\Core\ReviewerForLoop\Domain\TaskHandOver;
use Intakt\Core\ReviewerForLoop\Domain\TaskOutcomes;
use Intakt\Core\ReviewerForLoop\Domain\TaskReport;
use Intakt\Core\ReviewerForLoop\Domain\TaskTokens;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TaskReport::class)]
#[CoversClass(TaskOutcomes::class)]
#[CoversClass(TaskHandOver::class)]
#[CoversClass(MergedTasks::class)]
#[CoversClass(MergedTask::class)]
#[CoversClass(TaskTokens::class)]
#[UsesClass(Week::class)]
final class TaskReportTest extends TestCase
{
    public function testEachTaskIsListedOnceByNumberWithItsOwnCounts(): void
    {
        $report = $this->report([42, 7, 42], [42], [new TaskHandOver(9, 'review_budget')]);

        self::assertEquals([
            new TaskOutcomes(7, 1, 0, []),
            new TaskOutcomes(9, 0, 0, ['review_budget' => 1]),
            new TaskOutcomes(42, 2, 1, []),
        ], $report->tasks());
    }

    public function testHandOversAreTotalledByCauseOverAllTasks(): void
    {
        $report = $this->report([], [], [
            new TaskHandOver(7, 'split_tier'),
            new TaskHandOver(7, 'review_cycles'),
            new TaskHandOver(42, 'split_tier'),
        ]);

        self::assertSame(['review_cycles' => 1, 'split_tier' => 2], $report->handOversByCause());
    }

    public function testBuildsAndSendBacksAreTotalledOverAllTasks(): void
    {
        $report = $this->report([42, 7, 42], [42, 7], []);

        self::assertSame([3, 2], [$report->builds(), $report->sendBacks()]);
    }

    public function testATaskMergedWithoutAnotherEventInTheWeekIsListed(): void
    {
        $merged = new MergedTask(42, 1, TaskTokens::counted(100));

        self::assertEquals([new TaskOutcomes(42, 0, 0, [], $merged)], $this->reportOfMerged([], $merged)->tasks());
    }

    public function testTheAveragesDivideByTheMergedTasksOnly(): void
    {
        $merged = $this->reportOfMerged([7, 9, 42], new MergedTask(7, 1, TaskTokens::counted(100)), new MergedTask(42, 2, TaskTokens::counted(201)))->merged;

        self::assertSame(1.5, $merged->cyclesPerTask());
        self::assertEquals(TaskTokens::counted(151), $merged->tokensPerTask());
    }

    public function testOneIncompleteCountMakesTheAverageAMinimum(): void
    {
        $merged = $this->reportOfMerged([], new MergedTask(7, 1, TaskTokens::counted(100)), new MergedTask(42, 1, TaskTokens::atLeast(50)))->merged;

        self::assertEquals(TaskTokens::atLeast(75), $merged->tokensPerTask());
    }

    public function testAFractionalAverageOfAnIncompleteCountIsRoundedDown(): void
    {
        $merged = $this->reportOfMerged([], new MergedTask(7, 1, TaskTokens::counted(100)), new MergedTask(42, 1, TaskTokens::atLeast(51)))->merged;

        self::assertEquals(TaskTokens::atLeast(75), $merged->tokensPerTask());
    }

    public function testASumAtTheLargestIntegerIsStillExact(): void
    {
        $merged = $this->reportOfMerged([], new MergedTask(7, 1, TaskTokens::counted(PHP_INT_MAX - 1)), new MergedTask(42, 1, TaskTokens::counted(1)))->merged;

        self::assertEquals(TaskTokens::counted(intdiv(PHP_INT_MAX, 2) + 1), $merged->tokensPerTask());
    }

    public function testASumPastTheLargestIntegerIsAMinimum(): void
    {
        $merged = $this->reportOfMerged([], new MergedTask(7, 1, TaskTokens::counted(PHP_INT_MAX)), new MergedTask(42, 1, TaskTokens::counted(1)))->merged;

        self::assertEquals(TaskTokens::atLeast(intdiv(PHP_INT_MAX, 2)), $merged->tokensPerTask());
    }

    public function testTheAverageOfOneTaskIsItsExactCount(): void
    {
        self::assertEquals(TaskTokens::counted(PHP_INT_MAX), $this->reportOfMerged([], new MergedTask(7, 1, TaskTokens::counted(PHP_INT_MAX)))->merged->tokensPerTask());
    }

    public function testAWeekWithoutMergesHasNoAverage(): void
    {
        $merged = $this->reportOfMerged([42])->merged;

        self::assertNull($merged->cyclesPerTask());
        self::assertNull($merged->tokensPerTask());
    }

    /**
     * @param list<int>          $builds
     * @param list<int>          $sendBacks
     * @param list<TaskHandOver> $handOvers
     */
    private function report(array $builds, array $sendBacks, array $handOvers): TaskReport
    {
        return new TaskReport(Week::endingAt(new DateTimeImmutable('2026-12-21T00:00:00Z')), $builds, $sendBacks, $handOvers, new MergedTasks([], 0));
    }

    /**
     * @param list<int> $builds
     */
    private function reportOfMerged(array $builds, MergedTask ...$merged): TaskReport
    {
        return new TaskReport(Week::endingAt(new DateTimeImmutable('2026-12-21T00:00:00Z')), $builds, [], [], new MergedTasks(array_values($merged), 0));
    }
}
