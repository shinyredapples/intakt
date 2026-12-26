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
use Symfony\Component\Filesystem\Filesystem;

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

    // A main without a lock file, because its check runs the same step also when it gets no folder for a cache.
    public function testTheJobGetsMainsCommitAndTheStepThatFillsTheCacheWithTheLimitsAndNetworkOfThePrePushCheck(): void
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
        self::assertSame(['intakt-check', '/input/mirror', '--main', $main, '--no-gates-cache', '--', 'composer install --no-interaction --no-progress', 'bin/check --only=cs,phpstan,rector'], array_slice([...$ran[0]->command], 3));
        self::assertEquals([new JobInput((string) realpath($this->history->mirror), '/input/mirror')], $ran[0]->inputs);
        self::assertEquals(new JobLimits(4 * 1024 ** 3, 2.0, 1800), $ran[0]->limits);
        self::assertSame(['repo.packagist.org', 'packagist.org', 'api.github.com', 'codeload.github.com'], [...$ran[0]->egress->hosts]);
    }

    public function testAConfiguredCheckCommandReplacesTheGatesStepsInACheckOfMain(): void
    {
        $steps = [];
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec) use (&$steps): JobResult {
            $command = [...$spec->command];
            $steps = array_slice($command, (int) array_search('--', $command, true) + 1);

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of(['check-result' => "passed\n"]));
        });

        $this->executed($runner, $this->history->mirror, ['--check-command' => 'make check']);

        self::assertSame(['make check'], $steps);
    }

    /**
     * @return iterable<string, array{JobResult, int, string}>
     */
    public static function endsOfTheJob(): iterable
    {
        yield 'passed' => [new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of(['check-result' => "passed\n", 'check.log' => "ok\n"])), Command::SUCCESS, 'ok passed'];
        yield 'failed' => [new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of(['check-result' => "failed 2\n", 'check.log' => "1 test failed\n"])), Command::FAILURE, 'failed: the check command failed (exit code 2)'];
        yield 'timed out' => [new JobResult(new JobEnd(JobCause::TimedOut, 0), OutputFiles::of(['check.log' => "still running\n"])), Command::FAILURE, 'failed: the job ran out of time'];
    }

    #[DataProvider('endsOfTheJob')]
    public function testACheckOfMainReportsHowItsJobEnded(JobResult $result, int $status, string $report): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturn($result);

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

    public function testALockFileOfMainThatGitCannotReadIsReportedAsMainNotCheckedAndNotAsAHandBack(): void
    {
        $this->history->checkout('main');
        $this->history->commitFile('composer.json', "{}\n", 'Add the manifest');
        $this->history->push('main');
        $blob = $this->history->inMirror('rev-parse', 'main:composer.json');
        new Filesystem()->remove($this->history->mirror.'/objects/'.substr($blob, 0, 2).'/'.substr($blob, 2));

        $tester = $this->executed($this->runnerNeverCalled(), $this->history->mirror);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('git could not read the lock files of its head', $this->flat($tester));
        self::assertStringNotContainsString('hand-back could not be checked', $this->flat($tester));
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

    /**
     * @param array<string, string> $options
     */
    private function executed(JobRunner $runner, string $repository, array $options = []): CommandTester
    {
        $check = new CheckMainHead(new RepositoryGit(new HardenedGit()), new CheckJobsFor($this->history->folder)->headInJob($runner));
        $application = new Application();
        $application->addCommand(new CheckMainHeadCommand($check, new OutcomeReport()));
        $tester = new CommandTester($application->find('intakt:check:main'));
        $tester->execute(['repository' => $repository, 'image' => 'job-image', ...$options]);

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
