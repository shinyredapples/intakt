<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\ReviewerForLoop\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\ReviewerForLoop\Domain\TaskHandOver;
use Intakt\Core\ReviewerForLoop\Domain\TaskOutcomes;
use Intakt\Core\ReviewerForLoop\Domain\TaskReport;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerTaskEvents;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerTaskReport;
use Intakt\Core\ReviewerForLoop\Infrastructure\TaskEvent;
use Intakt\Plugin\Forge\Contract\ChangeId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(LedgerTaskReport::class)]
#[CoversClass(LedgerTaskEvents::class)]
#[CoversClass(TaskEvent::class)]
#[UsesClass(TaskReport::class)]
#[UsesClass(TaskOutcomes::class)]
#[UsesClass(TaskHandOver::class)]
#[UsesClass(Week::class)]
#[UsesClass(ChangeAddress::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
final class LedgerTaskReportTest extends TestCase
{
    private const string CHANGE = 'https://github.com/acme/alpha/pull/7';
    private const string CHANGE_OF_THE_LOOP = 'https://github.com/acme/alpha/pull/8';
    private const string LAST_WEEK = '2026-12-10T10:00:00Z';
    private const string THIS_WEEK = '2026-12-16T10:00:00Z';

    /** @var list<RecordedEvent> */
    private array $rows = [];

    public function testTwoRunsOfOneTaskCountAsTwoBuildsAndTheStepsOfOneRunAsOne(): void
    {
        foreach (['run-1', 'run-2'] as $run) {
            foreach (BuildStep::cases() as $step) {
                $this->step(['run' => $run, 'step' => $step->value]);
            }
        }

        self::assertEquals([new TaskOutcomes(42, 2, 0, [])], $this->report()->tasks());
    }

    public function testABugTaskParkedForAMissingPartCountsNoBuild(): void
    {
        $this->step(['step' => 'task']);
        $this->step(['step' => 'mirror']);
        $this->step(['step' => 'clone']);
        $this->step(['step' => 'build_job', 'outcome' => 'asked', 'cause' => 'question', 'usage' => null]);

        self::assertSame([], $this->report()->tasks());
    }

    public function testABugTaskParkedJustAfterTheEndOfTheWeekCountsNoBuildInIt(): void
    {
        $this->step(['step' => 'clone'], '2026-12-20T23:59:59Z');
        $this->step(['step' => 'build_job', 'outcome' => 'asked', 'usage' => null], '2026-12-21T00:00:00Z');

        self::assertSame(0, $this->report()->builds());
    }

    /**
     * @param array<string, mixed> $job
     */
    #[TestWith([['outcome' => 'asked', 'usage' => ['reading' => 'read']]])]
    #[TestWith([['outcome' => 'failed', 'usage' => null]])]
    #[TestWith([['outcome' => 'passed', 'usage' => ['reading' => 'read']]])]
    public function testARunWhoseBuildJobAskedFailedOrPassedCountsOneBuild(array $job): void
    {
        $this->step(['step' => 'clone']);
        $this->step(['step' => 'build_job', ...$job]);

        self::assertSame(1, $this->report()->builds());
    }

    public function testARunWhoseJobWasKilledBeforeItsRowCountsOneBuild(): void
    {
        $this->step(['run' => 'run-1', 'step' => 'clone']);
        $this->step(['run' => 'run-2', 'step' => 'clone']);
        $this->step(['run' => 'run-2', 'step' => 'build_job', 'outcome' => 'asked', 'usage' => null]);

        self::assertSame(1, $this->report()->builds());
    }

    public function testARunWhoseCloneFailedCountsNoBuild(): void
    {
        $this->step(['step' => 'clone', 'outcome' => 'failed']);

        self::assertSame(0, $this->report()->builds());
    }

    #[TestWith(['2026-12-13T23:59:59Z', 0])]
    #[TestWith(['2026-12-14T00:00:00Z', 1])]
    #[TestWith(['2026-12-20T23:59:59Z', 1])]
    #[TestWith(['2026-12-21T00:00:00Z', 0])]
    public function testABuildBelongsToTheWeekItsCloneWasRecordedIn(string $at, int $builds): void
    {
        $this->step(['step' => 'clone'], $at);

        self::assertSame($builds, $this->report()->builds());
    }

    public function testAnAcceptedReworkCountsOneSendBackForTheTaskWhoseBuildOpenedThePullRequest(): void
    {
        $this->row(LedgerEventKind::ReworkAccepted, ['number' => '7', 'change' => 'https://github.com/Acme/Alpha/pull/7/', 'head' => 'a1', 'run' => '1']);

        self::assertEquals([new TaskOutcomes(42, 0, 1, [])], $this->report()->tasks());
    }

    public function testAMergeOfMainAfterABlockerIsNoSendBack(): void
    {
        $this->row(LedgerEventKind::ReworkAccepted, ['change' => self::CHANGE, 'run' => '1', 'blocker_merge' => 'c3']);

        self::assertSame([], $this->report()->tasks());
    }

    #[TestWith([LedgerEventKind::ReworkAccepted])]
    #[TestWith([LedgerEventKind::ReviewCyclesHandedOver])]
    public function testARowOfAPullRequestNoBuildHereOpenedIsLeftOut(LedgerEventKind $kind): void
    {
        $this->row($kind, ['change' => self::CHANGE_OF_THE_LOOP, 'cause' => 'review_cycles']);

        self::assertSame([], $this->report()->tasks());
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[TestWith([LedgerEventKind::TaskHandedOver, ['task' => '42', 'cause' => 'review_budget'], 'review_budget'])]
    #[TestWith([LedgerEventKind::ReviewCyclesHandedOver, ['change' => self::CHANGE, 'cause' => 'review_cycles', 'cycles' => 5, 'limit' => 5], 'review_cycles'])]
    #[TestWith([LedgerEventKind::CiStartHandedOver, ['change' => self::CHANGE, 'cause' => 'closed-unmerged'], 'closed-unmerged'])]
    #[TestWith([LedgerEventKind::HeadSplitRequested, ['change' => self::CHANGE, 'task' => 42, 'limit' => 60000], 'split_tier'])]
    public function testEachKindOfHandOverCountsUnderItsCause(LedgerEventKind $kind, array $fields, string $cause): void
    {
        $this->row($kind, $fields);

        self::assertEquals([new TaskOutcomes(42, 0, 0, [$cause => 1])], $this->report()->tasks());
    }

    public function testAHandOverOnARecurringP1FindsItsTaskThroughItsReviewRound(): void
    {
        $this->row(LedgerEventKind::ReviewStarted, ['round' => 'round-1', 'change' => self::CHANGE, 'task' => '99'], self::LAST_WEEK);
        $this->row(LedgerEventKind::ReviewStarted, ['project' => 'beta', 'round' => 'round-2', 'change' => self::CHANGE]);
        $this->append(LedgerEventKind::RecurringP1HandedOver, '{"round":"round-1","finding":"f1","key":"k1"}');
        $this->append(LedgerEventKind::RecurringP1HandedOver, '{"round":"round-2","finding":"f1","key":"k1"}');
        $this->append(LedgerEventKind::RecurringP1HandedOver, '{"round":"round-3","finding":"f1","key":"k1"}');

        self::assertEquals([new TaskOutcomes(42, 0, 0, ['recurring_p1' => 1])], $this->report()->tasks());
    }

    public function testTheLaneAndARefusedReworkRecordingOneOutcomeCountOneHandOver(): void
    {
        $this->row(LedgerEventKind::ReviewCyclesHandedOver, ['change' => self::CHANGE, 'cause' => 'review_cycles']);
        $this->row(LedgerEventKind::TaskHandedOver, ['task' => '42', 'cause' => 'review_cycles']);

        self::assertSame(['review_cycles' => 1], $this->report()->handOversByCause());
    }

    public function testAHandOverAfterANewBuildStepCountsAgain(): void
    {
        $this->row(LedgerEventKind::TaskHandedOver, ['task' => '42', 'cause' => 'review_cycles']);
        $this->step(['step' => 'push']);
        $this->row(LedgerEventKind::TaskHandedOver, ['task' => '42', 'cause' => 'review_cycles']);

        self::assertSame(['review_cycles' => 2], $this->report()->handOversByCause());
    }

    public function testAnOutcomeHandedOverLastWeekIsNotCountedAgainThisWeek(): void
    {
        $this->row(LedgerEventKind::ReviewCyclesHandedOver, ['change' => self::CHANGE, 'cause' => 'review_cycles'], self::LAST_WEEK);
        $this->row(LedgerEventKind::ReviewCyclesHandedOver, ['change' => self::CHANGE, 'cause' => 'review_cycles']);

        self::assertSame([], $this->report()->handOversByCause());
    }

    public function testAnOutcomeTheLaneRecordedLastWeekIsNotCountedAgainWhenARefusedReworkRecordsIt(): void
    {
        $this->row(LedgerEventKind::ReviewCyclesHandedOver, ['change' => self::CHANGE, 'cause' => 'review_cycles'], self::LAST_WEEK);
        $this->row(LedgerEventKind::TaskHandedOver, ['task' => '42', 'cause' => 'review_cycles', 'change' => 'https://github.com/Acme/Alpha/pull/7/']);

        self::assertSame([], $this->report()->handOversByCause());
    }

    public function testAHandOverKeyedOnAnOvertakenBuildStepIsNotCounted(): void
    {
        $older = $this->step(['step' => 'push']);
        $newer = $this->step(['step' => 'task']);
        $this->row(LedgerEventKind::TaskHandedOver, ['task' => '42', 'cause' => 'review_budget', 'build_step' => $older]);
        $this->row(LedgerEventKind::TaskHandedOver, ['task' => '42', 'cause' => 'split_tier', 'build_step' => $newer]);

        self::assertSame(['split_tier' => 1], $this->report()->handOversByCause());
    }

    #[TestWith(['usage limit reached, resets at 18:00'])]
    #[TestWith(["review_cycles\n"])]
    #[TestWith([null])]
    public function testACauseThatIsNoPlainNameIsCountedAsUnreadableAndNeverRepeated(?string $cause): void
    {
        $this->row(LedgerEventKind::TaskHandedOver, ['task' => '42', 'cause' => $cause]);

        self::assertSame(['unreadable' => 1], $this->report()->handOversByCause());
    }

    public function testTheSameTaskNumberInAnotherProjectIsNotCounted(): void
    {
        $this->step(['project' => 'beta', 'step' => 'clone']);
        $this->row(LedgerEventKind::TaskHandedOver, ['project' => 'beta', 'task' => '42', 'cause' => 'review_budget']);

        self::assertSame([], $this->report()->tasks());
    }

    #[TestWith(['not json'])]
    #[TestWith(['{"project":"alpha","step":"clone","outcome":"passed"}'])]
    #[TestWith(['{"project":"alpha","task":"0","step":"clone","outcome":"passed"}'])]
    public function testARowThatNamesNoTaskIsSkipped(string $payload): void
    {
        $this->append(LedgerEventKind::BuildStepEnded, $payload);

        self::assertSame([], $this->report()->tasks());
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function step(array $fields, string $at = self::THIS_WEEK): string
    {
        return $this->row(LedgerEventKind::BuildStepEnded, ['task' => '42', 'run' => 'run-1', 'outcome' => 'passed', ...$fields], $at);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function row(LedgerEventKind $kind, array $fields, string $at = self::THIS_WEEK): string
    {
        return $this->append($kind, json_encode(['project' => 'alpha', ...$fields], JSON_THROW_ON_ERROR), $at);
    }

    private function append(LedgerEventKind $kind, string $payload, string $at = self::THIS_WEEK): string
    {
        $recordedAt = DateTimeImmutable::createFromFormat(DATE_ATOM, $at, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $recordedAt);
        $row = new RecordedEvent(Uuid::v4(), new LedgerEvent($kind, $payload), $recordedAt);
        $this->rows[] = $row;

        return $row->id->toRfc4122();
    }

    private function report(): TaskReport
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKinds')->willReturnCallback(fn (LedgerEventKind ...$kinds): RecordedEvents => new RecordedEvents(array_values(array_filter(
            $this->rows,
            static fn (RecordedEvent $row): bool => in_array($row->event->kind, $kinds, true),
        ))));
        // No opened pull request, because LedgerMergedTasksTest covers the merges.
        $ledger->method('readOfKindsMentioning')->willReturn(new RecordedEvents([]));
        $issues = self::createStub(IssueOfChange::class);
        $issues->method('issueOf')->willReturnCallback(static fn (string $project, ChangeId $change): ?int => 'alpha' === $project && ChangeAddress::sameChange(self::CHANGE, $change->value) ? 42 : null);

        return new LedgerTaskReport(new LedgerTaskEvents($ledger, $issues), new RecordedMerges()->over($ledger))->of('alpha', Week::endingAt(new DateTimeImmutable('2026-12-21T00:00:00Z')));
    }
}
