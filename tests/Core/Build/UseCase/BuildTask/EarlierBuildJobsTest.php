<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\TaskSoFar;
use Intakt\Core\Build\Domain\UsageReading;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\EarlierBuildJobs;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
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

#[CoversClass(EarlierBuildJobs::class)]
#[UsesClass(BuildRun::class)]
#[UsesClass(EndedStep::class)]
#[UsesClass(BuildLimits::class)]
#[UsesClass(BuildUsage::class)]
#[UsesClass(SessionUsage::class)]
#[UsesClass(TaskSoFar::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
final class EarlierBuildJobsTest extends TestCase
{
    public function testEarlierBuildJobsCountTheSecondsBetweenTheirCloneAndBuildJobRowsAndTheTokensOfTheirUsage(): void
    {
        $ledger = $this->ledgerOf(
            $this->cloned(new BuildRun('sample', 42, 'run-1'), 0),
            $this->jobEnded(new BuildRun('sample', 42, 'run-1'), 700, $this->usage(100)),
            $this->cloned(new BuildRun('sample', 42, 'run-2'), 1000),
            $this->jobEnded(new BuildRun('sample', 42, 'run-2'), 1250, $this->usage(30)),
        );

        self::assertEquals(new TaskSoFar(700 + 250, 100 + 30), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testAPassedCloneRowWithNoBuildJobRowCountsAsAFullSession(): void
    {
        $ledger = $this->ledgerOf($this->cloned(new BuildRun('sample', 42, 'run-1'), 0));

        self::assertEquals(new TaskSoFar(BuildLimits::SESSION_SECONDS, 0), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testAFailedCloneRowStartedNoJobAndCountsNothing(): void
    {
        $ledger = $this->ledgerOf($this->row(new BuildRun('sample', 42, 'run-1'), EndedStep::of(BuildStep::Clone, 'the clone failed'), 0));

        self::assertEquals(new TaskSoFar(0, 0), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testABuildJobRowWithoutAPassedCloneRowHasNoTimeOfItsOwnAndCountsAsAFullSession(): void
    {
        $ledger = $this->ledgerOf($this->jobEnded(new BuildRun('sample', 42, 'run-1'), 60, $this->usage(5)));

        self::assertEquals(new TaskSoFar(BuildLimits::SESSION_SECONDS, 5), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testABuildJobRowRecordedBeforeItsCloneRowCountsAsAFullSession(): void
    {
        $ledger = $this->ledgerOf(
            $this->cloned(new BuildRun('sample', 42, 'run-1'), 100),
            $this->jobEnded(new BuildRun('sample', 42, 'run-1'), 99, null),
        );

        self::assertEquals(new TaskSoFar(BuildLimits::SESSION_SECONDS, 0), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testAnUnreadUsageAddsNoTokensButTheJobsTimeStillCounts(): void
    {
        $ledger = $this->ledgerOf(
            $this->cloned(new BuildRun('sample', 42, 'run-1'), 0),
            $this->jobEnded(new BuildRun('sample', 42, 'run-1'), 400, SessionUsage::withoutUsage(UsageReading::Malformed)),
        );

        self::assertEquals(new TaskSoFar(400, 0), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testAnAskedBuildJobRowOfAParkedRunCountsItsTimeAndItsTokens(): void
    {
        $ledger = $this->ledgerOf(
            $this->cloned(new BuildRun('sample', 42, 'run-1'), 0),
            $this->row(new BuildRun('sample', 42, 'run-1'), new EndedStep(BuildStep::BuildJob, BuildStepOutcome::Asked, null, null, $this->usage(70)), 900),
        );

        self::assertEquals(new TaskSoFar(900, 70), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testBuildJobRowsWithoutARunEachCountAsAFullSessionWithTheirTokens(): void
    {
        $ledger = $this->ledgerOf(
            $this->unnamed('{"project":"sample","task":"42","step":"clone","outcome":"passed"}'),
            $this->unnamed('{"project":"sample","task":"42","step":"build_job","outcome":"passed","usage":{"reading":"read","input_tokens":0,"output_tokens":8,"cache_read_input_tokens":0,"cache_creation_input_tokens":0}}'),
            $this->unnamed('{"project":"sample","task":"42","step":"build_job","outcome":"failed"}'),
        );

        self::assertEquals(new TaskSoFar(2 * BuildLimits::SESSION_SECONDS, 8), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testPassedCloneRowsWithoutARunEachCountAsAFullSessionAndAFailedOneCountsNothing(): void
    {
        $ledger = $this->ledgerOf(
            $this->unnamed('{"project":"sample","task":"42","step":"clone","outcome":"passed"}'),
            $this->unnamed('{"project":"sample","task":"42","step":"clone","outcome":"passed"}'),
            $this->unnamed('{"project":"sample","task":"42","step":"clone","outcome":"failed"}'),
        );

        self::assertEquals(new TaskSoFar(2 * BuildLimits::SESSION_SECONDS, 0), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testAPassedCloneRowWithoutARunRecordedAfterEveryBuildJobRowEndedCountsAsAFullSessionOfItsOwn(): void
    {
        $ledger = $this->ledgerOf(
            $this->unnamed('{"project":"sample","task":"42","step":"clone","outcome":"passed"}', 600),
            $this->unnamed('{"project":"sample","task":"42","step":"build_job","outcome":"passed"}', 0),
        );

        self::assertEquals(new TaskSoFar(2 * BuildLimits::SESSION_SECONDS, 0), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testABuildJobRowWithoutARunEndsThePassedCloneRowRecordedBeforeIt(): void
    {
        $ledger = $this->ledgerOf(
            $this->unnamed('{"project":"sample","task":"42","step":"build_job","outcome":"passed"}', 600),
            $this->unnamed('{"project":"sample","task":"42","step":"clone","outcome":"passed"}', 0),
        );

        self::assertEquals(new TaskSoFar(BuildLimits::SESSION_SECONDS, 0), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testABuildJobRowWithoutARunFollowedByAPassedCloneRowInTheSameSecondCountsTwoSessions(): void
    {
        $ledger = $this->ledgerOf(
            $this->unnamed('{"project":"sample","task":"42","step":"build_job","outcome":"passed"}', 0),
            $this->unnamed('{"project":"sample","task":"42","step":"clone","outcome":"passed"}', 0),
        );

        self::assertEquals(new TaskSoFar(2 * BuildLimits::SESSION_SECONDS, 0), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testACloneAJobAFailedCloneAndAPassedCloneWithoutARunAtDistinctTimesCountTwoSessions(): void
    {
        $ledger = $this->ledgerOf(
            $this->unnamed('{"project":"sample","task":"42","step":"clone","outcome":"passed"}', 0),
            $this->unnamed('{"project":"sample","task":"42","step":"build_job","outcome":"passed"}', 60),
            $this->unnamed('{"project":"sample","task":"42","step":"clone","outcome":"failed"}', 120),
            $this->unnamed('{"project":"sample","task":"42","step":"clone","outcome":"passed"}', 180),
        );

        self::assertEquals(new TaskSoFar(2 * BuildLimits::SESSION_SECONDS, 0), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testTokensOfEarlierJobsAddUpPastTheMostOneCountMayHold(): void
    {
        $most = SessionUsage::read(new BuildUsage(BuildUsage::MOST, 1, 0, 0));
        $ledger = $this->ledgerOf(
            $this->cloned(new BuildRun('sample', 42, 'run-1'), 0),
            $this->jobEnded(new BuildRun('sample', 42, 'run-1'), 10, $most),
            $this->cloned(new BuildRun('sample', 42, 'run-2'), 20),
            $this->jobEnded(new BuildRun('sample', 42, 'run-2'), 30, $most),
        );

        self::assertEquals(new TaskSoFar(20, 2 * (BuildUsage::MOST + 1)), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    public function testTheTokensOfEarlierJobsAreHeldAtTheLargestInteger(): void
    {
        $ledger = $this->ledgerOf(...array_map(
            fn (int $run): RecordedEvent => $this->jobEnded(new BuildRun('sample', 42, 'run-'.$run), 0, SessionUsage::read(new BuildUsage(BuildUsage::MOST, BuildUsage::MOST, BuildUsage::MOST, BuildUsage::MOST))),
            range(1, 2400),
        ));

        self::assertSame(PHP_INT_MAX, new EarlierBuildJobs($ledger)->of($this->current())->tokens);
    }

    public function testTheRunningRunAndOtherTasksAndProjectsAreNotCounted(): void
    {
        $ledger = $this->ledgerOf(
            $this->cloned($this->current(), 0),
            $this->cloned(new BuildRun('sample', 43, 'run-1'), 0),
            $this->cloned(new BuildRun('other', 42, 'run-2'), 0),
        );

        self::assertEquals(new TaskSoFar(0, 0), new EarlierBuildJobs($ledger)->of($this->current()));
    }

    private function cloned(BuildRun $run, int $second): RecordedEvent
    {
        return $this->row($run, EndedStep::of(BuildStep::Clone, null), $second);
    }

    private function usage(int $outputTokens): SessionUsage
    {
        return SessionUsage::read(new BuildUsage(0, $outputTokens, 0, 0));
    }

    private function jobEnded(BuildRun $run, int $second, ?SessionUsage $usage): RecordedEvent
    {
        return $this->row($run, new EndedStep(BuildStep::BuildJob, BuildStepOutcome::Passed, null, null, $usage), $second);
    }

    // Written by BuildRun itself and stamped with the ledger's own time, so the reader meets the rows exactly as a build records them.
    private function row(BuildRun $run, EndedStep $ended, int $second): RecordedEvent
    {
        return new RecordedEvent(
            Uuid::v4(),
            new LedgerEvent(LedgerEventKind::BuildStepEnded, $run->stepPayload($ended)),
            new DateTimeImmutable('2026-11-20T10:00:00Z')->modify(sprintf('+%d seconds', $second)),
        );
    }

    // Written by hand, because BuildRun now always names the run and only builds recorded before it did left rows without one.
    private function unnamed(string $payload, int $second = 0): RecordedEvent
    {
        return new RecordedEvent(Uuid::v4(), new LedgerEvent(LedgerEventKind::BuildStepEnded, $payload), new DateTimeImmutable('2026-11-20T10:00:00Z')->modify(sprintf('+%d seconds', $second)));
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

    private function current(): BuildRun
    {
        return new BuildRun('sample', 42, 'run-now');
    }
}
