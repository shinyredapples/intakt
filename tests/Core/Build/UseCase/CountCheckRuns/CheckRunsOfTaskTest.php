<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\CountCheckRuns;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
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
            $this->row(new BuildRun('sample', 42, 'run-1'), BuildStep::HandBackCheck, '10:00:00'),
            $this->row(new BuildRun('sample', 42, 'run-1'), BuildStep::PrePushCheck, '10:04:10'),
            $this->row(new BuildRun('sample', 42, 'run-2'), BuildStep::HandBackCheck, '11:00:00'),
            $this->row(new BuildRun('sample', 42, 'run-2'), BuildStep::PrePushCheck, '11:03:00'),
        );

        $runs = new CheckRunsOfTask($ledger)->of('sample', 42);

        self::assertSame([2, 250 + 180], [$runs->count, $runs->seconds]);
    }

    public function testCheckRowsOfAnotherTaskOrAnotherProjectAreNotCounted(): void
    {
        $ledger = $this->ledgerOf(
            $this->row(new BuildRun('sample', 42, 'run-1'), BuildStep::HandBackCheck, '10:00:00'),
            $this->row(new BuildRun('sample', 42, 'run-1'), BuildStep::PrePushCheck, '10:01:00'),
            $this->row(new BuildRun('other', 42, 'run-2'), BuildStep::HandBackCheck, '10:00:00'),
            $this->row(new BuildRun('other', 42, 'run-2'), BuildStep::PrePushCheck, '10:09:00'),
            $this->row(new BuildRun('sample', 421, 'run-3'), BuildStep::HandBackCheck, '10:00:00'),
            $this->row(new BuildRun('sample', 421, 'run-3'), BuildStep::PrePushCheck, '10:09:00'),
        );

        $runs = new CheckRunsOfTask($ledger)->of('sample', 42);

        self::assertSame([1, 60], [$runs->count, $runs->seconds]);
    }

    public function testACheckRowWithoutTheHandBackRowOfItsRunCountsWithoutAddingTime(): void
    {
        $ledger = $this->ledgerOf(
            $this->row(new BuildRun('sample', 42, 'run-1'), BuildStep::HandBackCheck, '10:00:00'),
            $this->row(new BuildRun('sample', 42, 'run-2'), BuildStep::PrePushCheck, '10:05:00'),
        );

        $runs = new CheckRunsOfTask($ledger)->of('sample', 42);

        self::assertSame([1, 0], [$runs->count, $runs->seconds]);
    }

    public function testATaskWhoseBuildsNeverReachedTheCheckReportsNoRuns(): void
    {
        $ledger = $this->ledgerOf(
            $this->row(new BuildRun('sample', 42, 'run-1'), BuildStep::BuildJob, '09:00:00'),
            $this->row(new BuildRun('sample', 42, 'run-1'), BuildStep::HandBackCheck, '10:00:00'),
        );

        $runs = new CheckRunsOfTask($ledger)->of('sample', 42);

        self::assertSame([0, 0], [$runs->count, $runs->seconds]);
    }

    // Each row as the build writes it, and the stub hands back only the rows whose payload holds a mentioned text, as the ledger's query does.
    private function ledgerOf(RecordedEvent ...$rows): Ledger
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback(static fn (Mentions $texts): RecordedEvents => new RecordedEvents(array_values(array_filter(
            $rows,
            static fn (RecordedEvent $row): bool => [] !== array_filter([...$texts], static fn (string $text): bool => str_contains($row->event->payload, $text)),
        ))));

        return $ledger;
    }

    private function row(BuildRun $run, BuildStep $step, string $time): RecordedEvent
    {
        return new RecordedEvent(
            Uuid::v4(),
            new LedgerEvent(LedgerEventKind::BuildStepEnded, $run->stepPayload(new EndedStep($step, BuildStepOutcome::Passed, null, null, null))),
            new DateTimeImmutable('2026-11-20 '.$time.' UTC'),
        );
    }
}
