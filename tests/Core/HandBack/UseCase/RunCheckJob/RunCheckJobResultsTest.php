<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\UseCase\RunCheckJob;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\HandBack\Contract\CheckJob;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HandBack;
use Intakt\Core\HandBack\Contract\HeadCheckResult;
use Intakt\Core\HandBack\Contract\PassedGates;
use Intakt\Core\HandBack\Contract\RefusedHandBack;
use Intakt\Core\HandBack\Domain\CheckResultLine;
use Intakt\Core\HandBack\Domain\CheckResultRecord;
use Intakt\Core\HandBack\Infrastructure\StoredCheckResults;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Plugin\Forge\Contract\JobCredentials;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\HandBack\BuildHistory;
use Intakt\Tests\Core\HandBack\CheckJobsFor;
use Intakt\Tests\Core\Job\OutputFiles;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(RunCheckJob::class)]
#[UsesClass(StoredCheckResults::class)]
#[UsesClass(CheckResultLine::class)]
#[UsesClass(CheckResultRecord::class)]
#[UsesClass(HeadCheckResult::class)]
#[UsesClass(PassedGates::class)]
final class RunCheckJobResultsTest extends KernelTestCase
{
    private BuildHistory $history;

    public function testACheckJobThatRanRecordsItsVerdictAndPassedGatesForTheAcceptedHead(): void
    {
        $head = $this->history->commitFile('feature.txt', "new\n", 'Add a feature');

        $outcome = $this->whenTheJobLeaves(['check-result' => "failed 1\n", ...$this->steps("\$ bin/check --fast\n", "{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"tests\",\"ok\":false}\n{\"result\":\"fail\",\"failed\":[\"tests\"]}\n")]);

        self::assertInstanceOf(CheckJobOutcome::class, $outcome);
        $result = $this->results()->ofHead($head);
        self::assertSame([CheckVerdict::Failed, ['cs'], null], [$result?->verdict, $this->gates($result?->passedGates), $result?->testCount]);
        self::assertGreaterThanOrEqual(0, $result?->milliseconds);
    }

    public function testTheRecordedDurationIsTheJobsTimeOnTheCheckClockInMilliseconds(): void
    {
        $head = $this->history->commitFile('feature.txt', "new\n", 'Add a feature');
        $clock = new MockClock('2026-11-20 10:00:00 UTC');
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function () use ($clock): JobResult {
            $clock->sleep(1.5);

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of(['check-result' => "passed\n", 'check.log' => "ok\n"]));
        });

        $outcome = new CheckJobsFor($this->history->folder, $this->results())->runCheckJob($runner, clock: $clock)->run($this->job($this->history->bundle('main..task')));

        self::assertInstanceOf(CheckJobOutcome::class, $outcome);
        self::assertSame([1, 1500], [$outcome->jobSeconds, $this->results()->ofHead($head)?->milliseconds]);
    }

    public function testACheckJobWithoutAReadableResultLineRecordsVerdictAndDurationOnly(): void
    {
        $head = $this->history->commitFile('feature.txt', "new\n", 'Add a feature');

        $this->whenTheJobLeaves(['check-result' => "passed\n", ...$this->steps("\$ make check\n", "all good\n")]);

        $result = $this->results()->ofHead($head);
        self::assertSame([CheckVerdict::Passed, null, null], [$result?->verdict, $this->gates($result?->passedGates), $result?->testCount]);
    }

    public function testAResultLineOfAnEarlierStepIsNotRecordedForALastStepThatPrintedNone(): void
    {
        $head = $this->history->commitFile('feature.txt', "new\n", 'Add a feature');

        $this->whenTheJobLeaves(['check-result' => "failed 137\n", ...$this->steps("\$ composer install\n{\"gate\":\"cs\",\"ok\":true}\n{\"result\":\"pass\",\"failed\":[],\"tests\":12}\n\$ bin/check\n", "Killed\n")]);

        $result = $this->results()->ofHead($head);
        self::assertSame([CheckVerdict::Failed, null, null], [$result?->verdict, $this->gates($result?->passedGates), $result?->testCount]);
    }

    public function testAShellTraceAfterTheResultLineOfTheLastStepKeepsItsGatesAndCount(): void
    {
        $head = $this->history->commitFile('feature.txt', "new\n", 'Add a feature');

        $this->whenTheJobLeaves(['check-result' => "passed\n", ...$this->steps("\$ configured check wrapper\n", "\$ printf '%s\\n' '{\"gate\":\"cs\",\"ok\":true}' '{\"result\":\"pass\",\"failed\":[],\"tests\":12}'\n{\"gate\":\"cs\",\"ok\":true}\n{\"result\":\"pass\",\"failed\":[],\"tests\":12}\n\$ printf '%s\\n' 'Check complete'\nCheck complete\n")]);

        $result = $this->results()->ofHead($head);
        self::assertSame([['cs'], 12], [$this->gates($result?->passedGates), $result?->testCount]);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function logsWithoutAReadableStepStart(): iterable
    {
        $log = "\$ bin/check\n{\"gate\":\"cs\",\"ok\":true}\n{\"result\":\"pass\",\"failed\":[]}\n";

        yield 'no step start' => [['check.log' => $log]];
        yield 'a step start past the end of the log' => [['check.log' => $log, 'check-step' => (strlen($log) + 1)."\n"]];
        yield 'a step start that is no number' => [['check.log' => $log, 'check-step' => "twelve\n"]];
        yield 'a negative step start' => [['check.log' => $log, 'check-step' => "-1\n"]];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('logsWithoutAReadableStepStart')]
    public function testALogWithoutAReadableStartOfTheLastStepRecordsVerdictAndDurationOnly(array $files): void
    {
        $head = $this->history->commitFile('feature.txt', "new\n", 'Add a feature');

        $this->whenTheJobLeaves(['check-result' => "passed\n", ...$files]);

        $result = $this->results()->ofHead($head);
        self::assertSame([CheckVerdict::Passed, null], [$result?->verdict, $this->gates($result?->passedGates)]);
    }

    public function testAStepStartRightAtTheEndOfTheLogRecordsVerdictAndDurationOnly(): void
    {
        $head = $this->history->commitFile('feature.txt', "new\n", 'Add a feature');

        $this->whenTheJobLeaves(['check-result' => "passed\n", ...$this->steps("{\"gate\":\"cs\",\"ok\":true}\n{\"result\":\"pass\",\"failed\":[]}\n\$ true\n", '')]);

        self::assertSame([CheckVerdict::Passed, null], [$this->results()->ofHead($head)?->verdict, $this->gates($this->results()->ofHead($head)?->passedGates)]);
    }

    public function testAJobKilledAtItsMemoryLimitIsRecordedWithItsVerdict(): void
    {
        $head = $this->history->commitFile('feature.txt', "new\n", 'Add a feature');

        $this->whenTheJobLeaves(['check.log' => "\$ bin/check --fast\n"], new JobEnd(JobCause::MemoryKilled, 137));

        self::assertSame(CheckVerdict::MemoryKilled, $this->results()->ofHead($head)?->verdict);
    }

    public function testACheckJobThatLeftNoWellFormedResultRecordsNoGatesAndNoCount(): void
    {
        $head = $this->history->commitFile('feature.txt', "new\n", 'Add a feature');

        $this->whenTheJobLeaves($this->steps("\$ bin/check\n", "{\"gate\":\"cs\",\"ok\":true}\n{\"result\":\"pass\",\"failed\":[],\"tests\":12}\n"));

        $result = $this->results()->ofHead($head);
        self::assertSame([CheckVerdict::NoResult, null, null], [$result?->verdict, $this->gates($result?->passedGates), $result?->testCount]);
    }

    public function testAJobKilledAfterItsLastStepPrintedAResultLineKeepsItsGatesAndCount(): void
    {
        $head = $this->history->commitFile('feature.txt', "new\n", 'Add a feature');

        $this->whenTheJobLeaves($this->steps("\$ bin/check\n", "{\"gate\":\"cs\",\"ok\":true}\n{\"result\":\"pass\",\"failed\":[],\"tests\":12}\n"), new JobEnd(JobCause::TimedOut, 137));

        $result = $this->results()->ofHead($head);
        self::assertSame([CheckVerdict::TimedOut, ['cs'], 12], [$result?->verdict, $this->gates($result?->passedGates), $result?->testCount]);
    }

    public function testARefusedHandBackRecordsNothing(): void
    {
        $head = $this->history->commit('Build work');
        $runner = $this->createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');

        $outcome = $this->checkJob($runner)->run($this->job($this->history->file('no bundle')));

        self::assertInstanceOf(RefusedHandBack::class, $outcome);
        self::assertNull($this->results()->ofHead($head));
    }

    protected function setUp(): void
    {
        self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
        $this->history = new BuildHistory();
    }

    protected function tearDown(): void
    {
        $this->history->remove();
        parent::tearDown();
    }

    /**
     * @return array{'check.log': string, 'check-step': string}
     */
    private function steps(string $beforeTheLastStep, string $lastStep): array
    {
        return ['check.log' => $beforeTheLastStep.$lastStep, 'check-step' => strlen($beforeTheLastStep)."\n"];
    }

    /**
     * @param array<string, string> $files
     */
    private function whenTheJobLeaves(array $files, ?JobEnd $end = null): CheckJobOutcome|RefusedHandBack
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturn(new JobResult($end ?? new JobEnd(JobCause::Exited, 1), OutputFiles::of($files)));

        return $this->checkJob($runner)->run($this->job($this->history->bundle('main..task')));
    }

    private function checkJob(JobRunner $runner): RunCheckJob
    {
        return new CheckJobsFor($this->history->folder, $this->results())->runCheckJob($runner);
    }

    private function job(string $bundle): CheckJob
    {
        return new CheckJob(new HandBack($this->history->mirror, 'task', $bundle, false, new JobCredentials()), 'job-image', null, new Paths());
    }

    private function results(): StoredCheckResults
    {
        $results = self::getContainer()->get(StoredCheckResults::class);
        self::assertInstanceOf(StoredCheckResults::class, $results);

        return $results;
    }

    /**
     * @return ?list<string>
     */
    private function gates(?PassedGates $gates): ?array
    {
        return $gates instanceof PassedGates ? iterator_to_array($gates, false) : null;
    }
}
