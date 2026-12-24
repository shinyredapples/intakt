<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\ReviewerForLoop\Domain;

use DateTimeImmutable;
use Intakt\Core\ReviewerForLoop\Domain\TaskHandOver;
use Intakt\Core\ReviewerForLoop\Domain\TaskOutcomes;
use Intakt\Core\ReviewerForLoop\Domain\TaskReport;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TaskReport::class)]
#[CoversClass(TaskOutcomes::class)]
#[CoversClass(TaskHandOver::class)]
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

    /**
     * @param list<int>          $builds
     * @param list<int>          $sendBacks
     * @param list<TaskHandOver> $handOvers
     */
    private function report(array $builds, array $sendBacks, array $handOvers): TaskReport
    {
        return new TaskReport(Week::endingAt(new DateTimeImmutable('2026-12-21T00:00:00Z')), $builds, $sendBacks, $handOvers);
    }
}
