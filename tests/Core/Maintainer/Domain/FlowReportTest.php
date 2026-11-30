<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\Domain;

use DateTimeImmutable;
use Intakt\Core\Maintainer\Contract\HandOver;
use Intakt\Core\Maintainer\Contract\Holder;
use Intakt\Core\Maintainer\Contract\PriorityShare;
use Intakt\Core\Maintainer\Domain\FlowReport;
use Intakt\Plugin\WorkSource\Contract\Milestone;
use Intakt\Plugin\WorkSource\Contract\OpenTask;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\TaskNumber;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FlowReport::class)]
#[UsesClass(HandOver::class)]
#[UsesClass(Holder::class)]
#[UsesClass(PriorityShare::class)]
#[UsesClass(OpenWork::class)]
#[UsesClass(OpenTask::class)]
#[UsesClass(Milestone::class)]
#[UsesClass(TaskNumber::class)]
final class FlowReportTest extends TestCase
{
    private const float THIRD = 1 / 3;

    public function testAHandOverHoldsEveryOpenTaskBehindItThroughAChain(): void
    {
        $report = $this->report([$this->task(1), $this->task(2, [1]), $this->task(3, [2]), $this->task(4, [3])], [1]);

        self::assertSame([[1, 3]], $this->handOvers($report));
    }

    public function testHandOversAreRankedMostHeldFirstThenByTheLowerNumber(): void
    {
        $report = $this->report([$this->task(5), $this->task(3), $this->task(9), $this->task(6, [9]), $this->task(7, [9])], [3, 5, 9]);

        self::assertSame([[9, 2], [3, 0], [5, 0]], $this->handOvers($report));
    }

    public function testACycleOfWaitsCountsEachTaskOnceAndNeverTheHandOverItself(): void
    {
        $report = $this->report([$this->task(1, [3]), $this->task(2, [1]), $this->task(3, [2])], [1]);

        self::assertSame([[1, 2]], $this->handOvers($report));
    }

    public function testEachHandOverKeepsWhatItWaitsOn(): void
    {
        $report = FlowReport::of(new OpenWork([$this->task(1), $this->task(2)], []), [1 => Holder::Person, 2 => Holder::Session], new DateTimeImmutable('2026-11-20T10:00:00Z'));

        self::assertSame([Holder::Person, Holder::Session], array_map(static fn (HandOver $handOver): Holder => $handOver->holder, $report->handOvers));
    }

    public function testAParkedNumberThatIsNoOpenTaskIsNoHandOver(): void
    {
        $report = $this->report([$this->task(2, [1])], [1]);

        self::assertSame([], $report->handOvers);
    }

    public function testTwoMilestonesDueTheSameDayAreEachListedWithTheirOwnOpenTasks(): void
    {
        $due = new DateTimeImmutable('2026-11-01T08:00:00Z');
        $report = $this->report([$this->task(1), $this->task(2)], [], [new Milestone(4, 'v1', $due, [new TaskNumber(1)], 1), new Milestone(5, 'v2', $due, [new TaskNumber(2)], 1)]);

        self::assertSame([[4, 1], [5, 1]], array_map(static fn (Milestone $milestone): array => [$milestone->number, count($milestone->openTasks)], $report->overdueMilestones));
        self::assertSame([], $report->milestonesToClose);
    }

    public function testAMilestoneNotYetDueIsNotOverdue(): void
    {
        $report = $this->report([$this->task(1)], [], [new Milestone(4, 'v1', new DateTimeImmutable('2026-12-01T00:00:00Z'), [new TaskNumber(1)], 1), new Milestone(5, 'v2', null, [], 0)]);

        self::assertSame([], $report->overdueMilestones);
        self::assertSame([], $report->milestonesToClose);
    }

    public function testAnEmptyMilestonePastItsDueDateIsOneToClose(): void
    {
        $report = $this->report([], [], [new Milestone(4, 'v1', new DateTimeImmutable('2026-10-01T00:00:00Z'), [], 0)]);

        self::assertSame([4], array_map(static fn (Milestone $milestone): int => $milestone->number, $report->milestonesToClose));
        self::assertSame([], $report->overdueMilestones);
    }

    public function testAPastDueMilestoneHoldingOnlyItemsThatAreNoTaskIsNeitherOverdueWorkNorOneToClose(): void
    {
        $report = $this->report([], [], [new Milestone(4, 'v1', new DateTimeImmutable('2026-10-01T00:00:00Z'), [], 2)]);

        self::assertSame([], $report->overdueMilestones);
        self::assertSame([], $report->milestonesToClose);
    }

    public function testThePriorityMixGivesTheShareOfEachPriorityMostUrgentFirst(): void
    {
        $report = $this->report([$this->task(1, [], TaskPriority::Urgent), $this->task(2, [], TaskPriority::Low), $this->task(3), $this->task(4)], []);

        self::assertSame([['urgent', 1, 0.25], ['high', 0, 0.0], ['normal', 2, 0.5], ['low', 1, 0.25]], array_map(static fn (PriorityShare $share): array => [$share->priority->value, $share->openTasks, $share->share], $report->priorityMix));
    }

    public function testMoreUrgentTasksThanTheThresholdIsAFinding(): void
    {
        $report = $this->report([$this->task(1, [], TaskPriority::Urgent), $this->task(2, [], TaskPriority::Urgent), $this->task(3)], []);

        self::assertTrue($report->hasTooManyUrgent(self::THIRD));
    }

    public function testExactlyTheThresholdOfUrgentTasksIsNoFinding(): void
    {
        $report = $this->report([$this->task(1, [], TaskPriority::Urgent), $this->task(2), $this->task(3)], []);

        self::assertFalse($report->hasTooManyUrgent(self::THIRD));
    }

    public function testNoOpenTaskHasNoMixAndNoFinding(): void
    {
        $report = $this->report([], []);

        self::assertSame([], $report->priorityMix);
        self::assertFalse($report->hasTooManyUrgent(0.0));
    }

    /**
     * @param list<int> $waitsFor
     */
    private function task(int $number, array $waitsFor = [], TaskPriority $priority = TaskPriority::Normal): OpenTask
    {
        return new OpenTask($number, 'Task '.$number, $priority, array_map(static fn (int $number): TaskNumber => new TaskNumber($number), $waitsFor));
    }

    /**
     * @param list<OpenTask>  $tasks
     * @param list<int>       $parked
     * @param list<Milestone> $milestones
     */
    private function report(array $tasks, array $parked, array $milestones = []): FlowReport
    {
        return FlowReport::of(new OpenWork($tasks, $milestones), array_fill_keys($parked, Holder::Session), new DateTimeImmutable('2026-11-20T10:00:00Z'));
    }

    /**
     * @return list<array{int, int}>
     */
    private function handOvers(FlowReport $report): array
    {
        return array_map(static fn (HandOver $handOver): array => [$handOver->task->number, $handOver->openTasksBehind], $report->handOvers);
    }
}
