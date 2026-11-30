<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\CountCheckRuns;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
use Intakt\Core\Build\UseCase\BuildTask\PrePushResult;
use Intakt\Core\Build\UseCase\CountCheckRuns\CheckRuns;
use Intakt\Core\Build\UseCase\CountCheckRuns\CheckRunsOfTask;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(CheckRunsOfTask::class)]
#[CoversClass(CheckRuns::class)]
#[UsesClass(BuildRun::class)]
#[UsesClass(EndedStep::class)]
#[UsesClass(PrePushResult::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
final class CheckRunsOfTaskTest extends TestCase
{
    public function testATaskWithTwoCheckJobsReportsTwoFullCheckRunsAndTheirSummedDuration(): void
    {
        $ledger = $this->ledgerOf(
            $this->step(new BuildRun('sample', 42, 'run-1'), EndedStep::of(BuildStep::HandBackCheck, null)),
            $this->checked(new BuildRun('sample', 42, 'run-1'), new PrePushResult('the check failed (exit code 1)', null, 250)),
            $this->step(new BuildRun('sample', 42, 'run-2'), EndedStep::of(BuildStep::HandBackCheck, null)),
            $this->checked(new BuildRun('sample', 42, 'run-2'), new PrePushResult(null, null, 180)),
        );

        $runs = new CheckRunsOfTask($ledger)->of('sample', 42);

        self::assertSame([2, 250 + 180], [$runs->count, $runs->seconds]);
    }

    public function testAPrePushStepThatFailedBeforeItsCheckJobStartedIsNoCheckRun(): void
    {
        $ledger = $this->ledgerOf(
            $this->step(new BuildRun('sample', 42, 'run-1'), EndedStep::of(BuildStep::HandBackCheck, null)),
            $this->checked(new BuildRun('sample', 42, 'run-1'), new PrePushResult('mirror refresh failed', null)),
        );

        $runs = new CheckRunsOfTask($ledger)->of('sample', 42);

        self::assertSame([0, 0], [$runs->count, $runs->seconds]);
    }

    public function testTheDurationIsTheCheckJobsOwnSecondsAndNotTheSpanOfItsStep(): void
    {
        $ledger = $this->ledgerOf(
            $this->step(new BuildRun('sample', 42, 'run-1'), EndedStep::of(BuildStep::HandBackCheck, null), 0),
            $this->checked(new BuildRun('sample', 42, 'run-1'), new PrePushResult(null, null, 60), 240),
        );

        $runs = new CheckRunsOfTask($ledger)->of('sample', 42);

        self::assertSame([1, 60], [$runs->count, $runs->seconds]);
    }

    public function testCheckRunsOfAnotherTaskAreNotCounted(): void
    {
        $ledger = $this->ledgerOf(
            $this->checked(new BuildRun('sample', 42, 'run-1'), new PrePushResult(null, null, 60)),
            $this->checked(new BuildRun('sample', 421, 'run-2'), new PrePushResult(null, null, 540)),
        );

        $runs = new CheckRunsOfTask($ledger)->of('sample', 42);

        self::assertSame([1, 60], [$runs->count, $runs->seconds]);
    }

    public function testCheckRunsOfTheSameTaskNumberInAnotherProjectAreNotCounted(): void
    {
        $ledger = $this->ledgerOf(
            $this->checked(new BuildRun('sample', 42, 'run-1'), new PrePushResult(null, null, 60)),
            $this->checked(new BuildRun('other', 42, 'run-2'), new PrePushResult(null, null, 540)),
        );

        $runs = new CheckRunsOfTask($ledger)->of('sample', 42);

        self::assertSame([1, 60], [$runs->count, $runs->seconds]);
    }

    public function testATaskWhoseBuildsNeverReachedTheCheckReportsNoRuns(): void
    {
        $ledger = $this->ledgerOf(
            $this->step(new BuildRun('sample', 42, 'run-1'), EndedStep::of(BuildStep::BuildJob, null)),
            $this->step(new BuildRun('sample', 42, 'run-1'), EndedStep::of(BuildStep::HandBackCheck, null)),
        );

        $runs = new CheckRunsOfTask($ledger)->of('sample', 42);

        self::assertSame([0, 0], [$runs->count, $runs->seconds]);
    }

    // Written by BuildRun itself, so the counter's narrowing meets the payload exactly as a build records it.
    private function step(BuildRun $run, EndedStep $ended, int $second = 0): RecordedEvent
    {
        return new RecordedEvent(
            Uuid::v4(),
            new LedgerEvent(LedgerEventKind::BuildStepEnded, $run->stepPayload($ended)),
            new DateTimeImmutable('2026-11-20T10:00:00Z')->modify(sprintf('+%d seconds', $second)),
        );
    }

    private function checked(BuildRun $run, PrePushResult $checked, int $second = 0): RecordedEvent
    {
        return $this->step($run, EndedStep::ofPrePushCheck($checked), $second);
    }

    // Filtered on the mentioned texts, because the ledger's query hands back only rows whose payload holds one.
    private function ledgerOf(RecordedEvent ...$rows): Ledger
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback(static fn (Mentions $texts): RecordedEvents => new RecordedEvents(array_values(array_filter(
            $rows,
            static fn (RecordedEvent $row): bool => [] !== array_filter([...$texts], static fn (string $text): bool => str_contains($row->event->payload, $text)),
        ))));

        return $ledger;
    }
}
