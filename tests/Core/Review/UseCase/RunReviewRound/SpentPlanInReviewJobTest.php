<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\CliPlanReset;
use Intakt\Core\Ai\Infrastructure\CodexAccountFailure;
use Intakt\Core\Ai\Infrastructure\CodexCliAccountErrors;
use Intakt\Core\Ai\Infrastructure\CodexLogins;
use Intakt\Core\Ai\Infrastructure\CodexTokenRefresh;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\EnvironmentAccountLogins;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Infrastructure\ContainerJobRunner;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EgressLog;
use Intakt\Core\Job\Infrastructure\EgressProxy;
use Intakt\Core\Job\Infrastructure\EgressProxyDefinition;
use Intakt\Core\Job\Infrastructure\JobContainerDefinition;
use Intakt\Core\Job\Infrastructure\JobContainers;
use Intakt\Core\Job\Infrastructure\JobInstall;
use Intakt\Core\Job\Infrastructure\JobLedger;
use Intakt\Core\Job\Infrastructure\JobLocks;
use Intakt\Core\Job\Infrastructure\JobOutputDirectories;
use Intakt\Core\Job\Infrastructure\OrphanedJobs;
use Intakt\Core\Job\Infrastructure\StartCheckLog;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Contract\VerdictParser;
use Intakt\Core\Review\Contract\VerdictStep;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\Infrastructure\HeadClones;
use Intakt\Core\Review\Infrastructure\JobAccountErrors;
use Intakt\Core\Review\Infrastructure\JobPrompt;
use Intakt\Core\Review\Infrastructure\LiveProgress;
use Intakt\Core\Review\Infrastructure\ReviewerAgent;
use Intakt\Core\Review\Infrastructure\ReviewerInJob;
use Intakt\Core\Review\Infrastructure\ReviewerPrompt;
use Intakt\Core\Review\Infrastructure\ReviewerRuns;
use Intakt\Core\Review\Infrastructure\ReviewerStopping;
use Intakt\Core\Review\Infrastructure\ReviewerToolboxFactory;
use Intakt\Core\Review\Infrastructure\ReviewJob;
use Intakt\Core\Review\Infrastructure\ReviewJobFailure;
use Intakt\Core\Review\Infrastructure\ReviewJobImages;
use Intakt\Core\Review\Infrastructure\ReviewProbes;
use Intakt\Core\Review\Infrastructure\StopRequests;
use Intakt\Core\Review\Infrastructure\StreamingFallbacks;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMovesToAnotherAccount;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerRateLimited;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\AccountLimitedVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\TypedProviderFailure;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Tests\Core\Ai\Infrastructure\CodexLoginTest;
use Intakt\Tests\Core\Ai\Infrastructure\NoPinnedProviderCooldowns;
use Intakt\Tests\Core\Ai\Infrastructure\OwnersOrderRanking;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Core\Job\EngineFailureInCleanup;
use Intakt\Tests\Core\Job\FakeDockerEngine;
use Intakt\Tests\Core\Job\OutputFiles;
use Intakt\Tests\Core\Job\ShippedEgressProxyImage;
use Intakt\Tests\Core\Review\Contract\ScriptedReviewer;
use Intakt\Tests\Core\Review\Contract\VerdictDocument;
use Intakt\Tests\Core\Review\Infrastructure\RemembersNothing;
use Intakt\Tests\Core\Review\RecordedRoundUpdates;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\StructuredOutput\ResponseFormatFactory;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Process\Process;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;
use Symfony\Component\Validator\Validation;

// Only the job runner, or the engine under the real one, and the substitute's model are scripted, because the build sandbox has no container engine and no provider; the job around the runner, the cooldowns, the tier selection, the vendor and the handler are the real ones.
#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ReviewJob::class)]
#[CoversClass(ReviewJobFailure::class)]
#[CoversClass(JobAccountErrors::class)]
#[CoversClass(CodexCliAccountErrors::class)]
#[CoversClass(SymfonyAiVendor::class)]
#[CoversClass(TypedProviderFailure::class)]
#[CoversClass(AccountLimitedVendor::class)]
#[CoversClass(UsageLedger::class)]
#[UsesClass(ReviewerInJob::class)]
#[UsesClass(CodexAccountFailure::class)]
#[UsesClass(AccountCooldownWindows::class)]
#[UsesClass(CliPlanReset::class)]
#[UsesClass(AccountFailoverPlatform::class)]
#[UsesClass(TierPlatform::class)]
#[UsesClass(EnvironmentAccountLogins::class)]
#[UsesClass(CodexLogins::class)]
#[UsesClass(HeadClones::class)]
final class SpentPlanInReviewJobTest extends KernelTestCase
{
    // Because CI runs as a user without a git identity, and git refuses a commit without one.
    private const array IDENTITY = ['-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', '-c', 'commit.gpgsign=false'];

    private const string SPENT_PLAN = 'You\'ve hit your usage limit. Upgrade to Pro or try again at Jan 2nd, 2027 9:00 AM.';

    private const string LOST_LOGIN = 'Your access token could not be refreshed because your refresh token was already used.';

    private string $folder = '';

    private RoundFixture $fixture;

    private ArrayAdapter $windows;

    private AccountCooldownWindows $cooldowns;

    private int $jobs = 0;

    /** @var list<string> */
    private array $errors = [];

    private Provider $cli = Provider::Codex;

    private string $claudeCodeResult = '';

    /** @var non-empty-list<string> */
    private array $accounts = [Account::DEFAULT];

    private ?FakeDockerEngine $engine = null;

    private bool $proxyIsKept = false;

    private ?DockerEngineFailed $engineFailure = null;

    // Only in a test that reads it, because a buffer nobody empties prints its lines at the end of the run.
    private ?BufferingLogger $jobLog = null;

    public function testASpentCodexPlanInAReviewJobIsReviewedByTheSubstituteInTheSameRoundAndOwesACatchUp(): void
    {
        $this->errors = [self::SPENT_PLAN];
        $message = $this->startedReviewer();
        $vendor = $this->vendor([['provider' => Provider::OpenAi->value, 'model' => RoundFixture::SUBSTITUTE_MODEL]]);

        $this->approveAsEveryOther($message);
        $this->deliverMoving($message, $vendor);
        $this->fixture->deliver($message, $vendor);

        $reviewer = $this->fixture->reviewer($message->reviewerId);
        self::assertSame([ReviewerState::Verdict, Provider::OpenAi, true], [$reviewer->state(), $reviewer->substitute(), $reviewer->owesCatchUp()]);
        self::assertSame(1, $this->jobs);
        self::assertSame([1, 0], [$this->recorded(LedgerEventKind::CatchUpOwed), $this->recorded(LedgerEventKind::ReviewerFailed)]);
    }

    public function testTheSubstituteReviewsWhenTheOnlyCodexAccountWithALoginIsSpentAndAnotherHasNone(): void
    {
        $this->accounts = [Account::DEFAULT, 'team'];
        $this->errors = [self::SPENT_PLAN];
        $message = $this->startedReviewer();
        $vendor = $this->vendor([['provider' => Provider::OpenAi->value, 'model' => RoundFixture::SUBSTITUTE_MODEL]]);

        $this->approveAsEveryOther($message);
        $this->deliverMoving($message, $vendor);
        // One more delivery alone, because a reviewer that is sent back again throws here.
        $this->fixture->deliver($message, $vendor);

        $reviewer = $this->fixture->reviewer($message->reviewerId);
        self::assertSame([ReviewerState::Verdict, Provider::OpenAi, true], [$reviewer->state(), $reviewer->substitute(), $reviewer->owesCatchUp()]);
        self::assertSame(1, $this->jobs);
        self::assertSame([1, 0, 0], [$this->recorded(LedgerEventKind::CatchUpOwed), $this->recorded(LedgerEventKind::ReviewerFailed), $this->recorded(LedgerEventKind::ReviewerBlocked)]);
    }

    public function testASpentCodexPlanWithoutASubstituteWaitsUntilTheResetTheCliNamesAndLeavesTheRoundOpen(): void
    {
        $reset = $this->resetInThreeHours();
        $this->errors = ['You\'ve hit your usage limit. Upgrade to Pro or try again at '.$reset->format('M jS, Y g:i A').'.'];
        $message = $this->startedReviewer();
        $vendor = $this->vendor([]);

        $wait = $this->waitOf($message, $vendor);

        $this->assertWaitsUntil($reset, $wait);
        $this->assertStillWaiting($this->fixture->reviewer($message->reviewerId));

        // Delivered before the account is free, because a queue may hand it out early; it starts no second job on the spent plan.
        self::assertGreaterThan(0, $this->waitOf($message, $vendor));
        self::assertSame(1, $this->jobs);
        $this->assertStillWaiting($this->fixture->reviewer($message->reviewerId));
    }

    public function testAReviewerThatWaitedForItsPlanGivesItsOwnVerdictOnceTheAccountIsFree(): void
    {
        $this->errors = [self::SPENT_PLAN];
        $message = $this->startedReviewer();
        $vendor = $this->vendor([]);
        $this->waitOf($message, $vendor);

        $this->errors = [];
        $this->windows->clear();
        $this->fixture->deliver($message, $vendor);

        $reviewer = $this->fixture->reviewer($message->reviewerId);
        self::assertSame([ReviewerState::Verdict, null, false], [$reviewer->state(), $reviewer->substitute(), $reviewer->owesCatchUp()]);
        self::assertSame(2, $this->jobs);
    }

    public function testALostCodexLoginInAReviewJobIsReviewedByTheSubstituteToo(): void
    {
        $this->errors = [self::LOST_LOGIN];
        $message = $this->startedReviewer();
        $vendor = $this->vendor([['provider' => Provider::OpenAi->value, 'model' => RoundFixture::SUBSTITUTE_MODEL]]);

        $this->approveAsEveryOther($message);
        $this->deliverMoving($message, $vendor);
        $this->fixture->deliver($message, $vendor);

        self::assertSame(Provider::OpenAi, $this->fixture->reviewer($message->reviewerId)->substitute());
    }

    public function testACodexCliFailureThatIsNoAccountErrorStillFailsTheReviewerInItsFixedWords(): void
    {
        $this->errors = ['stream disconnected before completion'];
        $message = $this->startedReviewer();

        $this->fixture->deliver($message, $this->vendor([['provider' => Provider::OpenAi->value, 'model' => RoundFixture::SUBSTITUTE_MODEL]]));

        $reviewer = $this->fixture->reviewer($message->reviewerId);
        self::assertSame([ReviewerState::Failed, 'the reviewer\'s CLI in the review job failed'], [$reviewer->state(), $reviewer->failure()]);
        self::assertSame([0, 1], [$this->recorded(LedgerEventKind::AccountCooledDown), $this->recorded(LedgerEventKind::ReviewerFailed)]);
    }

    public function testASpentClaudeCodePlanInAReviewJobIsReviewedByTheSubstituteInTheSameRoundAndOwesACatchUp(): void
    {
        $message = $this->startedClaudeCodeReviewer($this->spentClaudeCodePlan());
        $vendor = $this->vendor([['provider' => Provider::OpenAi->value, 'model' => RoundFixture::SUBSTITUTE_MODEL]]);

        $this->approveAsEveryOther($message);
        $this->deliverMoving($message, $vendor);
        $this->fixture->deliver($message, $vendor);

        $reviewer = $this->fixture->reviewer($message->reviewerId);
        self::assertSame([ReviewerState::Verdict, Provider::OpenAi, true], [$reviewer->state(), $reviewer->substitute(), $reviewer->owesCatchUp()]);
        self::assertSame(1, $this->jobs);
        self::assertSame([1, 1, 0], [$this->recorded(LedgerEventKind::AccountCooledDown), $this->recorded(LedgerEventKind::CatchUpOwed), $this->recorded(LedgerEventKind::ReviewerFailed)]);
    }

    public function testASpentClaudeCodePlanWithoutASubstituteWaitsUntilTheResetTheCliNamesAndLeavesTheRoundOpen(): void
    {
        $reset = $this->resetInThreeHours();
        $message = $this->startedClaudeCodeReviewer(str_replace('<time> (<zone>)', $reset->format('g:ia').' (UTC)', $this->spentClaudeCodePlan()));
        $vendor = $this->vendor([]);

        $wait = $this->waitOf($message, $vendor);

        $this->assertWaitsUntil($reset, $wait);
        $this->assertStillWaiting($this->fixture->reviewer($message->reviewerId));

        // Delivered before the account is free, because a queue may hand it out early; it starts no second job on the spent plan.
        self::assertGreaterThan(0, $this->waitOf($message, $vendor));
        self::assertSame(1, $this->jobs);
        $this->assertStillWaiting($this->fixture->reviewer($message->reviewerId));
    }

    public function testAClaudeCodeCliFailureThatIsNoSpentPlanStillFailsTheReviewerInItsFixedWords(): void
    {
        $message = $this->startedClaudeCodeReviewer('{"type":"result","subtype":"success","is_error":true,"api_error_status":529,"api_error":"overloaded","result":"You\'ve hit your 5-hour limit"}'."\n");

        $this->fixture->deliver($message, $this->vendor([['provider' => Provider::OpenAi->value, 'model' => RoundFixture::SUBSTITUTE_MODEL]]));

        $reviewer = $this->fixture->reviewer($message->reviewerId);
        self::assertSame([ReviewerState::Failed, 'the reviewer\'s CLI in the review job failed'], [$reviewer->state(), $reviewer->failure()]);
        self::assertSame([0, 1], [$this->recorded(LedgerEventKind::AccountCooledDown), $this->recorded(LedgerEventKind::ReviewerFailed)]);
    }

    // On the real container runner over the scripted engine, so the reason is the one the proxy's own wait gives after its thirty seconds.
    public function testAProxyStillStartingAfterThirtySecondsLeavesItsReasonInTheLogAndInBothLedgerRowsOfItsReviewer(): void
    {
        $this->engine = new FakeDockerEngine();
        $this->jobLog = new BufferingLogger();
        $message = $this->startedClaudeCodeReviewer('');

        $this->fixture->deliver($message, $this->vendor([]));

        $reason = 'did not get ready, because it was still starting after 30 seconds; the job was not started.';
        [$failed, $usage] = $this->failureRowsOf($message);
        self::assertSame([DockerEngineFailed::class, DockerEngineFailed::class], [$failed['failure'], $usage['failure']]);
        self::assertIsString($failed['reason']);
        self::assertStringEndsWith($reason, $failed['reason']);
        self::assertSame([[$failed['reason'], 'role-1']], array_map(static fn (array $context): array => [$context['reason'], $context['reviewer']], $this->warnings()));
        self::assertSame($failed['reason'], $usage['reason']);
    }

    #[TestWith([Provider::ClaudeCode, 'job-login'])]
    #[TestWith([Provider::Codex, 'access-1'])]
    public function testAProxyFailureThatEchoesTheLoginIsLoggedAndRecordedWithoutIt(Provider $cli, string $login): void
    {
        $this->cli = $cli;
        $this->jobLog = new BufferingLogger();
        $this->engineFailure = DockerEngineFailed::proxyNotReady('intakt-egress-1', 'its gateway refused '.$login);
        $message = $this->startedReviewer();

        $this->fixture->deliver($message, $this->vendor([]));

        $reason = 'The egress proxy intakt-egress-1 did not get ready, because its gateway refused [redacted]; the job was not started.';
        self::assertSame([$reason, $reason, [$reason]], [...array_column($this->failureRowsOf($message), 'reason'), array_column($this->warnings(), 'reason')]);
        self::assertStringNotContainsString($login, $this->wholeLedger());
        self::assertSame([ReviewerState::Failed, DockerEngineFailed::class], [$this->fixture->reviewer($message->reviewerId)->state(), $this->fixture->reviewer($message->reviewerId)->failure()]);
    }

    public function testAProxyStillStartingWhoseRemovalTheEngineRefusesLeavesBothReasonsInTheLogAndInBothLedgerRows(): void
    {
        $this->engine = new FakeDockerEngine();
        $this->proxyIsKept = true;
        $this->jobLog = new BufferingLogger();
        $message = $this->startedClaudeCodeReviewer('');

        $this->fixture->deliver($message, $this->vendor([]));

        [$failed, $usage] = $this->failureRowsOf($message);
        self::assertIsString($failed['reason']);
        self::assertMatchesRegularExpression('/\AThe egress proxy intakt-egress-review-\w+ did not get ready, because it was still starting after 30 seconds; the job was not started\. Then: The Docker Engine refused containers\/\w+ with status 500: could not remove container: device or resource busy\z/', $failed['reason']);
        self::assertSame([$failed['reason'], [$failed['reason']]], [$usage['reason'], array_column($this->warnings(), 'reason')]);
        self::assertSame([DockerEngineFailed::class, DockerEngineFailed::class], [$failed['failure'], $usage['failure']]);
    }

    #[TestWith([Provider::ClaudeCode, 'job-login'])]
    #[TestWith([Provider::Codex, 'access-1'])]
    public function testALoginEchoedBeforeARefusedRemovalIsInNeitherTheLogNorTheLedger(Provider $cli, string $login): void
    {
        $this->cli = $cli;
        $this->jobLog = new BufferingLogger();
        $this->engineFailure = EngineFailureInCleanup::replacing(DockerEngineFailed::proxyNotReady('intakt-egress-1', 'its gateway refused '.$login), DockerEngineFailed::refused('containers/1', 500, 'busy'));
        $message = $this->startedReviewer();

        $this->fixture->deliver($message, $this->vendor([]));

        $reason = 'The egress proxy intakt-egress-1 did not get ready, because its gateway refused [redacted]; the job was not started. Then: The Docker Engine refused containers/1 with status 500: busy';
        self::assertSame([$reason, $reason, [$reason]], [...array_column($this->failureRowsOf($message), 'reason'), array_column($this->warnings(), 'reason')]);
        self::assertStringNotContainsString($login, $this->wholeLedger());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/intakt-spent-plan-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir([$this->folder.'/checkout', $this->folder.'/prompts']);
        $this->windows = new ArrayAdapter();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
        parent::tearDown();
    }

    // On the system time, because the cooldown's limiter reads it, and a whole minute, because the CLIs write no seconds; never the full hour, because Claude Code would leave its minutes out.
    private function resetInThreeHours(): DateTimeImmutable
    {
        $ahead = new NativeClock('UTC')->now()->modify('+3 hours');

        return $ahead->setTime((int) $ahead->format('G'), max(1, (int) $ahead->format('i')));
    }

    private function spentClaudeCodePlan(): string
    {
        return new Filesystem()->readFile(__DIR__.'/../../Infrastructure/fixtures/claude-code-spent-plan.jsonl');
    }

    private function startedClaudeCodeReviewer(string $result): ReviewWithReviewer
    {
        $this->cli = Provider::ClaudeCode;
        $this->claudeCodeResult = $result;

        return $this->startedReviewer();
    }

    private function startedReviewer(): ReviewWithReviewer
    {
        new Filesystem()->dumpFile($this->folder.'/checkout/src/Thing.php', "<?php\n");
        $this->git('init', '--quiet', '--initial-branch=main');
        $this->git('add', '--all');
        $this->git(...self::IDENTITY, ...['commit', '--quiet', '-m', 'Add the thing']);
        $head = trim($this->git('rev-parse', 'HEAD'));

        // Its own ledger on the same database, because the fixture that holds the round's ledger takes the job reviewer, which cools accounts down.
        $ledger = new DoctrineLedger(self::getContainer()->get('doctrine'), new NativeClock());
        $this->cooldowns = new AccountCooldownWindows(new ReadingsInMemory(new NativeClock()), $this->windows, new LockFactory(new InMemoryStore()), new NativeClock(), $ledger, new NullLogger(), StoredSerializerFactory::create(), [$this->cli->value => $this->accounts, Provider::OpenAi->value => [Account::DEFAULT]]);
        $this->fixture = new RoundFixture(
            self::getContainer(),
            checkoutRoot: $this->folder.'/checkout',
            engine: new ContainerEngine('docker'),
            jobReviewer: $this->reviewerInJob(),
        );
        $this->fixture->startAtHead(RoundFixture::CHANGE, $head);

        return $this->fixture->bus->messages[0];
    }

    private function git(string ...$arguments): string
    {
        return new Process(['git', ...$arguments], $this->folder.'/checkout')->mustRun()->getOutput();
    }

    private function reviewerInJob(): ReviewerInJob
    {
        // Kept for the default account alone, so any other account a test lists has no login.
        new Filesystem()->dumpFile($this->folder.'/codex/logins/'.Account::DEFAULT.'/auth.json', CodexLoginTest::json(new NativeClock()->now()->format('Y-m-d\TH:i:s\Z')));
        $enabled = self::createStub(EnabledAccounts::class);
        $enabled->method('of')->willReturnCallback(fn (Provider $provider): array => array_map(static fn (string $name): Account => new Account($provider, $name), $this->accounts));
        $logins = new EnvironmentAccountLogins([Account::DEFAULT => 'job-login'], $this->cooldowns, new OwnersOrderRanking(), new NativeClock(), $enabled, $this->codexLogins(), new NullLogger());
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec): JobResult {
            ++$this->jobs;
            if ($this->engineFailure instanceof DockerEngineFailed) {
                throw $this->engineFailure;
            }
            if ($this->engine instanceof FakeDockerEngine) {
                return $this->runBehindAStartingProxy($this->engine, $spec);
            }

            return Provider::ClaudeCode === $this->cli ? $this->failedClaudeCodeJob() : $this->codexJob();
        });

        return new ReviewerInJob(
            RemembersNothing::prompt(),
            new JobPrompt(new ResponseFormatFactory()),
            new HeadClones(new Filesystem(), $this->folder.'/clones'),
            new ReviewJob(new ReviewJobImages(['alpha' => 'intakt-job/alpha:review']), $runner, new Filesystem(), new MockClock('2026-12-24 10:00:00'), new CodexCliAccountErrors($this->cooldowns, new NullLogger()), $this->cooldowns, __DIR__.'/../../../../../docker/job/review.sh', $this->folder.'/prompts', new ReviewProbes(new MessageBus()), $this->jobLog ?? new NullLogger()),
            $logins,
            new VerdictParser(),
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            StoredSerializerFactory::create(),
        );
    }

    private function codexLogins(): CodexLogins
    {
        return new CodexLogins($this->folder.'/codex', new CodexTokenRefresh(new MockHttpClient(), new NativeClock()), new LockFactory(new InMemoryStore()));
    }

    private function runBehindAStartingProxy(FakeDockerEngine $fake, JobSpec $spec): JobResult
    {
        $fake->proxyHealth($spec->id->value, 'starting');
        if ($this->proxyIsKept) {
            $fake->refuseProxyRemoval($spec->id->value);
        }

        return $this->containerRunner($fake)->run($spec);
    }

    private function containerRunner(FakeDockerEngine $fake): ContainerJobRunner
    {
        $engine = new DockerEngine($fake->client(), FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL));
        $outputs = new JobOutputDirectories($this->folder.'/jobs');
        $locks = new JobLocks(new LockFactory(new InMemoryStore()));
        $ledger = new JobLedger(new InMemoryLedger());
        $proxy = new EgressProxy($engine, new EgressProxyDefinition(), ShippedEgressProxyImage::on($engine), new EgressLog(), $ledger, $fake->clock);

        return new ContainerJobRunner($locks, new OrphanedJobs($engine, $outputs, $locks, $ledger), $outputs, new JobContainers($engine, new JobContainerDefinition(__DIR__.'/../../../../../docker/job/start-check.sh'), $proxy, $fake->clock), $ledger, new StartCheckLog());
    }

    private function failedClaudeCodeJob(): JobResult
    {
        return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => $this->claudeCodeResult, ReviewJob::LOG => "claude_code started\nclaude_code exited with 1\n"]));
    }

    // Fails with the errors set when the job runs, else answers, so a test can end the limit between two deliveries.
    private function codexJob(): JobResult
    {
        $events = [] === $this->errors
            ? [['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => "```json\n".$this->changes()->with('cited', [])->json()."\n```"]], ['type' => 'turn.completed', 'usage' => ['input_tokens' => 10, 'output_tokens' => 2]]]
            : array_map(static fn (string $error): array => ['type' => 'error', 'message' => $error], $this->errors);
        $answer = implode("\n", array_map(static fn (array $event): string => json_encode($event, JSON_THROW_ON_ERROR), $events))."\n";

        return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => $answer, ReviewJob::LOG => sprintf("codex started\ncodex exited with %d\n", [] === $this->errors ? 0 : 1)]));
    }

    private function changes(): VerdictDocument
    {
        return VerdictDocument::fromTheDesign()->with('resolved', []);
    }

    /**
     * @param list<array{provider: string, model: non-empty-string}> $substitutes
     */
    private function vendor(array $substitutes): Vendor
    {
        $clock = $this->fixture->clock;
        $model = Provider::ClaudeCode === $this->cli ? 'sonnet' : 'gpt-5.5';
        $resolver = new ConfiguredTierResolver(['alpha' => ['tiers' => ['standard' => ['provider' => $this->cli->value, 'model' => $model, 'substitutes' => $substitutes]]]], []);
        $answering = MockPlatformFactory::createPlatform(fn (): TextResult => new TextResult($this->changes()->json()), eventDispatcher: ScriptedReviewer::in(self::getContainer())->dispatcher);
        $tiers = new TierPlatform($resolver, new ServiceLocator([
            $this->cli->value => fn (): PlatformInterface => $this->accountsOf($this->cli, $answering),
            Provider::OpenAi->value => fn (): PlatformInterface => $this->accountsOf(Provider::OpenAi, $answering),
        ]), $this->cooldowns, new NullLogger(), new NativeClock());
        $reviewer = new ReviewerAgent(new ReviewerPrompt(new Fence(), new PromptCut(new Fence()), new VerdictParser()), new ReviewerToolboxFactory()->create(...), new ReviewerRuns(new InMemoryMessageStore(), new StreamingFallbacks(new InMemoryLedger(), new NullLogger()), new LiveProgress(new RecordedRoundUpdates()), new ReviewerStopping(new StopRequests(new InMemoryLedger(), new LedgerPayloads(StoredSerializerFactory::create())))));
        $usage = new UsageLedger($this->fixture->ledger(), $clock, new NullLogger(), StoredSerializerFactory::create());
        $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 1);

        return new AccountLimitedVendor(new SymfonyAiVendor($tiers, $resolver, $reviewer, self::createStub(VerdictStep::class), $usage, $limit, $clock, self::createStub(ReviewServerAccesses::class)), $resolver, $tiers);
    }

    private function accountsOf(Provider $provider, PlatformInterface $platform): PlatformInterface
    {
        $platforms = array_fill_keys($provider === $this->cli ? $this->accounts : [Account::DEFAULT], $platform);

        return new AccountFailoverPlatform($provider, $platforms, $this->cooldowns, new NativeClock(), new NullLogger(), new NoPinnedProviderCooldowns(), new OwnersOrderRanking(), new PicksInMemory(), Provider::Codex === $provider ? $this->codexLogins() : null);
    }

    // Answered first, because a reviewer goes to its substitute only once the round's other reviewers are settled.
    private function approveAsEveryOther(ReviewWithReviewer $message): void
    {
        foreach ($this->fixture->bus->messages as $other) {
            if ($other->reviewerId !== $message->reviewerId) {
                $this->fixture->deliver($other, new VerdictPerRole());
            }
        }
    }

    private function deliverMoving(ReviewWithReviewer $message, Vendor $vendor): void
    {
        try {
            $this->fixture->deliver($message, $vendor);
        } catch (ReviewerMovesToAnotherAccount) {
            return;
        }
        self::fail('The reviewer did not start again on the substitute: '.$this->fixture->reviewer($message->reviewerId)->failure());
    }

    private function waitOf(ReviewWithReviewer $message, Vendor $vendor): int
    {
        try {
            $this->fixture->deliver($message, $vendor);
        } catch (ReviewerRateLimited $limited) {
            return $limited->getRetryDelay() ?? self::fail('The reviewer waits without an end.');
        }
        self::fail('The reviewer did not wait for its account: '.$this->fixture->reviewer($message->reviewerId)->failure());
    }

    private function assertWaitsUntil(DateTimeImmutable $reset, int $wait): void
    {
        self::assertEqualsWithDelta($reset->getTimestamp() - new NativeClock()->now()->getTimestamp(), $wait / 1000, 15);
    }

    // An open round with no judging queued publishes nothing, so no `error` status can come from the spent plan.
    private function assertStillWaiting(RoundReviewer $reviewer): void
    {
        self::assertSame([ReviewerState::Queued, null], [$reviewer->state(), $reviewer->failure()]);
        self::assertSame([RoundState::Collecting, []], [$reviewer->round()->state(), $this->fixture->judgings()]);
        self::assertSame([0, 0], [$this->recorded(LedgerEventKind::ReviewerFailed), $this->recorded(LedgerEventKind::ReviewerBlocked)]);
    }

    // Both rows, because the vendor writes the call's before the handler writes the reviewer's, each on its own.
    /**
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function failureRowsOf(ReviewWithReviewer $message): array
    {
        $failed = array_values(array_filter($this->payloadsOf(LedgerEventKind::ReviewerFailed), static fn (array $row): bool => $message->reviewerId === $row['reviewer']));
        $unsettled = array_values(array_filter($this->payloadsOf(LedgerEventKind::UsageRecorded), static fn (array $row): bool => 'unsettled' === $row['phase']));
        self::assertSame([1, 1], [count($failed), count($unsettled)]);

        return [$failed[0], $unsettled[0]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function payloadsOf(LedgerEventKind $kind): array
    {
        $payloads = [];
        foreach ($this->fixture->ledger()->readOfKind($kind) as $recorded) {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
            $payloads[] = $payload;
        }

        return $payloads;
    }

    private function wholeLedger(): string
    {
        return implode("\n", array_map(static fn (RecordedEvent $recorded): string => $recorded->event->payload, iterator_to_array($this->fixture->ledger()->readInOrder(), false)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function warnings(): array
    {
        /** @var list<array{string, string, array<string, mixed>}> $records */
        $records = $this->jobLog?->cleanLogs() ?? [];
        self::assertSame(['warning'], array_values(array_unique(array_column($records, 0))));

        return array_column($records, 2);
    }

    private function recorded(LedgerEventKind $kind): int
    {
        return count(array_filter($this->fixture->ledgerKinds(), static fn (LedgerEventKind $recorded): bool => $kind === $recorded));
    }
}
