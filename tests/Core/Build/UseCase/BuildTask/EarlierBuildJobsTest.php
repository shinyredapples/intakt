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
    private const string START = '2026-11-30 10:00:00 UTC';

    public function testAnEarlierJobsTimeRunsFromItsRunsCloneRowToItsBuildJobRowAndItsTokensFromTheRowsUsage(): void
    {
        $earlier = $this->runOf('alpha', 7, 'run-1');

        $soFar = $this->soFarWith([
            $this->row($earlier, BuildStep::Clone, 0),
            $this->row($earlier, BuildStep::BuildJob, 1800, 300),
        ]);

        self::assertEquals(new TaskSoFar(1800, 300), $soFar);
    }

    public function testTheTimesAndTokensOfEveryEarlierJobAreAdded(): void
    {
        $first = $this->runOf('alpha', 7, 'run-1');
        $second = $this->runOf('alpha', 7, 'run-2');

        $soFar = $this->soFarWith([
            $this->row($first, BuildStep::Clone, 0),
            $this->row($first, BuildStep::BuildJob, 1000, 100),
            $this->row($second, BuildStep::Clone, 5000),
            $this->row($second, BuildStep::BuildJob, 7500, 200),
        ]);

        self::assertEquals(new TaskSoFar(3500, 300), $soFar);
    }

    public function testAnEarlierBuildJobWithoutItsRunsCloneRowCountsAsOneFullSession(): void
    {
        $soFar = $this->soFarWith([$this->row($this->runOf('alpha', 7, 'run-1'), BuildStep::BuildJob, 60, 10)]);

        self::assertEquals(new TaskSoFar(BuildLimits::SESSION_SECONDS, 10), $soFar);
    }

    public function testAnEarlierBuildJobRowWithoutARunCountsAsOneFullSession(): void
    {
        $payload = json_encode(['project' => 'alpha', 'task' => '7', 'step' => 'build_job', 'outcome' => 'passed'], JSON_THROW_ON_ERROR);

        $soFar = $this->soFarWith([
            $this->row($this->runOf('alpha', 7, 'run-1'), BuildStep::Clone, 0),
            new RecordedEvent(Uuid::v4(), new LedgerEvent(LedgerEventKind::BuildStepEnded, $payload), $this->at(60)),
        ]);

        self::assertEquals(new TaskSoFar(BuildLimits::SESSION_SECONDS, 0), $soFar);
    }

    public function testACloneRowRecordedAfterTheBuildJobRowCountsTheJobAsOneFullSession(): void
    {
        $earlier = $this->runOf('alpha', 7, 'run-1');

        $soFar = $this->soFarWith([
            $this->row($earlier, BuildStep::BuildJob, 0),
            $this->row($earlier, BuildStep::Clone, 60),
        ]);

        self::assertEquals(new TaskSoFar(BuildLimits::SESSION_SECONDS, 0), $soFar);
    }

    public function testTheRunningRunAndTheRowsOfOtherTasksAndProjectsAreNotCounted(): void
    {
        $soFar = $this->soFarWith([
            $this->row($this->current(), BuildStep::BuildJob, 60, 10),
            $this->row($this->runOf('alpha', 8, 'run-2'), BuildStep::BuildJob, 60, 10),
            $this->row($this->runOf('beta', 7, 'run-3'), BuildStep::BuildJob, 60, 10),
        ]);

        self::assertEquals(new TaskSoFar(0, 0), $soFar);
    }

    public function testAnEarlierJobWhoseUsageWasNotReadAddsItsTimeAndNoTokens(): void
    {
        $earlier = $this->runOf('alpha', 7, 'run-1');
        $unread = new EndedStep(BuildStep::BuildJob, BuildStepOutcome::Failed, 'killed', null, SessionUsage::withoutUsage(UsageReading::NotReported));

        $soFar = $this->soFarWith([
            $this->row($earlier, BuildStep::Clone, 0),
            new RecordedEvent(Uuid::v4(), new LedgerEvent(LedgerEventKind::BuildStepEnded, $earlier->stepPayload($unread)), $this->at(900)),
        ]);

        self::assertEquals(new TaskSoFar(900, 0), $soFar);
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

        return new EarlierBuildJobs($ledger)->of($this->current());
    }

    private function current(): BuildRun
    {
        return $this->runOf('alpha', 7, 'run-now');
    }

    private function runOf(string $project, int $task, string $id): BuildRun
    {
        return new BuildRun($project, $task, $id);
    }

    private function row(BuildRun $run, BuildStep $step, int $second, ?int $outputTokens = null): RecordedEvent
    {
        $usage = null === $outputTokens ? null : SessionUsage::read(new BuildUsage(0, $outputTokens, 0, 0));
        $ended = new EndedStep($step, BuildStepOutcome::Passed, null, null, $usage);

        return new RecordedEvent(Uuid::v4(), new LedgerEvent(LedgerEventKind::BuildStepEnded, $run->stepPayload($ended)), $this->at($second));
    }

    private function at(int $second): DateTimeImmutable
    {
        return new DateTimeImmutable(self::START)->modify(sprintf('+%d seconds', $second));
    }
}
