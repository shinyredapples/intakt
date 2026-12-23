<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\UseCase\CheckMainHead;

use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\HandBack\UseCase\CheckHandBack\RepositoryGit;
use Intakt\Core\HandBack\UseCase\CheckMainHead\CheckMainHead;
use Intakt\Core\HandBack\UseCase\CheckMainHead\CheckMainHeadCommand;
use Intakt\Core\HandBack\UseCase\CheckMainHead\CheckMainHeadInput;
use Intakt\Core\HandBack\UseCase\CheckMainHead\MainNotChecked;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckedHead;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckHeadInJob;
use Intakt\Core\HandBack\UseCase\RunCheckJob\OutcomeReport;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Tests\Core\HandBack\BuildHistory;
use Intakt\Tests\Core\HandBack\CheckJobsFor;
use Intakt\Tests\Core\Job\OutputFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(CheckMainHead::class)]
#[CoversClass(CheckMainHeadCommand::class)]
#[CoversClass(CheckMainHeadInput::class)]
#[CoversClass(MainNotChecked::class)]
#[CoversClass(CheckHeadInJob::class)]
#[CoversClass(CheckedHead::class)]
#[CoversClass(OutcomeReport::class)]
final class CheckMainHeadCommandTest extends TestCase
{
    private BuildHistory $history;

    public function testTheJobGetsMainsCommitAndTheGatesStepsWithTheLimitsAndNetworkOfThePrePushCheck(): void
    {
        $this->history->checkout('main');
        $main = $this->history->commitFile('added-on-main.txt', "on main\n", 'Move main');
        $this->history->push('main');
        $ran = [];
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec) use (&$ran): JobResult {
            $ran[] = $spec;

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of(['check-result' => "passed\n"]));
        });

        $this->executed($runner, $this->history->mirror);

        self::assertCount(1, $ran);
        self::assertSame(['intakt-check', '/input/mirror', '--main', $main, '--', 'composer install --no-interaction --no-progress', 'bin/check --fast'], array_slice([...$ran[0]->command], 3));
        self::assertEquals([new JobInput((string) realpath($this->history->mirror), '/input/mirror')], $ran[0]->inputs);
        self::assertEquals(new JobLimits(4 * 1024 ** 3, 2.0, 1800), $ran[0]->limits);
        self::assertSame(['repo.packagist.org', 'api.github.com', 'codeload.github.com'], [...$ran[0]->egress->hosts]);
    }

    /**
     * @return iterable<string, array{JobCause, array<string, string>, int, string}>
     */
    public static function endsOfTheJob(): iterable
    {
        yield 'passed' => [JobCause::Exited, ['check-result' => "passed\n", 'check.log' => "ok\n"], Command::SUCCESS, 'ok passed'];
        yield 'failed' => [JobCause::Exited, ['check-result' => "failed 2\n", 'check.log' => "1 test failed\n"], Command::FAILURE, 'failed: the check command failed (exit code 2)'];
        yield 'timed out' => [JobCause::TimedOut, ['check.log' => "still running\n"], Command::FAILURE, 'failed: the job ran out of time'];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('endsOfTheJob')]
    public function testACheckOfMainReportsHowItsJobEnded(JobCause $cause, array $files, int $status, string $report): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturn(new JobResult(new JobEnd($cause, 0), OutputFiles::of($files)));

        $tester = $this->executed($runner, $this->history->mirror);

        self::assertSame($status, $tester->getStatusCode());
        self::assertStringContainsString($report, $this->flat($tester));
    }

    public function testAMirrorWhoseHeadNamesNoCommitIsRefusedAndStartsNoJob(): void
    {
        $this->history->inMirror('symbolic-ref', 'HEAD', 'refs/heads/none');

        $tester = $this->executed($this->runnerNeverCalled(), $this->history->mirror);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('it is no bare repository whose HEAD names a commit', $this->flat($tester));
    }

    #[TestWith([''])]
    #[TestWith(['no-such-folder'])]
    public function testARepositoryThatIsNoFolderIsRefusedAndStartsNoJob(string $repository): void
    {
        $tester = $this->executed($this->runnerNeverCalled(), $repository);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('there is no such folder', $this->flat($tester));
    }

    public function testAnEngineThatCannotBeReachedIsPrintedAndFails(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(DockerEngineFailed::noSocket('/var/run/docker.sock'));

        $tester = $this->executed($runner, $this->history->mirror);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('there is no socket at /var/run/docker.sock', $this->flat($tester));
    }

    protected function setUp(): void
    {
        $this->history = new BuildHistory();
    }

    protected function tearDown(): void
    {
        $this->history->remove();
    }

    private function executed(JobRunner $runner, string $repository): CommandTester
    {
        $check = new CheckMainHead(new RepositoryGit(new HardenedGit()), new CheckJobsFor($this->history->folder)->headInJob($runner));
        $application = new Application();
        $application->addCommand(new CheckMainHeadCommand($check, new OutcomeReport()));
        $tester = new CommandTester($application->find('intakt:check:main'));
        $tester->execute(['repository' => $repository, 'image' => 'job-image']);

        return $tester;
    }

    private function flat(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    private function runnerNeverCalled(): JobRunner
    {
        $runner = $this->createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');

        return $runner;
    }
}
