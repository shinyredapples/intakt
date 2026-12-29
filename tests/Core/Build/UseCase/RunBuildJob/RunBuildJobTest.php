<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\CodexSignIn;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Build\Contract\BuildBrief;
use Intakt\Core\Build\Contract\Decisions;
use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildObservation;
use Intakt\Core\Build\Domain\BuildProgress;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\BuildRemainder;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\BuildStopRule;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\BuildWatch;
use Intakt\Core\Build\Domain\DeveloperPrompt;
use Intakt\Core\Build\Domain\GatesAtOnce;
use Intakt\Core\Build\Domain\GatesByDefault;
use Intakt\Core\Build\Domain\QuestionRefused;
use Intakt\Core\Build\Domain\RemainderRefused;
use Intakt\Core\Build\Domain\SessionLog;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\TaskSoFar;
use Intakt\Core\Build\Domain\TrustedBuildFigures;
use Intakt\Core\Build\Domain\UntrustedBuildFigures;
use Intakt\Core\Build\Domain\UsageReading;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildCloneIsNoFolder;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobEndFailed;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobObserver;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildLoginNotProtected;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Build\UseCase\RunBuildJob\BundleTrees;
use Intakt\Core\Build\UseCase\RunBuildJob\ChangedFiles;
use Intakt\Core\Build\UseCase\RunBuildJob\IsolatedSessionLog;
use Intakt\Core\Build\UseCase\RunBuildJob\RecordedBuildStops;
use Intakt\Core\Build\UseCase\RunBuildJob\RejectedBuildLogin;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\RunningBuildWatch;
use Intakt\Core\Build\UseCase\RunBuildJob\StrippedBlobs;
use Intakt\Core\Build\UseCase\RunBuildJob\UnsupportedBuildProvider;
use Intakt\Core\Git\Contract\GitStream;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\EgressLogin;
use Intakt\Core\Job\Contract\HeldLogin;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputRefused;
use Intakt\Core\Job\Contract\JobRefused;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\UntrustedSource;
use Intakt\Plugin\Gate\Contract\Gate;
use Intakt\Plugin\PhpGate\Infrastructure\PhpGate;
use Intakt\Tests\Core\Ai\Infrastructure\NoCooldowns;
use Intakt\Tests\Core\Build\CliHosts;
use Intakt\Tests\Core\Job\OutputFiles;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(RunBuildJob::class)]
#[CoversClass(BuildJobOutcome::class)]
#[CoversClass(BuildVerdict::class)]
#[CoversClass(UnsupportedBuildProvider::class)]
#[CoversClass(BuildCloneIsNoFolder::class)]
#[CoversClass(RecordedBuildStops::class)]
#[CoversClass(BuildJobEndFailed::class)]
#[CoversClass(RunningBuildWatch::class)]
#[CoversClass(BuildJobObserver::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(RejectedBuildLogin::class)]
#[UsesClass(BuildStopRule::class)]
#[UsesClass(BuildWatch::class)]
#[UsesClass(BuildProgress::class)]
#[UsesClass(BuildLimits::class)]
#[UsesClass(TaskSoFar::class)]
#[UsesClass(BundleTrees::class)]
#[UsesClass(GitStream::class)]
#[UsesClass(ChangedFiles::class)]
#[UsesClass(StrippedBlobs::class)]
#[UsesClass(BuildObservation::class)]
#[UsesClass(TrustedBuildFigures::class)]
#[UsesClass(UntrustedBuildFigures::class)]
#[UsesClass(IsolatedSessionLog::class)]
#[UsesClass(SessionLog::class)]
#[UsesClass(SessionUsage::class)]
#[UsesClass(BuildUsage::class)]
#[UsesClass(UsageReading::class)]
#[UsesClass(BuildJob::class)]
#[UsesClass(BuildBrief::class)]
#[UsesClass(DeveloperPrompt::class)]
#[UsesClass(BuildQuestion::class)]
#[UsesClass(QuestionRefused::class)]
#[UsesClass(BuildRemainder::class)]
#[UsesClass(RemainderRefused::class)]
#[UsesClass(GatesAtOnce::class)]
#[UsesClass(GatesByDefault::class)]
#[UsesClass(Fence::class)]
#[UsesClass(PromptCut::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(PhpGate::class)]
#[UsesClass(JobSpec::class)]
#[UsesClass(HeldLogin::class)]
#[UsesClass(JobId::class)]
#[UsesClass(JobInput::class)]
#[UsesClass(JobLimits::class)]
#[UsesClass(JobEgress::class)]
#[UsesClass(JobResult::class)]
#[UsesClass(JobEnd::class)]
#[UsesClass(JobOutput::class)]
final class RunBuildJobTest extends TestCase
{
    private const string SCRIPT = __DIR__.'/../../../../../docker/job/build.sh';

    private const string PRECHECK = __DIR__.'/../../../../../docker/job/precheck.sh';

    private const string SESSION_STOPPED = "claude stopped by the orchestrator, its commits are kept\n";

    private string $folder = '';

    private ?JobSpec $ran = null;

    private string $promptSeen = '';

    private GatesAtOnce $gatesAtOnce;

    private mixed $toolTimeLimit = 1500;

    private string $script = self::SCRIPT;

    private string $precheck = self::PRECHECK;

    private RecordedBuildStops $stops;

    private MockClock $clock;

    private BuildLimits $limits;

    private TaskSoFar $earlier;

    private ?BuildStopCause $stopWhileRunning = null;

    private ?string $promptFolder = null;

    private ?Gate $gate = null;

    private ?RejectedBuildLogin $rejectedLogin = null;

    private string $workingDirectory = '';

    public function testAJobThatLeavesABundleAndTheTextIsBuilt(): void
    {
        $outcome = $this->runBuilds(OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n", 'build.log' => "log\n"]))->run($this->job());

        self::assertTrue($outcome->built());
        self::assertSame('BUNDLE', $outcome->bundle);
        self::assertSame("feat: x\n", $outcome->pullRequestText);
        self::assertSame("log\n", $outcome->log);
    }

    public function testAJobThatEndedCarriesWhatItsOutputShowedWithTheUsageAsUntrusted(): void
    {
        $usage = '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":40,"output_tokens":2,"cache_read_input_tokens":0,"cache_creation_input_tokens":0}}}'."\n";

        $outcome = $this->runBuilds(OutputFiles::of(['build.log' => "log\n", 'usage.log' => $usage]))->run($this->job());

        self::assertSame(42, $outcome->observation?->untrusted->usage->usage?->total());
        self::assertSame('2026-11-28T10:00:00+00:00', $outcome->observation->trusted->observedAt->format(DATE_ATOM));
    }

    public function testTheUsageOfTheCliMessagesInTheUsageLogIsCarriedInTheOutcome(): void
    {
        $usage = '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":5,"output_tokens":6,"cache_read_input_tokens":7,"cache_creation_input_tokens":8}}}'."\n";

        $outcome = $this->runBuilds(OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n", 'build.log' => "claude exited with 0\n", 'usage.log' => $usage]))->run($this->job());

        self::assertEquals(SessionUsage::read(new BuildUsage(5, 6, 7, 8)), $outcome->usage);
        self::assertSame("claude exited with 0\n", $outcome->log);
    }

    public function testUsageRecordsInTheBuildLogAreNotCounted(): void
    {
        $log = '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":5,"output_tokens":6,"cache_read_input_tokens":7,"cache_creation_input_tokens":8}}}'."\n";

        $outcome = $this->runBuilds(OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n", 'build.log' => $log]))->run($this->job());

        self::assertSame(UsageReading::NotReported, $outcome->usage?->reading);
    }

    public function testAKilledJobWithoutAUsageLogCarriesAUsageThatWasNotReported(): void
    {
        $outcome = $this->runBuilds(OutputFiles::of(['build.log' => "claude cut after 3000 seconds, its commits are kept\n"]), end: new JobEnd(JobCause::MemoryKilled, 137))->run($this->job());

        self::assertSame(BuildVerdict::MemoryKilled, $outcome->verdict);
        self::assertSame(UsageReading::NotReported, $outcome->usage?->reading);
    }

    public function testAJobKilledAtItsDeadlineStillCarriesTheUsageItsUsageLogHolds(): void
    {
        $usage = '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":5,"output_tokens":6,"cache_read_input_tokens":7,"cache_creation_input_tokens":8}}}'."\n";

        $outcome = $this->runBuilds(OutputFiles::of(['build.log' => '', 'usage.log' => $usage]), end: new JobEnd(JobCause::TimedOut, 137))->run($this->job());

        self::assertSame(BuildVerdict::TimedOut, $outcome->verdict);
        self::assertEquals(SessionUsage::read(new BuildUsage(5, 6, 7, 8)), $outcome->usage);
    }

    public function testAnOutputTheRunnerRefusedCarriesNoUsageAndNoObservation(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(JobOutputRefused::unlisted());

        $outcome = $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());

        self::assertNull($outcome->observation);
        self::assertSame(BuildVerdict::NoResult, $outcome->verdict);
        self::assertNull($outcome->usage);
    }

    public function testTheTiersModelAndTheBranchReachTheBuildScript(): void
    {
        (void) $this->runBuilds(OutputFiles::of([]), new ResolvedModel(Provider::ClaudeCode, 'claude-opus-5-5'))->run($this->job(Tier::Strong));

        self::assertNotNull($this->ran);
        self::assertSame(
            ['/bin/sh', '-c', (string) file_get_contents(self::SCRIPT), 'intakt-build', RunBuildJob::CLONE, RunBuildJob::PROMPT, 'task', 'claude-opus-5-5', '100', '3000', '', '1500'],
            [...$this->ran->command],
        );
    }

    #[TestWith([1800])]
    #[TestWith([1])]
    #[TestWith([2999])]
    public function testTheDeveloperSessionIsStartedWithTheToolTimeLimitFromConfiguration(int $seconds): void
    {
        $this->toolTimeLimit = $seconds;

        (void) $this->runBuilds(OutputFiles::of([]))->run($this->job());

        self::assertNotNull($this->ran);
        self::assertSame((string) $seconds, [...$this->ran->command][11]);
    }

    #[TestWith([3000])]
    #[TestWith([3001])]
    public function testAToolTimeLimitNotBelowTheSessionsAllowanceIsRefused(int $seconds): void
    {
        $this->toolTimeLimit = $seconds;

        $this->expectExceptionObject(new InvalidArgumentException(sprintf('The Developer\'s tool time limit must be at least 1 second and below the session\'s allowance of 3000 seconds, not %d.', $seconds)));

        $this->runBuilds(OutputFiles::of([]));
    }

    #[TestWith([true])]
    #[TestWith(['1500'])]
    #[TestWith([1500.0])]
    public function testAToolTimeLimitThatIsNotAWholeNumberIsRefusedAsGiven(mixed $given): void
    {
        $this->toolTimeLimit = $given;

        $this->expectExceptionMessageMatches('/tool time limit must be a whole number of seconds, not /');

        $this->runBuilds(OutputFiles::of([]));
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    public function testAToolTimeLimitBelowOneSecondIsRefused(int $seconds): void
    {
        $this->toolTimeLimit = $seconds;

        $this->expectExceptionMessageMatches('/must be at least 1 second .*, not '.$seconds.'\.$/');

        $this->runBuilds(OutputFiles::of([]));
    }

    #[TestWith([12, 2])]
    #[TestWith([12, 3])]
    #[TestWith([2, 3])]
    public function testABuildJobHandsItsDeveloperNoGateCountBecauseSeveralSlotsWouldRaiseTheOneGateItsLimitsAllow(int $processors, int $slots): void
    {
        $this->gatesAtOnce = new GatesAtOnce($processors, $slots);

        (void) $this->runBuilds(OutputFiles::of([]))->run($this->job());

        self::assertNotNull($this->ran);
        self::assertSame('', [...$this->ran->command][10]);
        self::assertSame(1, new GatesByDefault($processors, $this->ran->limits->cpus, $this->ran->limits->memoryBytes)->count);
    }

    public function testTheJobsTimeLimitLeavesRoomToBundleAfterTheAllowance(): void
    {
        (void) $this->runBuilds(OutputFiles::of([]))->run($this->job());

        self::assertNotNull($this->ran);
        self::assertGreaterThan((int) [...$this->ran->command][9], $this->ran->limits->seconds);
    }

    public function testTheBuildCloneThePromptAndTheDevelopersCheckAreTheJobsOnlyInputs(): void
    {
        (void) $this->runBuilds(OutputFiles::of([]))->run($this->job());

        self::assertNotNull($this->ran);
        self::assertSame([$this->folder.'/clone', RunBuildJob::CLONE], [$this->ran->inputs[0]->hostPath, $this->ran->inputs[0]->containerPath]);
        self::assertSame(RunBuildJob::PROMPT, $this->ran->inputs[1]->containerPath);
        self::assertSame([(string) realpath(self::PRECHECK), DeveloperPrompt::PRECHECK], [$this->ran->inputs[2]->hostPath, $this->ran->inputs[2]->containerPath]);
        self::assertCount(3, $this->ran->inputs);
    }

    public function testALoginGoesToTheJobsProxyAndTheScriptGetsTheGatewayAndItsPassOnly(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec): JobResult {
            $this->ran = $spec;

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([]));
        });

        (void) $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->jobHolding($this->login()));

        self::assertInstanceOf(JobSpec::class, $this->ran);
        self::assertSame([RunBuildJob::CLONE, RunBuildJob::PROMPT, DeveloperPrompt::PRECHECK], array_map(static fn (JobInput $input): string => $input->containerPath, $this->ran->inputs));
        $login = $this->ran->egress->login;
        self::assertInstanceOf(EgressLogin::class, $login);
        self::assertSame(['api.anthropic.com', 'PLANT-login'], [$login->host, $login->token()]);
        self::assertSame(['1500', 'http://egress-proxy:3129', $login->pass], array_slice([...$this->ran->command], 11));
        self::assertStringNotContainsString('PLANT-login', implode("\n", [...$this->ran->command]));
    }

    #[TestWith([JobCause::Exited, BuildVerdict::Built])]
    #[TestWith([JobCause::TimedOut, BuildVerdict::TimedOut])]
    public function testTheOutcomeCarriesTheLoginTheJobHeldWhateverItsVerdict(JobCause $end, BuildVerdict $verdict): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturn(new JobResult(new JobEnd($end, 0), OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n"])));
        $login = $this->login();

        $outcome = $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->jobHolding($login));

        self::assertSame([$verdict, $login], [$outcome->verdict, $outcome->login]);
    }

    public function testADevelopersCheckThatIsNoFileLeavesNoPromptFileAndNeverReachesTheRunner(): void
    {
        $this->precheck = $this->folder.'/missing.sh';
        $runner = $this->createMock(JobRunner::class);
        $runner->expects($this->never())->method('run');

        try {
            (void) $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());
            self::fail('a missing check script must stop the build');
        } catch (IOException $failure) {
            self::assertSame(sprintf('The Developer\'s check script "%s" is not a readable file.', $this->precheck), $failure->getMessage());
        }

        self::assertDirectoryDoesNotExist($this->folder.'/prompts');
    }

    public function testADevelopersCheckThatIsAFolderIsRefusedLikeAMissingOne(): void
    {
        $this->precheck = $this->folder.'/clone';

        $this->expectExceptionObject(new IOException(sprintf('The Developer\'s check script "%s" is not a readable file.', $this->folder.'/clone')));

        (void) $this->runBuilds(OutputFiles::of([]))->run($this->job());
    }

    public function testThePromptFileHoldsTheFencedTaskWhileTheJobRunsAndIsRemovedAfterwards(): void
    {
        (void) $this->runBuilds(OutputFiles::of([]))->run($this->job());

        self::assertNotNull($this->ran);
        self::assertStringContainsString(new Fence()->wrap(UntrustedSource::Task, 'PLANT-task')->rendered(), $this->promptSeen);
        self::assertFileDoesNotExist($this->ran->inputs[1]->hostPath);
    }

    public function testThePromptFileIsRemovedWhenTheJobFails(): void
    {
        $runner = self::createStub(JobRunner::class);
        $prompt = null;
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec) use (&$prompt): never {
            $prompt = $spec->inputs[1]->hostPath;

            throw new RuntimeException('engine gone');
        });

        try {
            (void) $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());
        } catch (RuntimeException) {
        }

        self::assertIsString($prompt);
        self::assertFileDoesNotExist($prompt);
    }

    public function testTheJobMayReachTheVendorsApiAndTheGatesRegistriesOnly(): void
    {
        (void) $this->runBuilds(OutputFiles::of([]))->run($this->job());

        self::assertNotNull($this->ran);
        self::assertSame(['api.anthropic.com', ...new PhpGate()->registryHosts()], [...$this->ran->egress->hosts]);
    }

    public function testTheJobIdNamesTheProjectAndBranchSoASecondBuildOfThemIsRefusedWhileOneRuns(): void
    {
        (void) $this->runBuilds(OutputFiles::of([]))->run($this->job());
        $first = $this->ran?->id->value;
        (void) $this->runBuilds(OutputFiles::of([]))->run(new BuildJob('demo', $this->folder.'/clone', 'task', new BuildBrief('again', new Decisions(), null), Tier::Light, 'img'));
        $second = $this->ran?->id->value;
        (void) $this->runBuilds(OutputFiles::of([]))->run(new BuildJob('demot', $this->folder.'/clone', 'ask', new BuildBrief('x', new Decisions(), null), Tier::Light, 'img'));

        self::assertSame($first, $second);
        self::assertNotSame($first, $this->ran?->id->value);
        self::assertStringStartsWith('build-', (string) $first);
    }

    public function testATierOnAnotherProviderIsRefusedBeforeAnyJobStarts(): void
    {
        $runner = $this->createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');

        $this->expectExceptionObject(new UnsupportedBuildProvider('demo', Tier::Standard, Provider::Anthropic));

        (void) $this->useCase($runner, new ResolvedModel(Provider::Anthropic, 'claude-sonnet-5-5'))->run($this->job());
    }

    public function testACodexJobReachesOnlyItsVendorWithTheSignInAndNamesItsCli(): void
    {
        $login = new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), 'PLANT-file', new CodexSignIn('dummy-account', 'PLANT-access'));

        (void) $this->runBuilds(OutputFiles::of([]), new ResolvedModel(Provider::Codex, 'gpt-6.3-astra'))->run($this->jobHolding($login));

        self::assertInstanceOf(JobSpec::class, $this->ran);
        $signedIn = $this->ran->egress->login;
        self::assertInstanceOf(EgressLogin::class, $signedIn);
        self::assertSame(['chatgpt.com', 'PLANT-access', 'dummy-account'], [$signedIn->host, $signedIn->token(), $signedIn->chatGptAccount]);
        self::assertNotContains('api.anthropic.com', [...$this->ran->egress->hosts]);
        self::assertSame('codex', array_last([...$this->ran->command]));
        self::assertStringNotContainsString('PLANT-', implode("\n", [...$this->ran->command]));
    }

    #[TestWith([Provider::Codex, Provider::ClaudeCode], 'a Codex login for a Claude Code tier')]
    #[TestWith([Provider::ClaudeCode, Provider::Codex], 'a Claude Code login for a Codex tier')]
    #[TestWith([Provider::Codex, Provider::Codex], 'a Codex login that names no account')]
    public function testALoginTheTiersCliCannotBeSignedInWithStartsNoJob(Provider $ofTheLogin, Provider $ofTheTier): void
    {
        $runner = $this->createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');

        $this->expectExceptionObject(BuildLoginNotProtected::for($ofTheTier));

        (void) $this->useCase($runner, new ResolvedModel($ofTheTier, 'model'))->run($this->jobHolding(new AccountLogin(new Account($ofTheLogin, Account::DEFAULT), 'PLANT-login')));
    }

    #[TestWith([' PLANT-access'], 'a space before it')]
    #[TestWith(["PLANT-access\n"], 'a newline after it')]
    public function testACodexTokenTheGatewayWouldSendInAnotherFormThanTheCheckedOneStartsNoJob(string $padded): void
    {
        $runner = $this->createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');

        $this->expectExceptionObject(BuildLoginNotProtected::for(Provider::Codex));

        (void) $this->useCase($runner, new ResolvedModel(Provider::Codex, 'gpt-6.3-astra'))->run($this->jobHolding(new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), 'PLANT-file', new CodexSignIn('dummy-account', $padded))));
    }

    #[TestWith(['dummy-account', "PLANT\x07access"], 'a control character inside the access token')]
    #[TestWith(["dummy\naccount", 'PLANT-access'], 'a newline in the account id')]
    public function testACodexSignInThatIsNotPrintableTextOnOneLineStartsNoJob(string $accountId, string $accessToken): void
    {
        $runner = $this->createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');

        $this->expectExceptionObject(BuildLoginNotProtected::for(Provider::Codex));

        (void) $this->useCase($runner, new ResolvedModel(Provider::Codex, 'gpt-6.3-astra'))->run($this->jobHolding(new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), 'PLANT-file', new CodexSignIn($accountId, $accessToken))));
    }

    public function testACloneThatIsNoFolderIsRefused(): void
    {
        $this->expectExceptionObject(BuildCloneIsNoFolder::at($this->folder.'/missing'));

        (void) $this->runBuilds(OutputFiles::of([]))->run(new BuildJob('demo', $this->folder.'/missing', 'task', new BuildBrief('x', new Decisions(), null), Tier::Standard, 'img'));
    }

    public function testAJobWithoutABundleMadeNoCommits(): void
    {
        $outcome = $this->runBuilds(OutputFiles::of(['pull-request.md' => "feat: x\n"]))->run($this->job());

        self::assertSame(BuildVerdict::NoCommits, $outcome->verdict);
        self::assertNull($outcome->bundle);
    }

    public function testAJobThatLeavesAValidQuestionEndsAsAskedCarryingTheQuestion(): void
    {
        $question = '{"question":"Which store?","choices":["SQLite","Postgres"],"recommendation":"SQLite"}';

        $outcome = $this->runBuilds(OutputFiles::of(['question.json' => $question, 'handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n"]))->run($this->job());

        self::assertSame(BuildVerdict::Asked, $outcome->verdict);
        self::assertSame(['Which store?', ['SQLite', 'Postgres'], 'SQLite'], [$outcome->question?->question, $outcome->question?->choices, $outcome->question?->recommendation]);
        self::assertNull($outcome->bundle);
        self::assertFalse($outcome->built());
    }

    public function testAJobThatLeavesARefusedQuestionEndsAsRefusedWithTheReasonInItsLog(): void
    {
        $question = '{"question":"Which store?","choices":["SQLite"],"recommendation":"Postgres"}';

        $outcome = $this->runBuilds(OutputFiles::of(['question.json' => $question, 'build.log' => "log\n"]))->run($this->job());

        self::assertSame(BuildVerdict::QuestionRefused, $outcome->verdict);
        self::assertNull($outcome->question);
        self::assertSame("log\nquestion refused: the recommendation is not one of the choices\n", $outcome->log);
    }

    public function testABuiltJobThatLeavesAValidRemainderCarriesItAndStaysBuilt(): void
    {
        $remainder = '{"title":"Add the export","body":"Build the export screen."}';

        $outcome = $this->runBuilds(OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n", 'remainder.json' => $remainder]))->run($this->job());

        self::assertTrue($outcome->built());
        self::assertSame(['Add the export', 'Build the export screen.'], [$outcome->remainder?->title, $outcome->remainder?->body]);
    }

    public function testABuiltJobWithoutARemainderCarriesNone(): void
    {
        $outcome = $this->runBuilds(OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n"]))->run($this->job());

        self::assertTrue($outcome->built());
        self::assertNull($outcome->remainder);
    }

    public function testAJobThatLeavesARefusedRemainderEndsAsRefusedWithTheReasonInItsLogAndHandsBackNoBundle(): void
    {
        $outcome = $this->runBuilds(OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n", 'remainder.json' => '{"title":"","body":"b"}', 'build.log' => "log\n"]))->run($this->job());

        self::assertSame(BuildVerdict::RemainderRefused, $outcome->verdict);
        self::assertFalse($outcome->built());
        self::assertNull($outcome->bundle);
        self::assertSame("log\nremainder refused: the remainder's title is not a non-empty text\n", $outcome->log);
    }

    public function testAJobWhoseScriptCouldNotCollectTheRemainderIsNotBuiltWhateverItsOutputHolds(): void
    {
        $output = OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n", 'build.log' => "REMAINDER.json is not handed back: it could not be copied\n"]);

        $outcome = $this->runBuilds($output, end: new JobEnd(JobCause::Exited, RunBuildJob::REMAINDER_NOT_COLLECTED))->run($this->job());

        self::assertSame([BuildVerdict::RemainderNotCollected, null, null], [$outcome->verdict, $outcome->bundle, $outcome->pullRequestText]);
        self::assertSame('the build job could not collect the work the build left out for size', $outcome->failure());
        self::assertSame("REMAINDER.json is not handed back: it could not be copied\n", $outcome->log);
    }

    public function testAJobWithoutAPassForItsGatewayEndsWithAVerdictThatNamesThePassWhateverItsOutputHolds(): void
    {
        $output = OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n", 'build.log' => "the login gateway has no pass\n"]);

        $outcome = $this->runBuilds($output, end: new JobEnd(JobCause::Exited, RunBuildJob::NO_GATEWAY_PASS))->run($this->jobHolding($this->login()));

        self::assertSame([BuildVerdict::NoGatewayPass, null, null], [$outcome->verdict, $outcome->bundle, $outcome->pullRequestText]);
        self::assertSame('the build job had no pass for its login gateway', $outcome->failure());
        self::assertSame("the login gateway has no pass\n", $outcome->log);
    }

    public function testTheRunnerIsGivenTheLoginToRedactFromWhatItRecords(): void
    {
        (void) $this->runBuilds(OutputFiles::of([]))->run($this->jobHolding($this->login()));

        self::assertSame('http://outside.example/[redacted]', $this->ran?->heldLogin?->redactedIn('http://outside.example/PLANT-login'));
    }

    public function testAJobWithoutALoginGivesTheRunnerNoneToRedact(): void
    {
        (void) $this->runBuilds(OutputFiles::of([]))->run($this->job());

        self::assertNotNull($this->ran);
        self::assertNull($this->ran->heldLogin);
    }

    public function testAJobWithoutThePullRequestTextIsNotBuilt(): void
    {
        $outcome = $this->runBuilds(OutputFiles::of(['handback.bundle' => 'BUNDLE']))->run($this->job());

        self::assertSame(BuildVerdict::NoPullRequestText, $outcome->verdict);
        self::assertFalse($outcome->built());
    }

    public function testAJobTheEngineStoppedIsNotBuiltWhateverItsOutputSays(): void
    {
        $output = OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n", 'build.log' => "cut\n"]);

        $killed = $this->runBuilds($output, end: new JobEnd(JobCause::MemoryKilled, 137))->run($this->job());
        $timedOut = $this->runBuilds($output, end: new JobEnd(JobCause::TimedOut, 137))->run($this->job());

        self::assertSame([BuildVerdict::MemoryKilled, null, "cut\n"], [$killed->verdict, $killed->bundle, $killed->log]);
        self::assertSame(BuildVerdict::TimedOut, $timedOut->verdict);
    }

    public function testAJobWhoseScriptCouldNotClearTheOutputIsNoResultWhateverItsOutputSays(): void
    {
        $output = OutputFiles::of(['handback.bundle' => 'PLANTED', 'pull-request.md' => "planted\n", 'build.log' => "log\n"]);

        $outcome = $this->runBuilds($output, end: new JobEnd(JobCause::Exited, RunBuildJob::OUTPUT_NOT_CLEARED))->run($this->job());

        self::assertSame([BuildVerdict::NoResult, null, null], [$outcome->verdict, $outcome->bundle, $outcome->pullRequestText]);
    }

    public function testAJobWhoseScriptCouldNotClearTheOutputEndsItsLogWithTheOrchestratorsOwnReason(): void
    {
        $output = OutputFiles::of(['build.log' => 'builder text']);

        $outcome = $this->runBuilds($output, end: new JobEnd(JobCause::Exited, RunBuildJob::OUTPUT_NOT_CLEARED))->run($this->job());

        self::assertSame("builder text\nno result: the build script could not clear the job's output\n", $outcome->log);
    }

    public function testAJobWhoseScriptCouldNotClearTheOutputAndLeftNoLogStillSaysWhy(): void
    {
        $outcome = $this->runBuilds(OutputFiles::of([]), end: new JobEnd(JobCause::Exited, RunBuildJob::OUTPUT_NOT_CLEARED))->run($this->job());

        self::assertSame("no result: the build script could not clear the job's output\n", $outcome->log);
    }

    public function testAJobThatExitedWithAnotherFailingCodeIsStillReadFromItsOutput(): void
    {
        $output = OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n"]);

        $outcome = $this->runBuilds($output, end: new JobEnd(JobCause::Exited, 1))->run($this->job());

        self::assertSame(BuildVerdict::Built, $outcome->verdict);
    }

    public function testAnOutputTheRunnerRefusesIsNoResult(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(JobOutputRefused::tooLarge('handback.bundle', 16));

        $outcome = $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());

        self::assertSame(BuildVerdict::NoResult, $outcome->verdict);
    }

    #[TestWith([BuildStopCause::NoProgress])]
    #[TestWith([BuildStopCause::RepeatedCommand])]
    #[TestWith([BuildStopCause::RepeatedError])]
    #[TestWith([BuildStopCause::AlternatingActions])]
    #[TestWith([BuildStopCause::RunawayCeiling])]
    #[TestWith([BuildStopCause::PerTaskTotal])]
    public function testAJobStoppedWhileItRanHandsBackItsBundleAndTextCarryingTheCause(BuildStopCause $cause): void
    {
        $this->stopWhileRunning = $cause;

        $outcome = $this->runBuilds(OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n"]))->run($this->job());

        self::assertSame([BuildVerdict::Built, 'BUNDLE', "feat: x\n", $cause], [$outcome->verdict, $outcome->bundle, $outcome->pullRequestText, $outcome->stopCause]);
    }

    public function testABuildOverItsAllowanceThatMakesNoProgressPastTheIdleLimitIsStoppedKeepingItsCommitsAndCarryingTheCause(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);

        [$outcome, $looks] = $this->whenTheWatchLooks([[300, $this->usageOf(42)], [299, $this->usageOf(42)], [1, $this->usageOf(42)]]);

        self::assertSame([false, false, true], $looks);
        self::assertSame([BuildVerdict::Built, 'BUNDLE', BuildStopCause::NoProgress], [$outcome->verdict, $outcome->bundle, $outcome->stopCause]);
    }

    public function testABuildWhoseCheckRunsPastTheIdleLimitIsNotStopped(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $checking = [...$this->usageOf(42), RunBuildJob::PROGRESS => "\nrunning\n"];

        [$outcome, $looks] = $this->whenTheWatchLooks([[300, $checking], [300, $checking], [300, $checking], [300, $this->usageOf(42)]]);

        self::assertSame([false, false, false, false], $looks);
        self::assertNull($outcome->stopCause);
    }

    public function testALongTestRunAfterAStuckPatternIsNotStoppedAndTheSamePatternAfterItsEndStopsTheBuild(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $actions = str_repeat('call '.str_repeat('a', 40)."\nresult ".str_repeat('b', 40)."\n", 4);
        $testing = [...$this->usageOf(42), RunBuildJob::PROGRESS => "\nrunning\n".$actions];
        $ended = [...$this->usageOf(42), RunBuildJob::PROGRESS => "\nidle\n".$actions];

        [$outcome, $looks] = $this->whenTheWatchLooks([[30, $testing], [300, $testing], [300, $testing], [30, $ended]]);

        self::assertSame([false, false, false, true], $looks);
        self::assertSame(BuildStopCause::RepeatedCommand, $outcome->stopCause);
    }

    public function testABuildIdleAgainForTheIdleLimitAfterItsCheckEndedIsStopped(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $checking = [...$this->usageOf(42), RunBuildJob::PROGRESS => "\nrunning\n"];

        [$outcome, $looks] = $this->whenTheWatchLooks([[600, $checking], [300, $this->usageOf(42)], [599, $this->usageOf(42)], [1, $this->usageOf(42)]]);

        self::assertSame([false, false, false, true], $looks);
        self::assertSame(BuildStopCause::NoProgress, $outcome->stopCause);
    }

    public function testABuildUnderItsAllowanceIsNeverStoppedForLackOfProgress(): void
    {
        $this->limits = new BuildLimits(43, 600, 1000, 10000, 9000);

        [$outcome, $looks] = $this->whenTheWatchLooks([[600, $this->usageOf(42)], [600, $this->usageOf(42)]]);

        self::assertSame([false, false], $looks);
        self::assertNull($outcome->stopCause);
    }

    public function testABuildWithoutAReadableUsageLogCountsAsUnderItsAllowance(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);

        [$outcome, $looks] = $this->whenTheWatchLooks([[600, [RunBuildJob::USAGE => "not a record\n"]], [600, []]]);

        self::assertSame([false, false], $looks);
        self::assertNull($outcome->stopCause);
    }

    public function testABuildWhoseCommitsKeepChangingIsStoppedAtTheRunawayCeilingOnTheClockKeepingItsCommits(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);

        [$outcome, $looks] = $this->whenTheWatchLooks([[1000, $this->committed('a', $this->usageOf(42))], [2299, $this->committed('b', $this->usageOf(42))], [1, $this->committed('c', $this->usageOf(42))]]);

        self::assertSame([false, false, true], $looks);
        self::assertSame([BuildVerdict::Built, 'BUNDLE', BuildStopCause::RunawayCeiling], [$outcome->verdict, $outcome->bundle, $outcome->stopCause]);
    }

    public function testARejectedLoginThatCanNeitherBeTakenOutNorLoggedKeepsTheBuildsStopCauseAndUsage(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('coolDownRejected')->willThrowException(new RuntimeException('no space left on device'));
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('error')->willThrowException(new RuntimeException('no space left on device'));
        $this->rejectedLogin = new RejectedBuildLogin($cooldowns, $logger);
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec, ?JobWatcher $watcher): JobResult {
            self::assertInstanceOf(JobWatcher::class, $watcher);
            $this->clock->sleep(3300);
            self::assertTrue($this->asks($watcher, $this->usageOf(42)));
            $watcher->signalled();

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([...$this->usageOf(42), 'build.log' => self::SESSION_STOPPED]), loginRejected: true);
        });
        $this->expectErrorLog();

        $outcome = $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->jobHolding($this->login()));

        self::assertSame([BuildVerdict::NoCommits, BuildStopCause::RunawayCeiling, 42], [$outcome->verdict, $outcome->stopCause, $outcome->observation?->untrusted->usage->usage?->total()]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testABuildWhoseUsageLogIsForgedLowOrRemovedIsStillStoppedAtTheRunawayCeilingOnTheClock(bool $removed): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $usage = $removed ? [] : $this->usageOf(0);

        [$outcome, $looks] = $this->whenTheWatchLooks([[3299, $this->committed('a', $usage)], [1, $this->committed('a', $usage)]]);

        self::assertSame([false, true], $looks);
        self::assertSame([BuildVerdict::Built, 'BUNDLE', BuildStopCause::RunawayCeiling], [$outcome->verdict, $outcome->bundle, $outcome->stopCause]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testABuildWhoseEarlierJobsTimePlusItsOwnReachTheTaskTotalIsStoppedForThePerTaskTotalWhateverItsUsageLogSays(bool $removed): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $this->earlier = new TaskSoFar(7000, 0);
        $usage = $removed ? [] : $this->usageOf(0);

        [$outcome, $looks] = $this->whenTheWatchLooks([[1000, $this->committed('a', $usage)], [999, $this->committed('b', $usage)], [1, $this->committed('c', $usage)]]);

        self::assertSame([false, false, true], $looks);
        self::assertSame([BuildVerdict::Built, 'BUNDLE', BuildStopCause::PerTaskTotal], [$outcome->verdict, $outcome->bundle, $outcome->stopCause]);
    }

    public function testATokenCountThatReachesTheTasksTokenTotalLessTheEarlierJobsBringsThePerTaskStopForward(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $this->earlier = new TaskSoFar(0, 9958);

        [$outcome, $looks] = $this->whenTheWatchLooks([[1, $this->committed('a', $this->usageOf(41))], [1, $this->committed('b', $this->usageOf(42))]]);

        self::assertSame([false, true], $looks);
        self::assertSame(BuildStopCause::PerTaskTotal, $outcome->stopCause);
    }

    public function testABuildWhoseRunningOutputIsRefusedAtEveryLookIsStillStoppedAtTheRunawayCeilingOnTheClock(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);

        [$outcome, $looks] = $this->whenTheWatchLooks([[1000, null], [2299, null], [1, null]]);

        self::assertSame([false, false, true], $looks);
        self::assertSame([BuildVerdict::Built, 'BUNDLE', BuildStopCause::RunawayCeiling], [$outcome->verdict, $outcome->bundle, $outcome->stopCause]);
    }

    public function testABuildWhoseRunningOutputIsRefusedAtEveryLookIsStillStoppedAtThePerTaskTotalOnTheClock(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $this->earlier = new TaskSoFar(7000, 0);

        [$outcome, $looks] = $this->whenTheWatchLooks([[1999, null], [1, null]]);

        self::assertSame([false, true], $looks);
        self::assertSame(BuildStopCause::PerTaskTotal, $outcome->stopCause);
    }

    public function testARefusedLookIsNeverProgressSoTheIdleStopCountsFromTheLastReadableLook(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);

        [$outcome, $looks] = $this->whenTheWatchLooks([[300, $this->committed('a', $this->usageOf(42))], [599, null], [1, $this->committed('a', $this->usageOf(42))]]);

        self::assertSame([false, false, true], $looks);
        self::assertSame(BuildStopCause::NoProgress, $outcome->stopCause);
    }

    public function testARefusedLookLeavesNoCauseWhenTheJobsLogHoldsNoStopLine(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);

        [$outcome, $looks] = $this->whenTheWatchLooks([[3300, null]], log: "claude exited with 0\n");

        self::assertSame([true], $looks);
        self::assertNull($outcome->stopCause);
    }

    public function testATokenCountThatReachesTheRunawayCeilingBringsItsStopForward(): void
    {
        $this->limits = new BuildLimits(10, 600, 20, 10000, 9000);

        [$outcome, $looks] = $this->whenTheWatchLooks([[1, $this->committed('a', $this->usageOf(19))], [1, $this->committed('b', $this->usageOf(20))]]);

        self::assertSame([false, true], $looks);
        self::assertSame(BuildStopCause::RunawayCeiling, $outcome->stopCause);
    }

    public function testABuildPastItsTokenAllowanceThatKeepsMakingProgressUnderEveryLimitIsNotStopped(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $this->earlier = new TaskSoFar(5000, 100);

        [$outcome, $looks] = $this->whenTheWatchLooks([[599, $this->committed('a', $this->usageOf(42))], [599, $this->committed('b', $this->usageOf(500))], [599, $this->committed('c', $this->usageOf(800))], [599, $this->committed('d', $this->usageOf(999))], [599, $this->committed('e', $this->usageOf(999))]]);

        self::assertSame([false, false, false, false, false], $looks);
        self::assertNull($outcome->stopCause);
    }

    public function testASessionTheScriptsOwnAllowanceCutEndedFirstRecordsNoWatchCause(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);

        [$outcome, $looks] = $this->whenTheWatchLooks([[3000, $this->committed('a', $this->usageOf(42))]], log: "claude cut after 3000 seconds, its commits are kept\n");

        self::assertSame([false], $looks);
        self::assertSame([BuildVerdict::Built, 'BUNDLE', null], [$outcome->verdict, $outcome->bundle, $outcome->stopCause]);
    }

    public function testABuildPastItsCeilingAndItsTaskTotalIsRecordedWithThePerTaskTotalWhichTheRuleChecksFirst(): void
    {
        $this->limits = new BuildLimits(10, 600, 20, 30, 3000);

        [$outcome, $looks] = $this->whenTheWatchLooks([[1, $this->usageOf(42)]]);

        self::assertSame([true], $looks);
        self::assertSame(BuildStopCause::PerTaskTotal, $outcome->stopCause);
    }

    public function testABuildOverItsAllowanceWhoseCommitsKeepChangingContentIsNotStopped(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $commit = fn (string $digit): array => [...$this->usageOf(42), RunBuildJob::PROGRESS => str_repeat($digit, 40)."\nidle\n"];

        [$outcome, $looks] = $this->whenTheWatchLooks([[500, $commit('a')], [500, $commit('b')], [500, $commit('c')], [599, $commit('c')]]);

        self::assertSame([false, false, false, false], $looks);
        self::assertNull($outcome->stopCause);
    }

    public function testABuildIdleForTheIdleLimitAfterItsLastContentChangeIsStopped(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $committed = [...$this->usageOf(42), RunBuildJob::PROGRESS => str_repeat('a', 64)."\nidle\n"];

        [$outcome, $looks] = $this->whenTheWatchLooks([[500, $committed], [599, $committed], [1, $committed]]);

        self::assertSame([false, false, true], $looks);
        self::assertSame(BuildStopCause::NoProgress, $outcome->stopCause);
    }

    public function testAProgressReportNotInItsExactFormShowsNeitherContentNorACommandRunning(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $broken = [...$this->usageOf(42), RunBuildJob::PROGRESS => "running\n"];

        [$outcome, $looks] = $this->whenTheWatchLooks([[300, $broken], [300, [...$this->usageOf(42), RunBuildJob::PROGRESS => str_repeat('A', 40)."\nrunning\n"]]]);

        self::assertSame([false, true], $looks);
        self::assertSame(BuildStopCause::NoProgress, $outcome->stopCause);
    }

    public function testAStopTheEngineDidNotTakeBecauseTheJobHadEndedLeavesNoCause(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);

        [$outcome, $looks] = $this->whenTheWatchLooks(
            [[600, $this->usageOf(42)]],
            signalTaken: false,
            log: "claude exited with 137\n".self::SESSION_STOPPED,
        );

        self::assertSame([true], $looks);
        self::assertNull($outcome->stopCause);
    }

    public function testAStopSignalTheEngineTookAfterTheScriptHadTakenItsSessionStoppedResultLeavesNoCause(): void
    {
        // The job's log is what build.sh writes when the signal reaches its trap during the hand-back: the session had exited by itself, so no stop line follows.
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);

        [$outcome, $looks] = $this->whenTheWatchLooks([[600, $this->usageOf(42)]], log: "claude exited with 0\n");

        self::assertSame([true], $looks);
        self::assertSame([BuildVerdict::Built, null], [$outcome->verdict, $outcome->stopCause]);
    }

    public function testAMissingProgressReportAfterAReportOfContentIsNothingNewAndTheIdleStopStillComes(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $committed = [...$this->usageOf(42), RunBuildJob::PROGRESS => str_repeat('a', 40)."\nidle\n"];

        [$outcome, $looks] = $this->whenTheWatchLooks([[300, $committed], [599, $this->usageOf(42)], [1, $this->usageOf(42)]]);

        self::assertSame([false, false, true], $looks);
        self::assertSame(BuildStopCause::NoProgress, $outcome->stopCause);
    }

    public function testAJobWithoutAStopCarriesNoCause(): void
    {
        $outcome = $this->runBuilds(OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n"]))->run($this->job());

        self::assertNull($outcome->stopCause);
    }

    public function testAStopCauseIsReadOnceSoTheBranchsNextBuildCarriesNone(): void
    {
        $this->stopWhileRunning = BuildStopCause::NoProgress;
        $builds = $this->runBuilds(OutputFiles::of([]));
        (void) $builds->run($this->job());
        $this->stopWhileRunning = null;

        self::assertNull($builds->run($this->job())->stopCause);
    }

    public function testAStopCauseOfAJobThatFailedIsForgottenWithIt(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec): never {
            $this->stops->record($this->job(), BuildStopCause::RunawayCeiling);

            throw new RuntimeException('engine gone');
        });

        try {
            (void) $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());
            self::fail('the failure was not passed on');
        } catch (RuntimeException) {
        }

        self::assertNull($this->stops->causeFor($this->job()));
    }

    #[TestWith(['ledger'])]
    #[TestWith(['engine'])]
    public function testAJobEndFailureCarriesTheStopCauseTheOriginalFailureAndItsMessage(string $kind): void
    {
        $original = $this->jobEndFailure($kind);

        try {
            (void) $this->useCase($this->runnerThatStopsAndFails(BuildStopCause::PerTaskTotal, $original), new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());
            self::fail('the job-end failure was not passed on');
        } catch (BuildJobEndFailed $failure) {
            self::assertSame([BuildStopCause::PerTaskTotal, $original->getMessage(), $original], [$failure->stopCause, $failure->getMessage(), $failure->getPrevious()]);
        }

        self::assertSame([], glob($this->folder.'/prompts/*'));
    }

    public function testAJobEndFailureWithoutAStopCarriesNoCause(): void
    {
        try {
            (void) $this->useCase($this->runnerThatStopsAndFails(null, $this->jobEndFailure('ledger')), new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());
            self::fail('the job-end failure was not passed on');
        } catch (BuildJobEndFailed $failure) {
            self::assertNull($failure->stopCause);
        }
    }

    #[TestWith(['ledger'])]
    #[TestWith(['engine'])]
    public function testTheBranchsNextBuildAfterAStoppedJobEndFailureCarriesNoStopCause(string $kind): void
    {
        try {
            (void) $this->useCase($this->runnerThatStopsAndFails(BuildStopCause::NoProgress, $this->jobEndFailure($kind)), new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());
            self::fail('the job-end failure was not passed on');
        } catch (BuildJobEndFailed) {
        }

        self::assertNull($this->runBuilds(OutputFiles::of([]))->run($this->job())->stopCause);
    }

    public function testARefusedJobLeavesTheCauseOfTheBuildThatHoldsTheBranch(): void
    {
        $this->stops->record($this->job(), BuildStopCause::RunawayCeiling);
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec): never {
            throw JobRefused::alreadyRunning($spec->id);
        });

        try {
            (void) $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());
            self::fail('the refusal was not passed on');
        } catch (JobRefused) {
        }

        self::assertSame(BuildStopCause::RunawayCeiling, $this->stops->causeFor($this->job()));
    }

    public function testAJobThatNeverReachedTheRunnerLeavesTheCauseOfTheBuildThatHoldsTheBranchAndNoPromptFile(): void
    {
        $this->stops->record($this->job(), BuildStopCause::RunawayCeiling);
        $runner = self::createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');
        $this->script = $this->folder.'/absent-build-script.sh';

        try {
            (void) $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());
            self::fail('the build script read did not fail');
        } catch (IOException) {
        }

        self::assertSame(BuildStopCause::RunawayCeiling, $this->stops->causeFor($this->job()));
        self::assertSame([], glob($this->folder.'/prompts/*'));
    }

    public function testAPromptInputTheJobRefusesLeavesNoPromptFileAndKeepsTheRecordedStopCause(): void
    {
        $this->stops->record($this->job(), BuildStopCause::RunawayCeiling);
        $runner = self::createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');
        chdir($this->folder);
        $this->promptFolder = 'relative-prompts';

        try {
            (void) $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());
            self::fail('the relative prompt input was accepted');
        } catch (JobRefused) {
        }

        self::assertSame([], glob($this->folder.'/relative-prompts/*'));
        self::assertSame(BuildStopCause::RunawayCeiling, $this->stops->causeFor($this->job()));
    }

    public function testAGateThatFailsBeforeTheRunnerIsCalledLeavesTheRecordedCauseAndNoPromptFile(): void
    {
        $this->stops->record($this->job(), BuildStopCause::RunawayCeiling);
        $runner = self::createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');
        $this->gate = self::createStub(Gate::class);
        $this->gate->method('registryHosts')->willThrowException(new RuntimeException('registry list unavailable'));

        try {
            (void) $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());
            self::fail('the gate failure was not passed on');
        } catch (RuntimeException) {
        }

        self::assertSame([], glob($this->folder.'/prompts/*'));
        self::assertSame(BuildStopCause::RunawayCeiling, $this->stops->causeFor($this->job()));
    }

    public function testAPromptThatCannotBeWrittenLeavesNoPromptFileAndKeepsTheRecordedStopCause(): void
    {
        $this->stops->record($this->job(), BuildStopCause::RunawayCeiling);
        $runner = self::createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');
        $filesystem = new class extends Filesystem {
            /**
             * @param string|resource $content
             */
            public function appendToFile(string $filename, $content, bool $lock = false): void
            {
                throw new IOException('prompt write failed');
            }
        };

        try {
            (void) $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), $filesystem)->run($this->job());
            self::fail('the write failure was not passed on');
        } catch (IOException) {
        }

        self::assertSame([], glob($this->folder.'/prompts/*'));
        self::assertSame(BuildStopCause::RunawayCeiling, $this->stops->causeFor($this->job()));
    }

    public function testAStopCauseIsForgottenEvenWhenRemovingThePromptFails(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec): never {
            $this->stops->record($this->job(), BuildStopCause::NoProgress);

            throw new RuntimeException('engine gone');
        });
        $filesystem = new class extends Filesystem {
            /**
             * @param string|iterable<mixed> $files
             */
            public function remove(string|iterable $files): void
            {
                throw new IOException('prompt cleanup failed');
            }
        };

        try {
            (void) $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), $filesystem)->run($this->job());
            self::fail('the cleanup failure was not passed on');
        } catch (IOException) {
        }

        self::assertNull($this->stops->causeFor($this->job()));
    }

    public function testADockerFailureBeforeTheRunnerIsCalledLeavesTheCauseOfTheBuildThatHoldsTheBranch(): void
    {
        $this->stops->record($this->job(), BuildStopCause::NoProgress);
        $original = DockerEngineFailed::notStoppedAfterKill('intakt-job-demo', 10);
        $this->gate = self::createStub(Gate::class);
        $this->gate->method('registryHosts')->willThrowException($original);

        try {
            (void) $this->useCase(self::createStub(JobRunner::class), new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());
            self::fail('the setup failure was not passed on');
        } catch (DockerEngineFailed $failure) {
            self::assertSame($original, $failure);
        }

        self::assertSame(BuildStopCause::NoProgress, $this->stops->causeFor($this->job()));
    }

    public function testAFailedPromptRemovalDoesNotHideAJobEndFailureAndItsStopCause(): void
    {
        $original = JobEventNotRecorded::for('job_ended', 'the database is locked');
        $filesystem = new class extends Filesystem {
            /**
             * @param string|iterable<mixed> $files
             */
            public function remove(string|iterable $files): void
            {
                throw new IOException('prompt cleanup failed');
            }
        };

        try {
            (void) $this->useCase($this->runnerThatStopsAndFails(BuildStopCause::NoProgress, $original), new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), $filesystem)->run($this->job());
            self::fail('the job end failure was not passed on');
        } catch (BuildJobEndFailed $failure) {
            self::assertSame([BuildStopCause::NoProgress, $original], [$failure->stopCause, $failure->getPrevious()]);
        }
    }

    public function testAStopCauseOfAnotherBranchIsNotCarried(): void
    {
        $this->stops->record(new BuildJob('demo', $this->folder.'/clone', 'other', new BuildBrief('x', new Decisions(), null), Tier::Standard, 'img'), BuildStopCause::PerTaskTotal);

        $outcome = $this->runBuilds(OutputFiles::of([]))->run($this->job());

        self::assertNull($outcome->stopCause);
    }

    public function testABuildLogFolderTheRunnerRefusesIsNoResultWithTheOrchestratorsFixedReasonAsItsLog(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(JobOutputRefused::notAPlainFile('build.log'));

        $outcome = $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());

        self::assertSame([BuildVerdict::NoResult, "no result: the runner refused the job's output: it could not be listed, or an entry in it is not a plain file or could not be read, or it passed the limit on entries or bytes\n"], [$outcome->verdict, $outcome->log]);
    }

    public function testAnOutputTheRunnerCouldNotListIsNoResultWithAReasonThatClaimsNoEntryWasSeen(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(JobOutputRefused::unlisted());

        $outcome = $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());

        self::assertSame([BuildVerdict::NoResult, "no result: the runner refused the job's output: it could not be listed, or an entry in it is not a plain file or could not be read, or it passed the limit on entries or bytes\n"], [$outcome->verdict, $outcome->log]);
    }

    #[TestWith(["\n"])]
    #[TestWith(["\r"])]
    #[TestWith(["\u{0085}"])]
    #[TestWith(["\u{2028}"])]
    #[TestWith(["\u{2029}"])]
    public function testARefusedOutputNameWithALineBreakNeverReachesTheLog(string $lineBreak): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(JobOutputRefused::notAPlainFile('invalid'.$lineBreak.'FORGED_LOG_LINE'));

        $outcome = $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());

        self::assertSame(["no result: the runner refused the job's output: it could not be listed, or an entry in it is not a plain file or could not be read, or it passed the limit on entries or bytes\n", 1], [$outcome->log, preg_match_all('/\R/u', $outcome->log)]);
    }

    public function testAJobWhoseScriptCouldNotClearTheOutputAddsNoSecondLineEndToALogThatEndsInOne(): void
    {
        $output = OutputFiles::of(['build.log' => "builder text\n"]);

        $outcome = $this->runBuilds($output, end: new JobEnd(JobCause::Exited, RunBuildJob::OUTPUT_NOT_CLEARED))->run($this->job());

        self::assertSame("builder text\nno result: the build script could not clear the job's output\n", $outcome->log);
    }

    protected function setUp(): void
    {
        $this->gatesAtOnce = new GatesAtOnce(12, 1);
        $this->stops = new RecordedBuildStops();
        $this->clock = new MockClock('2026-11-28 10:00:00 UTC');
        $this->limits = new BuildLimits(1, 1, 1, 1, 3000);
        $this->earlier = new TaskSoFar(0, 0);
        $this->folder = sys_get_temp_dir().'/intakt-build-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder.'/clone');
        $this->workingDirectory = (string) getcwd();
    }

    protected function tearDown(): void
    {
        chdir($this->workingDirectory);
        new Filesystem()->remove($this->folder);
    }

    private function runBuilds(JobOutput $output, ?ResolvedModel $model = null, JobEnd $end = new JobEnd(JobCause::Exited, 0)): RunBuildJob
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($output, $end): JobResult {
            $this->ran = $spec;
            // Recorded while the job runs, because that is when the watch of a running build records its stop.
            if ($this->stopWhileRunning instanceof BuildStopCause) {
                $this->stops->record($this->job(), $this->stopWhileRunning);
            }
            $this->promptSeen = (string) file_get_contents($spec->inputs[1]->hostPath);

            return new JobResult($end, $output);
        });

        return $this->useCase($runner, $model ?? new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'));
    }

    /**
     * @return array<string, string>
     */
    private function usageOf(int $outputTokens): array
    {
        return [RunBuildJob::USAGE => sprintf('{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":0,"output_tokens":%d,"cache_read_input_tokens":0,"cache_creation_input_tokens":0}}}'."\n", $outputTokens)];
    }

    // A report of a commit whose content is named by $digit, so a new digit is progress and the same one is none.
    /**
     * @param array<string, string> $usage
     *
     * @return array<string, string>
     */
    private function committed(string $digit, array $usage): array
    {
        return [...$usage, RunBuildJob::PROGRESS => str_repeat($digit, 40)."\nidle\n"];
    }

    // Each look comes after the clock moved on by its seconds, so the order of time and output is forced; a look without files is one whose output the runner refused; a look that asks to wind down is signalled as the runner does once the engine took the signal, and the job then ends with its commits bundled and, as build.sh logs a session its trap ended, the stop line, unless $log says what the job logged instead.
    /**
     * @param list<array{int, array<string, string>|null}> $looks
     *
     * @return array{BuildJobOutcome, list<bool>}
     */
    private function whenTheWatchLooks(array $looks, bool $signalTaken = true, ?string $log = null): array
    {
        $answers = [];
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec, ?JobWatcher $watcher) use ($looks, $signalTaken, $log, &$answers): JobResult {
            self::assertInstanceOf(JobWatcher::class, $watcher);
            $stopped = false;
            foreach ($looks as [$seconds, $files]) {
                $this->clock->sleep($seconds);
                $answers[] = $windDown = $this->asks($watcher, $files);
                if ($windDown && $signalTaken) {
                    $watcher->signalled();
                    $stopped = true;
                }
            }
            $log ??= "claude exited with 137\n".($stopped ? self::SESSION_STOPPED : '');

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of(['handback.bundle' => 'BUNDLE', 'pull-request.md' => "feat: x\n", 'build.log' => $log]));
        });

        $outcome = $this->useCase($runner, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->run($this->job());

        return [$outcome, $answers];
    }

    /**
     * @param array<string, string>|null $files
     */
    private function asks(JobWatcher $watcher, ?array $files): bool
    {
        return null === $files ? $watcher->shouldWindDownSeeingNothing() : $watcher->shouldWindDown(OutputFiles::of($files));
    }

    private function jobEndFailure(string $kind): DockerEngineFailed|JobEventNotRecorded
    {
        return 'ledger' === $kind ? JobEventNotRecorded::for('job_ended', 'the database is locked') : DockerEngineFailed::notStoppedAfterKill('intakt-job-demo', 10);
    }

    private function runnerThatStopsAndFails(?BuildStopCause $cause, DockerEngineFailed|JobEventNotRecorded $failure): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($cause, $failure): never {
            if ($cause instanceof BuildStopCause) {
                $this->stops->record($this->job(), $cause);
            }

            throw $failure;
        });

        return $runner;
    }

    private function job(Tier $tier = Tier::Standard): BuildJob
    {
        return new BuildJob('demo', $this->folder.'/clone', 'task', new BuildBrief('PLANT-task', new Decisions(), null), $tier, 'intakt-job-demo:1', $this->earlier);
    }

    private function login(): AccountLogin
    {
        return new AccountLogin(new Account(Provider::ClaudeCode, Account::DEFAULT), 'PLANT-login');
    }

    private function jobHolding(AccountLogin $login): BuildJob
    {
        $job = $this->job();

        return new BuildJob($job->project, $job->clone, $job->branch, $job->brief, $job->tier, $job->image, $job->earlier, $login);
    }

    private function useCase(JobRunner $runner, ResolvedModel $model, ?Filesystem $filesystem = null): RunBuildJob
    {
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('resolve')->willReturn($model);

        return new RunBuildJob($tiers, new DeveloperPrompt(new Fence(), new PromptCut(new Fence())), $runner, $this->gate ?? new PhpGate(), $this->gatesAtOnce, $this->toolTimeLimit, $filesystem ?? new Filesystem(), $this->script, $this->precheck, $this->promptFolder ?? $this->folder.'/prompts', $this->stops, $this->limits, new IsolatedSessionLog(__DIR__.'/../../../../../vendor/autoload.php'), new BuildJobObserver($this->clock, new BundleTrees(new HardenedGit(), new Filesystem(), new ChangedFiles(), new StrippedBlobs(), new GitStream())), new BuildStopRule($this->clock), $this->rejectedLogin ?? new RejectedBuildLogin(new NoCooldowns(), new NullLogger()), CliHosts::ALL);
    }
}
