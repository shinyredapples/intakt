<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource\Domain;

use Intakt\Plugin\GitHubForge\Contract\IssueHistory;
use Intakt\Plugin\GitHubForge\Contract\IssueLabels;
use Intakt\Plugin\GitHubForge\Contract\LabelApplication;
use Intakt\Plugin\GitHubWorkSource\Domain\ItemReading;
use Intakt\Plugin\GitHubWorkSource\Domain\OpenPullRequestWork;
use Intakt\Plugin\GitHubWorkSource\Domain\Priority;
use Intakt\Plugin\GitHubWorkSource\Domain\QueuedIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\QueueOrder;
use Intakt\Plugin\GitHubWorkSource\Domain\Vouching;
use Intakt\Tests\Plugin\GitHubWorkSource\Issues;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(QueueOrder::class)]
#[CoversClass(OpenPullRequestWork::class)]
#[UsesClass(QueuedIssue::class)]
#[UsesClass(ItemReading::class)]
#[UsesClass(Vouching::class)]
#[UsesClass(Priority::class)]
final class QueueOrderTest extends TestCase
{
    public function testAReworkOfASentBackHeadIsPickedBeforeAMergeOfMainWithinOnePriority(): void
    {
        $order = $this->order([$this->task(1), $this->task(2)], [1 => OpenPullRequestWork::MergeOfMain, 2 => OpenPullRequestWork::SentBackRework]);

        self::assertSame([2, 1], $order);
    }

    public function testAMergeOfMainIsPickedBeforeOtherWorkOnAnOpenPullRequestWithinOnePriority(): void
    {
        $order = $this->order([$this->task(1), $this->task(2)], [1 => OpenPullRequestWork::Other, 2 => OpenPullRequestWork::MergeOfMain]);

        self::assertSame([2, 1], $order);
    }

    public function testEveryKindOfWorkOnAnOpenPullRequestIsPickedBeforeANewTaskOfTheSamePriority(): void
    {
        $order = $this->order(
            [$this->task(1), $this->task(2), $this->task(3), $this->task(4)],
            [2 => OpenPullRequestWork::Other, 3 => OpenPullRequestWork::MergeOfMain, 4 => OpenPullRequestWork::SentBackRework],
        );

        self::assertSame([4, 3, 2, 1], $order);
    }

    public function testAHigherPriorityMergeOfMainIsPickedBeforeALowerPrioritySentBackRework(): void
    {
        $order = $this->order(
            [$this->task(1, 'priority:low'), $this->task(2, 'priority:high')],
            [1 => OpenPullRequestWork::SentBackRework, 2 => OpenPullRequestWork::MergeOfMain],
        );

        self::assertSame([2, 1], $order);
    }

    public function testTasksOfOneKindAndPriorityKeepTheIssueNumberAsTieBreak(): void
    {
        $order = $this->order(
            [$this->task(9), $this->task(3), $this->task(5)],
            [9 => OpenPullRequestWork::SentBackRework, 3 => OpenPullRequestWork::SentBackRework, 5 => OpenPullRequestWork::SentBackRework],
        );

        self::assertSame([3, 5, 9], $order);
    }

    public function testWorkOnOpenPullRequestsOfOneKindAndPriorityIgnoresTheMilestone(): void
    {
        $order = $this->order(
            [$this->task(2, due: '2026-12-15T08:00:00Z'), $this->task(1, due: '2027-01-15T08:00:00Z')],
            [1 => OpenPullRequestWork::Other, 2 => OpenPullRequestWork::Other],
        );

        self::assertSame([1, 2], $order);
    }

    public function testNewTasksOfOnePriorityStillGoByTheirMilestoneDueDate(): void
    {
        $order = $this->order([$this->task(1, due: '2027-01-15T08:00:00Z'), $this->task(2, due: '2026-12-15T08:00:00Z')], []);

        self::assertSame([2, 1], $order);
    }

    public function testOfOneKindAndPriorityThePullRequestMoreOpenTasksWaitOnGoesFirst(): void
    {
        $order = $this->order(
            [$this->task(1), $this->task(2)],
            [1 => OpenPullRequestWork::MergeOfMain, 2 => OpenPullRequestWork::MergeOfMain],
            [1 => 1, 2 => 3],
        );

        self::assertSame([2, 1], $order);
    }

    public function testTheKindGoesBeforeTheOpenTasksWaitingOnIt(): void
    {
        $order = $this->order(
            [$this->task(1), $this->task(2)],
            [1 => OpenPullRequestWork::SentBackRework, 2 => OpenPullRequestWork::Other],
            [2 => 5],
        );

        self::assertSame([1, 2], $order);
    }

    private function task(int $number, string $priority = 'priority:normal', ?string $due = null): QueuedIssue
    {
        $listed = Issues::task($number, ['intakt', $priority], null === $due ? [] : ['due' => $due]);
        $history = new IssueHistory('ana', [new LabelApplication('intakt', 'ana'), new LabelApplication($priority, 'ana')], '', new IssueLabels('intakt', $priority));
        $row = new QueuedIssue(new ItemReading($listed, [], [], []));

        return $row->vouchedBy(Vouching::of('ana', $history, static fn (): bool => true));
    }

    /**
     * @param list<QueuedIssue>               $tasks
     * @param array<int, OpenPullRequestWork> $kinds
     * @param array<int, int>                 $waiting
     *
     * @return list<int>
     */
    private function order(array $tasks, array $kinds, array $waiting = []): array
    {
        return array_map(static fn (QueuedIssue $task): int => $task->number(), QueueOrder::of($tasks, $kinds, $waiting));
    }
}
