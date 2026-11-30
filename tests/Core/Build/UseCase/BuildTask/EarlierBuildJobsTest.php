<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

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
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[CoversClass(EarlierBuildJobs::class)]
#[UsesClass(BuildRun::class)]
#[UsesClass(EndedStep::class)]
#[UsesClass(TaskSoFar::class)]
#[UsesClass(BuildLimits::class)]
#[UsesClass(BuildUsage::class)]
#[UsesClass(SessionUsage::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(LedgerEvent::class)]
final class EarlierBuildJobsTest extends TestCase
{
    private const string CURRENT_RUN = 'run-now';

    public function testAnEarlierJobsTimeRunsFromItsRunsCloneRowToItsBuildJobRowAndItsTokensFromTheRowsUsage(): void
    {
        $earlier = $this->runOf('alpha', 7, 'run-1');

        $soFar = $this->soFarWith([
            $this->stepRow($earlier, BuildStep::Clone, 0),
            $this->jobRow($earlier, 1800, 300),
        ]);

        self::assertEquals(new TaskSoFar(1800, 300), $soFar);
    }

    public function testTheTimesAndTokensOfEveryEarlierJobAreAdded(): void
    {
        $first = $this->runOf('alpha', 7, 'run-1');
        $second = $this->runOf('alpha', 7, 'run-2');

        $soFar = $this->soFarWith([
            $this->stepRow($first, BuildStep::Clone, 0),
            $this->jobRow($first, 1000, 100),
            $this->stepRow($second, BuildStep::Clone, 5000),
            $this->jobRow($second, 7500, 200),
        ]);

        self::assertEquals(new TaskSoFar(3500, 300), $soFar);
    }

    public function testAnEarlierBuildJobWithoutItsRunsCloneRowCountsAsOneFullSession(): void
    {
        $soFar = $this->soFarWith([$this->jobRow($this->runOf('alpha', 7, 'run-1'), 60, 10)]);

        self::assertEquals(new TaskSoFar(BuildLimits::SESSION_SECONDS, 10), $soFar);
    }

    public function testAnEarlierBuildJobRowWithoutARunCountsAsOneFullSessionAndEndsNoOtherRun(): void
    {
        $payload = json_encode(['project' => 'alpha', 'task' => '7', 'step' => 'build_job', 'outcome' => 'passed'], JSON_THROW_ON_ERROR);

        $soFar = $this->soFarWith([
            $this->stepRow($this->runOf('alpha', 7, 'run-1'), BuildStep::Clone, 0),
            $this->payloadRow($payload, 60),
        ]);

        self::assertEquals(new TaskSoFar(2 * BuildLimits::SESSION_SECONDS, 0), $soFar);
    }

    public function testACloneRowRecordedAfterTheBuildJobRowCountsTheJobAsOneFullSession(): void
    {
        $earlier = $this->runOf('alpha', 7, 'run-1');

        $soFar = $this->soFarWith([
            $this->stepRow($earlier, BuildStep::BuildJob, 0),
            $this->stepRow($earlier, BuildStep::Clone, 60),
        ]);

        self::assertEquals(new TaskSoFar(BuildLimits::SESSION_SECONDS, 0), $soFar);
    }

    public function testTheRunningRunAndTheRowsOfOtherTasksAndProjectsAreNotCounted(): void
    {
        $soFar = $this->soFarWith([
            $this->jobRow($this->runOf('alpha', 7, self::CURRENT_RUN), 60, 10),
            $this->jobRow($this->runOf('alpha', 8, 'run-2'), 60, 10),
            $this->jobRow($this->runOf('beta', 7, 'run-3'), 60, 10),
        ]);

        self::assertEquals(new TaskSoFar(0, 0), $soFar);
    }

    public function testAnEarlierJobWhoseUsageWasNotReadAddsItsTimeAndNoTokens(): void
    {
        $earlier = $this->runOf('alpha', 7, 'run-1');
        $unread = new EndedStep(BuildStep::BuildJob, BuildStepOutcome::Failed, 'killed', null, SessionUsage::withoutUsage(UsageReading::NotReported));

        $soFar = $this->soFarWith([
            $this->stepRow($earlier, BuildStep::Clone, 0),
            $this->payloadRow($earlier->stepPayload($unread), 900),
        ]);

        self::assertEquals(new TaskSoFar(900, 0), $soFar);
    }

    public function testAnEarlierRunWhoseClonePassedAndThatRecordedNoBuildJobRowCountsAsOneFullSession(): void
    {
        $soFar = $this->soFarWith([$this->stepRow($this->runOf('alpha', 7, 'run-1'), BuildStep::Clone, 0)]);

        self::assertEquals(new TaskSoFar(BuildLimits::SESSION_SECONDS, 0), $soFar);
    }

    public function testAnOverlappingRunOfTheTaskThatClonedBeforeThisRunReadsCountsAsOneFullSessionBesideTheEndedOnes(): void
    {
        $ended = $this->runOf('alpha', 7, 'run-1');

        $soFar = $this->soFarWith([
            $this->stepRow($ended, BuildStep::Clone, 0),
            $this->jobRow($ended, 1000, 100),
            $this->stepRow($this->runOf('alpha', 7, 'run-2'), BuildStep::Clone, 2000),
        ]);

        self::assertEquals(new TaskSoFar(1000 + BuildLimits::SESSION_SECONDS, 100), $soFar);
    }

    public function testAnEarlierRunWhoseCloneFailedStartedNoJobAndCountsNothing(): void
    {
        $failed = $this->runOf('alpha', 7, 'run-1');

        $soFar = $this->soFarWith([$this->payloadRow($failed->stepPayload(EndedStep::of(BuildStep::Clone, 'the clone failed')), 0)]);

        self::assertEquals(new TaskSoFar(0, 0), $soFar);
    }

    public function testABugParkedForMissingPartsBeforeItsJobStartedCountsNoTime(): void
    {
        $parked = $this->runOf('alpha', 7, 'run-1');

        $soFar = $this->soFarWith([
            $this->stepRow($parked, BuildStep::Clone, 0),
            $this->payloadRow($parked->stepPayload(new EndedStep(BuildStep::BuildJob, BuildStepOutcome::Asked, null, null)), 1),
        ]);

        self::assertEquals(new TaskSoFar(0, 0), $soFar);
    }

    public function testAQuestionAskedByAJobThatRanCountsTheJobsTime(): void
    {
        $asked = $this->runOf('alpha', 7, 'run-1');
        $ended = new EndedStep(BuildStep::BuildJob, BuildStepOutcome::Asked, null, null, SessionUsage::withoutUsage(UsageReading::NotReported));

        $soFar = $this->soFarWith([
            $this->stepRow($asked, BuildStep::Clone, 0),
            $this->payloadRow($asked->stepPayload($ended), 600),
        ]);

        self::assertEquals(new TaskSoFar(600, 0), $soFar);
    }

    public function testAnAskedRowWithoutAUsageFieldCountsItsTime(): void
    {
        $asked = $this->runOf('alpha', 7, 'run-1');
        $payload = json_encode(['project' => 'alpha', 'task' => '7', 'run' => 'run-1', 'step' => 'build_job', 'outcome' => 'asked'], JSON_THROW_ON_ERROR);

        $soFar = $this->soFarWith([
            $this->stepRow($asked, BuildStep::Clone, 0),
            $this->payloadRow($payload, 600),
        ]);

        self::assertEquals(new TaskSoFar(600, 0), $soFar);
    }

    private function runOf(string $project, int $task, string $id): BuildRun
    {
        return new BuildRun($project, $task, $id);
    }

    private function stepRow(BuildRun $run, BuildStep $step, int $second): RecordedEvent
    {
        return $this->payloadRow($run->stepPayload(EndedStep::of($step, null)), $second);
    }

    private function payloadRow(string $payload, int $second): RecordedEvent
    {
        return new RecordedEvent(Uuid::v4(), new LedgerEvent(LedgerEventKind::BuildStepEnded, $payload), new MockClock('2026-11-30 10:00:00 UTC')->now()->modify(sprintf('+%d seconds', $second)));
    }

    private function jobRow(BuildRun $run, int $second, int $outputTokens): RecordedEvent
    {
        $ended = new EndedStep(BuildStep::BuildJob, BuildStepOutcome::Passed, null, null, SessionUsage::read(new BuildUsage(0, $outputTokens, 0, 0)));

        return $this->payloadRow($run->stepPayload($ended), $second);
    }

    /**
     * @param list<RecordedEvent> $rows
     */
    private function soFarWith(array $rows): TaskSoFar
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback(
            static fn (Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents => new RecordedEvents(['"task":"7"'] === [...$texts] && [LedgerEventKind::BuildStepEnded] === $kinds ? $rows : []),
        );

        return new EarlierBuildJobs($ledger)->of(new BuildRun('alpha', 7, self::CURRENT_RUN));
    }
}
