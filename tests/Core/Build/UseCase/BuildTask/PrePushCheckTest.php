<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Contract\TaskKind;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\HandBackFile;
use Intakt\Core\Build\UseCase\BuildTask\PrePushCheck;
use Intakt\Core\Build\UseCase\BuildTask\PrePushResult;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\HandBack\Contract\CheckJob;
use Intakt\Core\HandBack\Contract\CheckJobNotRecorded;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\CheckJobs;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HandBack;
use Intakt\Core\HandBack\Contract\HandBackBranchRefused;
use Intakt\Core\HandBack\Contract\HandBackNotChecked;
use Intakt\Core\HandBack\Contract\RegressionRun;
use Intakt\Core\HandBack\Contract\RegressionRuns;
use Intakt\Core\HandBack\Contract\RegressionTests;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Plugin\Forge\Contract\JobCredentials;
use Intakt\Tests\Core\Build\OneLogin;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

#[CoversClass(PrePushCheck::class)]
#[CoversClass(HandBackFile::class)]
#[UsesClass(BuildJobOutcome::class)]
#[UsesClass(OneLogin::class)]
#[UsesClass(PrePushResult::class)]
#[UsesClass(BuildTaskRequest::class)]
#[UsesClass(CheckJob::class)]
#[UsesClass(CheckJobOutcome::class)]
#[UsesClass(CheckVerdict::class)]
#[UsesClass(Paths::class)]
#[UsesClass(RegressionRuns::class)]
#[UsesClass(RegressionRun::class)]
#[UsesClass(HandBackNotChecked::class)]
#[UsesClass(HandBack::class)]
#[UsesClass(HandBackBranchRefused::class)]
#[UsesClass(JobCredentials::class)]
#[UsesClass(CheckJobNotRecorded::class)]
#[UsesClass(JobEventNotRecorded::class)]
final class PrePushCheckTest extends TestCase
{
    private string $folder = '';

    public function testARefusedBranchBecomesTheFailureText(): void
    {
        $failure = $this->checkThrowing(HandBackBranchRefused::isMain('main'))->resultOf($this->request(), $this->built(), TaskKind::Task)->failure;

        self::assertSame('the task\'s branch "main" is main itself', $failure);
    }

    public function testAnUnexpectedInvalidArgumentExceptionFromTheCheckJobPassesThrough(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('a bug in the check job'));

        $this->checkThrowing(new InvalidArgumentException('a bug in the check job'))->resultOf($this->request(), $this->built(), TaskKind::Task);
    }

    public function testThePrePushCheckGetsTheLoginTheBuildJobHeldAndNoneForAJobThatHeldNone(): void
    {
        $mounted = [];
        $jobs = self::createStub(CheckJobs::class);
        $jobs->method('run')->willReturnCallback(static function (CheckJob $job) use (&$mounted): CheckJobOutcome {
            $mounted[] = [...$job->handBack->mountedCredentials];

            return new CheckJobOutcome(CheckVerdict::Passed);
        });
        $checkout = self::createStub(BuildCheckout::class);
        $checkout->method('mirrorOf')->willReturn($this->folder.'/mirror');
        $check = new PrePushCheck($jobs, new HandBackFile($checkout, new Filesystem(), $this->folder.'/hand-backs'), new NoRegressionTests(), new NullLogger());

        foreach ([new OneLogin()->claudeCode(), null] as $login) {
            $check->resultOf($this->request(), $this->built($login), TaskKind::Task);
        }

        self::assertSame([[OneLogin::TOKEN], []], $mounted);
    }

    public function testATaskThatIsNotABugRunsNoRegressionTests(): void
    {
        $regressionTests = $this->createMock(RegressionTests::class);
        $regressionTests->expects(self::never())->method('run');

        $failure = $this->passingCheck($regressionTests, new NullLogger())->resultOf($this->request(), $this->built(), TaskKind::Task)->failure;

        self::assertNull($failure);
    }

    public function testABugHeadWhoseNewTestFailsOnTheBaseAndPassesOnTheHeadPassesThePrePushCheck(): void
    {
        $regressionTests = self::createStub(RegressionTests::class);
        $regressionTests->method('run')->willReturn(new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Failed, RegressionRun::Passed));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'The regression tests of a bug head ran.',
            ['project' => 'alpha', 'tests' => ['tests/FooTest.php'], 'base' => 'failed', 'head' => 'passed'],
        );

        $failure = $this->passingCheck($regressionTests, $logger)->resultOf($this->request(), $this->built(), TaskKind::Bug)->failure;

        self::assertNull($failure);
    }

    public function testABugHeadWhoseTestProvesTheFixHandsBackItsRegressionRuns(): void
    {
        $runs = new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Failed, RegressionRun::Passed);
        $regressionTests = self::createStub(RegressionTests::class);
        $regressionTests->method('run')->willReturn($runs);

        $result = $this->passingCheck($regressionTests, new NullLogger())->resultOf($this->request(), $this->built(), TaskKind::Bug);

        self::assertSame($runs, $result->runs);
    }

    public function testAPassedCheckJobHandsBackTheSecondsItRan(): void
    {
        $result = $this->passingCheck(self::createStub(RegressionTests::class), new NullLogger(), new CheckJobOutcome(CheckVerdict::Passed, jobSeconds: 250))->resultOf($this->request(), $this->built(), TaskKind::Task);

        self::assertSame([null, 250], [$result->failure, $result->checkSeconds]);
    }

    public function testAFailedCheckJobStillHandsBackTheSecondsItRan(): void
    {
        $result = $this->passingCheck(self::createStub(RegressionTests::class), new NullLogger(), new CheckJobOutcome(CheckVerdict::Failed, 1, jobSeconds: 90))->resultOf($this->request(), $this->built(), TaskKind::Task);

        self::assertSame(['the check command failed (exit code 1)', 90], [$result->failure, $result->checkSeconds]);
    }

    public function testACheckThatEndedBeforeItsJobStartedHandsBackNoSeconds(): void
    {
        $result = $this->passingCheck(self::createStub(RegressionTests::class), new NullLogger(), new CheckJobOutcome(CheckVerdict::LostContent))->resultOf($this->request(), $this->built(), TaskKind::Task);

        self::assertNotNull($result->failure);
        self::assertNull($result->checkSeconds);
    }

    public function testACheckJobThatCouldNotRunHandsBackNoSeconds(): void
    {
        $result = $this->checkThrowing(HandBackBranchRefused::isMain('main'))->resultOf($this->request(), $this->built(), TaskKind::Task);

        self::assertNull($result->checkSeconds);
    }

    public function testACheckJobWhoseEndTheLedgerDidNotRecordFailsAndKeepsItsSeconds(): void
    {
        $result = $this->checkThrowing(CheckJobNotRecorded::after(60, JobEventNotRecorded::for('job_ended', 'insert failed')))->resultOf($this->request(), $this->built(), TaskKind::Task);

        self::assertSame(['The ledger did not record the job event "job_ended": insert failed', 60], [$result->failure, $result->checkSeconds]);
    }

    public function testACheckJobWhoseEgressRefusalTheLedgerDidNotRecordFailsAndKeepsItsSeconds(): void
    {
        $result = $this->checkThrowing(CheckJobNotRecorded::after(60, JobEventNotRecorded::for('job_egress_refused', 'insert failed')))->resultOf($this->request(), $this->built(), TaskKind::Task);

        self::assertSame(['The ledger did not record the job event "job_egress_refused": insert failed', 60], [$result->failure, $result->checkSeconds]);
    }

    public function testABundleThatCannotBeRemovedAfterTheCheckFailsAndKeepsTheSeconds(): void
    {
        $jobs = self::createStub(CheckJobs::class);
        $jobs->method('run')->willReturn(new CheckJobOutcome(CheckVerdict::Passed, jobSeconds: 60));
        $checkout = self::createStub(BuildCheckout::class);
        $checkout->method('mirrorOf')->willReturn($this->folder.'/mirror');
        $files = new class extends Filesystem {
            /**
             * @param string|iterable<mixed> $files
             */
            public function remove(string|iterable $files): void
            {
                throw new IOException('bundle cleanup failed');
            }
        };

        $result = new PrePushCheck($jobs, new HandBackFile($checkout, $files, $this->folder.'/hand-backs'), new NoRegressionTests(), new NullLogger())->resultOf($this->request(), $this->built(), TaskKind::Task);

        self::assertSame(['bundle cleanup failed', 60], [$result->failure, $result->checkSeconds]);
    }

    public function testABundleThatCannotBeWrittenFailsWithNoSeconds(): void
    {
        $jobs = self::createStub(CheckJobs::class);
        $jobs->method('run')->willReturn(new CheckJobOutcome(CheckVerdict::Passed, jobSeconds: 60));
        $checkout = self::createStub(BuildCheckout::class);
        $files = new class extends Filesystem {
            public function dumpFile(string $filename, $content): void
            {
                throw new IOException('bundle write failed');
            }
        };

        $result = new PrePushCheck($jobs, new HandBackFile($checkout, $files, $this->folder.'/hand-backs'), new NoRegressionTests(), new NullLogger())->resultOf($this->request(), $this->built(), TaskKind::Task);

        self::assertSame(['bundle write failed', null], [$result->failure, $result->checkSeconds]);
    }

    public function testTheRegressionRunsOfABugKeepOnlyTheCheckJobsSeconds(): void
    {
        $runs = new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Failed, RegressionRun::Passed);
        $regressionTests = self::createStub(RegressionTests::class);
        $regressionTests->method('run')->willReturn($runs);

        $result = $this->passingCheck($regressionTests, new NullLogger(), new CheckJobOutcome(CheckVerdict::Passed, jobSeconds: 250))->resultOf($this->request(), $this->built(), TaskKind::Bug);

        self::assertSame([$runs, 250], [$result->runs, $result->checkSeconds]);
    }

    public function testATaskThatIsNotABugHandsBackNoRuns(): void
    {
        $result = $this->passingCheck(self::createStub(RegressionTests::class), new NullLogger())->resultOf($this->request(), $this->built(), TaskKind::Task);

        self::assertNull($result->runs);
    }

    public function testABugHeadWhoseNewTestAlsoPassesOnTheBaseFailsThePrePushCheckWithTheReason(): void
    {
        $regressionTests = self::createStub(RegressionTests::class);
        $regressionTests->method('run')->willReturn(new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Passed, RegressionRun::Passed));

        $failure = $this->passingCheck($regressionTests, new NullLogger())->resultOf($this->request(), $this->built(), TaskKind::Bug)->failure;

        self::assertSame('the new test of a bug also passes on the base, so it proves nothing', $failure);
    }

    public function testABugHeadWithoutANewTestFailsThePrePushCheckWithTheReason(): void
    {
        $regressionTests = self::createStub(RegressionTests::class);
        $regressionTests->method('run')->willReturn(RegressionRuns::noTest());

        $failure = $this->passingCheck($regressionTests, new NullLogger())->resultOf($this->request(), $this->built(), TaskKind::Bug)->failure;

        self::assertSame('the head of a bug adds no regression test', $failure);
    }

    public function testABugHeadWithoutANewTestRecordsTheFailedChecksCause(): void
    {
        $regressionTests = self::createStub(RegressionTests::class);
        $regressionTests->method('run')->willReturn(RegressionRuns::noTest());

        $cause = $this->passingCheck($regressionTests, new NullLogger())->resultOf($this->request(), $this->built(), TaskKind::Bug)->cause;

        self::assertSame(OutcomeCause::FailedChecks, $cause);
    }

    public function testABugHeadWhoseNewTestAlsoPassesOnTheBaseRecordsTheFailedChecksCause(): void
    {
        $regressionTests = self::createStub(RegressionTests::class);
        $regressionTests->method('run')->willReturn(new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Passed, RegressionRun::Passed));

        $cause = $this->passingCheck($regressionTests, new NullLogger())->resultOf($this->request(), $this->built(), TaskKind::Bug)->cause;

        self::assertSame(OutcomeCause::FailedChecks, $cause);
    }

    public function testABugHeadWhoseTestProvesTheFixRecordsNoCause(): void
    {
        $regressionTests = self::createStub(RegressionTests::class);
        $regressionTests->method('run')->willReturn(new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Failed, RegressionRun::Passed));

        $cause = $this->passingCheck($regressionTests, new NullLogger())->resultOf($this->request(), $this->built(), TaskKind::Bug)->cause;

        self::assertNull($cause);
    }

    public function testABugHeadWhoseTestOnlyErroredOnTheBaseStillPassesThePrePushCheck(): void
    {
        $regressionTests = self::createStub(RegressionTests::class);
        $regressionTests->method('run')->willReturn(new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Errored, RegressionRun::Passed));

        $failure = $this->passingCheck($regressionTests, new NullLogger())->resultOf($this->request(), $this->built(), TaskKind::Bug)->failure;

        self::assertNull($failure);
    }

    public function testABugWhoseRegressionTestsCouldNotRunStillPassesThePrePushCheck(): void
    {
        $regressionTests = self::createStub(RegressionTests::class);
        $regressionTests->method('run')->willThrowException(HandBackNotChecked::in('mirror', 'it is gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        $failure = $this->passingCheck($regressionTests, $logger)->resultOf($this->request(), $this->built(), TaskKind::Bug)->failure;

        self::assertNull($failure);
    }

    public function testARegressionScriptThatCannotBeReadDoesNotChangeThePrePushVerdict(): void
    {
        $regressionTests = self::createStub(RegressionTests::class);
        $regressionTests->method('run')->willThrowException(new IOException('Failed to read file "docker/job/regression.sh"'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        $failure = $this->passingCheck($regressionTests, $logger)->resultOf($this->request(), $this->built(), TaskKind::Bug)->failure;

        self::assertNull($failure);
    }

    public function testABugHeadThatFailsTheCheckRunsNoRegressionTests(): void
    {
        $jobs = self::createStub(CheckJobs::class);
        $jobs->method('run')->willReturn(new CheckJobOutcome(CheckVerdict::Failed, 1));
        $regressionTests = $this->createMock(RegressionTests::class);
        $regressionTests->expects(self::never())->method('run');
        $checkout = self::createStub(BuildCheckout::class);
        $checkout->method('mirrorOf')->willReturn($this->folder.'/mirror');

        $failure = new PrePushCheck($jobs, new HandBackFile($checkout, new Filesystem(), $this->folder.'/hand-backs'), $regressionTests, new NullLogger())->resultOf($this->request(), $this->built(), TaskKind::Bug)->failure;

        self::assertSame('the check command failed (exit code 1)', $failure);
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-pre-push-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function checkThrowing(Throwable $failure): PrePushCheck
    {
        $jobs = self::createStub(CheckJobs::class);
        $jobs->method('run')->willThrowException($failure);
        $checkout = self::createStub(BuildCheckout::class);
        $checkout->method('mirrorOf')->willReturn($this->folder.'/mirror');

        return new PrePushCheck($jobs, new HandBackFile($checkout, new Filesystem(), $this->folder.'/hand-backs'), new NoRegressionTests(), new NullLogger());
    }

    private function passingCheck(RegressionTests $regressionTests, LoggerInterface $logger, ?CheckJobOutcome $outcome = null): PrePushCheck
    {
        $jobs = self::createStub(CheckJobs::class);
        $jobs->method('run')->willReturn($outcome ?? new CheckJobOutcome(CheckVerdict::Passed));
        $checkout = self::createStub(BuildCheckout::class);
        $checkout->method('mirrorOf')->willReturn($this->folder.'/mirror');

        return new PrePushCheck($jobs, new HandBackFile($checkout, new Filesystem(), $this->folder.'/hand-backs'), $regressionTests, $logger);
    }

    private function built(?AccountLogin $login = null): BuildJobOutcome
    {
        return new BuildJobOutcome(BuildVerdict::Built, 'BUNDLE', 'feat: x', login: $login);
    }

    private function request(): BuildTaskRequest
    {
        return new BuildTaskRequest('alpha', 7, $this->folder.'/remote', 'main', $this->folder.'/clone', 'intakt-job-alpha:1');
    }
}
