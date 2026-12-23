<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use ArrayObject;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Build\Contract\BuildBrief;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\BuildFacts;
use Intakt\Core\Build\Contract\BuildRouting;
use Intakt\Core\Build\Contract\SplitUmbrellas;
use Intakt\Core\Build\Contract\TierChoice;
use Intakt\Core\Build\Contract\TierReason;
use Intakt\Core\Build\Contract\UmbrellaTasks;
use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildStopRule;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\DeveloperPrompt;
use Intakt\Core\Build\Domain\FinishedBuildClaim;
use Intakt\Core\Build\Domain\GatesAtOnce;
use Intakt\Core\Build\Domain\GatesByDefault;
use Intakt\Core\Build\Domain\SessionLog;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\UsageReading;
use Intakt\Core\Build\UseCase\BuildTask\AcceptedChange;
use Intakt\Core\Build\UseCase\BuildTask\BuildChangeSize;
use Intakt\Core\Build\UseCase\BuildTask\BuildClaimedTaskHandler;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\BuildStepNotRecorded;
use Intakt\Core\Build\UseCase\BuildTask\BuildTask;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskOutcome;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\ClaimedBuildStillRunning;
use Intakt\Core\Build\UseCase\BuildTask\ClaimedProjectNotConfigured;
use Intakt\Core\Build\UseCase\BuildTask\ClaimedTaskListingShort;
use Intakt\Core\Build\UseCase\BuildTask\ClaimedTaskNotBuilt;
use Intakt\Core\Build\UseCase\BuildTask\ClaimRunLock;
use Intakt\Core\Build\UseCase\BuildTask\EarlierBuildJobs;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
use Intakt\Core\Build\UseCase\BuildTask\FileBuildRemainder;
use Intakt\Core\Build\UseCase\BuildTask\FinishedClaims;
use Intakt\Core\Build\UseCase\BuildTask\HandBackCheck;
use Intakt\Core\Build\UseCase\BuildTask\HandBackFile;
use Intakt\Core\Build\UseCase\BuildTask\IssueRevisionChanged;
use Intakt\Core\Build\UseCase\BuildTask\OpenPullRequestOfTask;
use Intakt\Core\Build\UseCase\BuildTask\ParkedTasks;
use Intakt\Core\Build\UseCase\BuildTask\PrePushCheck;
use Intakt\Core\Build\UseCase\BuildTask\PullRequestStep;
use Intakt\Core\Build\UseCase\BuildTask\PullRequestTextCheck;
use Intakt\Core\Build\UseCase\BuildTask\PushRemoteCheck;
use Intakt\Core\Build\UseCase\BuildTask\PushStep;
use Intakt\Core\Build\UseCase\BuildTask\ReleaseSlotOfFailedBuild;
use Intakt\Core\Build\UseCase\BuildTask\TaskAdmission;
use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobObserver;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildLoginFile;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Build\UseCase\RunBuildJob\BundleTrees;
use Intakt\Core\Build\UseCase\RunBuildJob\ChangedFiles;
use Intakt\Core\Build\UseCase\RunBuildJob\GitStream;
use Intakt\Core\Build\UseCase\RunBuildJob\IsolatedSessionLog;
use Intakt\Core\Build\UseCase\RunBuildJob\RecordedBuildStops;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\StrippedBlobs;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BranchPush;
use Intakt\Core\Git\Contract\BranchPushRequest;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\HandBack\Contract\CheckJob;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\CheckJobs;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HandBack;
use Intakt\Core\HandBack\Contract\HandBackChecks;
use Intakt\Core\HandBack\Contract\MissingEvidenceItems;
use Intakt\Core\HandBack\Contract\PullRequestTextOutcome;
use Intakt\Core\HandBack\Contract\PullRequestTextRound;
use Intakt\Core\HandBack\Contract\PullRequestTextTask;
use Intakt\Core\HandBack\Contract\PullRequestTextVerdict;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\ClaimStanding;
use Intakt\Core\Lanes\Contract\HeldClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\JobCredentials;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\Forge\Contract\OpenedChange;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Intakt\Plugin\GitHubForge\Contract\TaskParts;
use Intakt\Plugin\PhpGate\Infrastructure\PhpGate;
use Intakt\Tests\Core\Build\OneLogin;
use Intakt\Tests\Core\Build\ParkedTaskTable;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Core\Build\ScriptedJobRunner;
use Intakt\Tests\Plugin\GitHubWorkSource\Issues;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

#[CoversClass(BuildClaimedTaskHandler::class)]
#[CoversClass(ClaimedProjectNotConfigured::class)]
#[CoversClass(ClaimedTaskNotBuilt::class)]
#[CoversClass(ClaimedBuildStillRunning::class)]
#[CoversClass(FinishedClaims::class)]
#[CoversClass(ClaimedTaskListingShort::class)]
#[CoversClass(IssueRevisionChanged::class)]
#[CoversClass(ClaimRunLock::class)]
#[UsesClass(ReleaseSlotOfFailedBuild::class)]
#[UsesClass(SlotClaim::class)]
#[UsesClass(NewestBuildStep::class)]
#[UsesClass(BuildClaimedTask::class)]
#[UsesClass(BuildTask::class)]
#[UsesClass(TaskAdmission::class)]
#[UsesClass(OpenPullRequestOfTask::class)]
#[UsesClass(ReadBackLedger::class)]
#[UsesClass(OpenChangeListing::class)]
#[UsesClass(BuildTaskOutcome::class)]
#[UsesClass(BuildTaskRequest::class)]
#[UsesClass(BuildRun::class)]
#[UsesClass(EndedStep::class)]
#[UsesClass(EarlierBuildJobs::class)]
#[UsesClass(BuildStepNotRecorded::class)]
#[UsesClass(HandBackCheck::class)]
#[UsesClass(BuildChangeSize::class)]
#[UsesClass(HandBackFile::class)]
#[UsesClass(PrePushCheck::class)]
#[UsesClass(PullRequestTextCheck::class)]
#[UsesClass(PullRequestTextTask::class)]
#[UsesClass(PullRequestTextOutcome::class)]
#[UsesClass(MissingEvidenceItems::class)]
#[UsesClass(PullRequestTextVerdict::class)]
#[UsesClass(PushStep::class)]
#[UsesClass(PullRequestStep::class)]
#[UsesClass(AcceptedChange::class)]
#[UsesClass(ParkedTasks::class)]
#[UsesClass(PushRemoteCheck::class)]
#[UsesClass(BranchHead::class)]
#[UsesClass(BranchPushRequest::class)]
#[UsesClass(PushedBranch::class)]
#[UsesClass(ChangeText::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(OpenedChange::class)]
#[UsesClass(CheckJob::class)]
#[UsesClass(CheckJobOutcome::class)]
#[UsesClass(CheckVerdict::class)]
#[UsesClass(HandBack::class)]
#[UsesClass(AcceptedHandBack::class)]
#[UsesClass(JobCredentials::class)]
#[UsesClass(Issues::class)]
#[UsesClass(ScriptedJobRunner::class)]
#[UsesClass(RunBuildJob::class)]
#[UsesClass(RecordedBuildStops::class)]
#[UsesClass(BuildLoginFile::class)]
#[UsesClass(OneLogin::class)]
#[UsesClass(BuildLimits::class)]
#[UsesClass(BuildJobObserver::class)]
#[UsesClass(BundleTrees::class)]
#[UsesClass(GitStream::class)]
#[UsesClass(ChangedFiles::class)]
#[UsesClass(StrippedBlobs::class)]
#[UsesClass(BuildJob::class)]
#[UsesClass(BuildJobOutcome::class)]
#[UsesClass(BuildVerdict::class)]
#[UsesClass(BuildBrief::class)]
#[UsesClass(DeveloperPrompt::class)]
#[UsesClass(GatesAtOnce::class)]
#[UsesClass(GatesByDefault::class)]
#[UsesClass(Fence::class)]
#[UsesClass(PromptCut::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(PhpGate::class)]
#[UsesClass(BuildFacts::class)]
#[UsesClass(TierChoice::class)]
#[UsesClass(JobSpec::class)]
#[UsesClass(JobId::class)]
#[UsesClass(JobInput::class)]
#[UsesClass(JobLimits::class)]
#[UsesClass(JobEgress::class)]
#[UsesClass(JobResult::class)]
#[UsesClass(JobEnd::class)]
#[UsesClass(JobOutput::class)]
#[UsesClass(IsolatedSessionLog::class)]
#[UsesClass(SessionLog::class)]
#[UsesClass(SessionUsage::class)]
#[UsesClass(BuildUsage::class)]
#[UsesClass(UsageReading::class)]
final class BuildClaimedTaskHandlerTest extends TestCase
{
    private const string SCRIPT = __DIR__.'/../../../../../docker/job/build.sh';
    private const string PRECHECK = __DIR__.'/../../../../../docker/job/precheck.sh';

    private string $folder = '';

    private ?string $configuredRepository = 'acme/alpha';

    /** @var array<string, string> */
    private array $images = ['alpha' => 'intakt-job/alpha:review'];

    private LockFactory $locks;

    // In turn, the last one repeated, because the handler asks before the setup and again under the lock; null is held at the revision Issues::task() reads.
    /** @var list<ClaimStanding|DateTimeImmutable|null> */
    private array $standings = [null];

    private Connection $finishedClaims;

    private int $reads = 0;

    private bool $firstReadFails = false;

    private BufferingLogger $log;

    private Filesystem $files;

    /** @var list<string> */
    private array $mirroredFrom = [];

    /** @var list<array{string, string}> */
    private array $clonedInto = [];

    /** @var ArrayObject<int, string> */
    private ArrayObject $jobImages;

    /** @var list<SlotClaim> */
    private array $probedWhileCloned = [];

    /** @var list<bool> */
    private array $runningWhileCloned = [];

    private RecordingEndedBuilds $ended;

    private ListedIssue $issue;

    private bool $cloneFails = false;

    private string $remoteCheckedAgainst = 'acme/alpha';

    public function testABuildThatOpenedItsPullRequestReleasesItsSlotAsPushed(): void
    {
        $this->handler(new InMemoryLedger())(new BuildClaimedTask('alpha', 7, 2, $this->claimedAt()));

        self::assertEquals([[new SlotClaim('alpha', 7, 2, $this->claimedAt()), BuildEnd::Pushed]], $this->ended->releases);
    }

    public function testABuildThatStoppedAtAFailedStepReleasesItsSlotAsFailed(): void
    {
        $this->cloneFails = true;
        $ledger = new InMemoryLedger();

        $this->handler($ledger)(new BuildClaimedTask('alpha', 7, 2, $this->claimedAt()));

        self::assertSame(['passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertEquals([[new SlotClaim('alpha', 7, 2, $this->claimedAt()), BuildEnd::Failed]], $this->ended->releases);
    }

    public function testABuildThatAskedAQuestionReleasesItsSlotAsAsked(): void
    {
        // A bug task without its four parts, because the build asks for them before any job runs.
        $this->issue = Issues::task(7, ['intakt', 'bug']);
        $ledger = new InMemoryLedger();

        $this->handler($ledger)(new BuildClaimedTask('alpha', 7, 2, $this->claimedAt()));

        self::assertContains('asked', array_column($ledger->payloads(), 'outcome'));
        self::assertEquals([[new SlotClaim('alpha', 7, 2, $this->claimedAt()), BuildEnd::Asked]], $this->ended->releases);
    }

    public function testACopyHandedOutAfterTheBuildRanReleasesNothingAgain(): void
    {
        $claimed = new BuildClaimedTask('alpha', 7, 2, $this->claimedAt());
        $handler = $this->handler(new InMemoryLedger());

        $handler($claimed);
        $handler($claimed);

        self::assertCount(1, $this->ended->releases);
    }

    // The failed message's listener tries the release again, so the failure keeps the end the build had.
    public function testABuildWhoseReleaseIsNotQueuedIsStillMarkedFinishedAndFailsForGoodWithItsEnd(): void
    {
        $this->ended->failingSends = 1;
        $claimed = new BuildClaimedTask('alpha', 7, 2, $this->claimedAt());

        $thrown = $this->failureOf($this->handler(new InMemoryLedger()), $claimed);

        self::assertInstanceOf(UnrecoverableExceptionInterface::class, $thrown);
        self::assertSame('The build of issue 7 of project "alpha" in slot 2 ended, but the release of its slot could not be queued: The transport refused the send.', $thrown->getMessage());
        self::assertSame(BuildEnd::Pushed, $thrown->unreleased);
        self::assertTrue(new FinishedClaims($this->finishedClaims, new MockClock())->finished($claimed));
    }

    // Forced order: the worker dies after the mark and before Messenger's failure event, so nothing but the handler's own release can free the slot.
    #[TestWith(['acme/alpha', 3, BuildEnd::Failed])]
    #[TestWith(['acme/beta', null, BuildEnd::NotStarted])]
    public function testAStoppedBuildHasQueuedItsReleaseBeforeItsMarkSoAWorkerDyingAfterTheMarkLeavesNoHeldSlot(string $remote, ?int $stepsKept, BuildEnd $end): void
    {
        $this->remoteCheckedAgainst = $remote;
        $claimed = new BuildClaimedTask('alpha', 7, 2, $this->claimedAt());
        $finished = new FinishedClaims($this->finishedClaims, new MockClock());
        $this->ended->duringTheSend = static fn () => self::assertFalse($finished->finished($claimed));
        $handler = $this->handler(null === $stepsKept ? new InMemoryLedger() : new InMemoryLedger($stepsKept));

        $thrown = $this->failureOf($handler, $claimed);
        self::assertTrue($finished->finished($claimed));
        $handler($claimed);

        self::assertNull($thrown->unreleased);
        self::assertEquals([[new SlotClaim('alpha', 7, 2, $this->claimedAt()), $end]], $this->ended->releases);
    }

    #[TestWith(['acme/alpha', 3, BuildEnd::Failed])]
    #[TestWith(['acme/beta', null, BuildEnd::NotStarted])]
    public function testAStoppedBuildWhoseReleaseIsNotQueuedNamesBothFailuresAndKeepsItsEnd(string $remote, ?int $stepsKept, BuildEnd $end): void
    {
        $this->remoteCheckedAgainst = $remote;
        $this->ended->failingSends = 1;
        $claimed = new BuildClaimedTask('alpha', 7, 2, $this->claimedAt());

        $thrown = $this->failureOf($this->handler(null === $stepsKept ? new InMemoryLedger() : new InMemoryLedger($stepsKept)), $claimed);

        self::assertStringStartsWith('The build of issue 7 of project "alpha" in slot 2 stopped: ', $thrown->getMessage());
        self::assertStringEndsWith('; the release of its slot could not be queued: The transport refused the send.', $thrown->getMessage());
        self::assertSame($end, $thrown->unreleased);
        self::assertTrue(new FinishedClaims($this->finishedClaims, new MockClock())->finished($claimed));
    }

    // Forced order: a copy fails for good while no build runs, and another delivery comes in before a worker handled the queued release, so the slot still holds the claim.
    public function testADeliveryAfterAFailedCopyReleasedTheSlotBuildsNothing(): void
    {
        $claimed = new BuildClaimedTask('alpha', 7, 2, $this->claimedAt());
        $ledger = new InMemoryLedger();
        $listener = new ReleaseSlotOfFailedBuild($this->ended, new FinishedClaims($this->finishedClaims, new MockClock()), $this->locks, $this->log);

        $listener(new WorkerMessageFailedEvent(new Envelope($claimed), 'async', new RuntimeException('The database went away.')));
        $this->handler($ledger)($claimed);

        self::assertSame([], $ledger->payloads());
        self::assertSame([], $this->clonedInto);
        self::assertEquals([[new SlotClaim('alpha', 7, 2, $this->claimedAt()), BuildEnd::NotStarted]], $this->ended->releases);
    }

    // Forced order, because the failure of a worker without the setting may be handled only after another worker's delivery built the task and marked the claim.
    /**
     * @param array<string, string> $images
     */
    #[TestWith([null, ['alpha' => 'intakt-job/alpha:review']])]
    #[TestWith(['acme/alpha', []])]
    public function testADelayedFailureOfAMissingSettingReleasesNothingAfterAnotherDeliveryBuiltTheTask(?string $repository, array $images): void
    {
        $claimed = new BuildClaimedTask('alpha', 7, 2, $this->claimedAt());
        $configured = $this->handler(new InMemoryLedger());
        $this->configuredRepository = $repository;
        $this->images = $images;
        $delayed = $this->missingSettingOf($this->handler(new InMemoryLedger()), $claimed);
        $listener = new ReleaseSlotOfFailedBuild($this->ended, new FinishedClaims($this->finishedClaims, new MockClock()), $this->locks, $this->log);

        $configured($claimed);
        $listener(new WorkerMessageFailedEvent(new Envelope($claimed), 'async', new HandlerFailedException(new Envelope($claimed), [$delayed])));

        self::assertEquals([[new SlotClaim('alpha', 7, 2, $this->claimedAt()), BuildEnd::Pushed]], $this->ended->releases);
    }

    public function testABuildWhosePushRemoteIsRefusedIsMarkedFinishedAndFailsForGoodWithoutAStep(): void
    {
        $this->remoteCheckedAgainst = 'acme/beta';
        $claimed = new BuildClaimedTask('alpha', 7, 2, $this->claimedAt());
        $ledger = new InMemoryLedger();

        $thrown = $this->failureOf($this->handler($ledger), $claimed);

        self::assertStringStartsWith('The build of issue 7 of project "alpha" in slot 2 stopped: ', $thrown->getMessage());
        self::assertSame([], $ledger->payloads());
        self::assertTrue(new FinishedClaims($this->finishedClaims, new MockClock())->finished($claimed));
    }

    public function testAClaimedTaskRecordsTheSameStepsInTheLedgerAsABuildStartedByHand(): void
    {
        $ledger = new InMemoryLedger();

        $this->handler($ledger)(new BuildClaimedTask('alpha', 7, 2, $this->claimedAt()));

        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push', 'pull_request'], array_column($ledger->payloads(), 'step'));
        self::assertSame(array_fill(0, 8, 'passed'), array_column($ledger->payloads(), 'outcome'));
    }

    public function testAClaimedTaskIsBuiltFromTheProjectsGitHubRepositoryInItsJobImageOnTheIssuesBranch(): void
    {
        $this->handler(new InMemoryLedger())(new BuildClaimedTask('alpha', 7, 2, $this->claimedAt()));

        self::assertSame(['https://github.com/acme/alpha'], $this->mirroredFrom);
        [$branch, $folder] = $this->clonedInto[0] ?? ['', ''];
        self::assertSame('intakt/issue-7', $branch);
        self::assertMatchesRegularExpression('#^'.preg_quote($this->folder, '#').'/builds/slot-2-issue-7-[0-9a-f]{12}$#', $folder);
        self::assertSame(['intakt-job/alpha:review'], $this->jobImages->getArrayCopy());
    }

    public function testTwoBuildsOfOneTaskInOneSlotCloneIntoTwoNewFolders(): void
    {
        $handler = $this->handler(new InMemoryLedger());

        $handler(new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));
        // A later claim of the same task in the same slot, so it is a build of its own and not a copy of the first.
        $handler(new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()->modify('+1 hour')));

        self::assertCount(2, array_unique(array_column($this->clonedInto, 1)));
    }

    public function testTheCloneFolderIsRemovedOnceTheRunEnds(): void
    {
        $this->handler(new InMemoryLedger())(new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));

        self::assertCount(1, $this->clonedInto);
        self::assertDirectoryDoesNotExist($this->clonedInto[0][1]);
    }

    public function testABuildWhoseCloneFolderCannotBeRemovedStaysFinished(): void
    {
        $this->files = new class extends Filesystem {
            /**
             * @param iterable<mixed>|string $files
             */
            #[Override]
            public function remove(string|iterable $files): void
            {
                throw new IOException('Permission denied');
            }
        };
        $claimed = new BuildClaimedTask('alpha', 7, 1, $this->claimedAt());
        $ledger = new InMemoryLedger();
        $handler = $this->handler($ledger);

        $handler($claimed);
        $steps = count($ledger->payloads());
        $handler($claimed);

        self::assertSame($steps, count($ledger->payloads()));
        self::assertContains('warning', array_column($this->log->cleanLogs(), 0));
    }

    public function testTheFinishedMarkIsWrittenBeforeTheCloneIsRemoved(): void
    {
        $this->files = new class($this->finishedClaims) extends Filesystem {
            public mixed $marksAtRemoval = null;

            public function __construct(
                private readonly Connection $db,
            ) {
            }

            /**
             * @param iterable<mixed>|string $files
             */
            #[Override]
            public function remove(string|iterable $files): void
            {
                $this->marksAtRemoval = $this->db->fetchOne('SELECT COUNT(*) FROM '.FinishedBuildClaim::TABLE);
            }
        };
        $files = $this->files;
        $ledger = new InMemoryLedger();

        $this->handler($ledger)(new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));

        self::assertContains('pull_request', array_column($ledger->payloads(), 'step'));
        self::assertEquals(1, $files->marksAtRemoval);
    }

    public function testAnIssueChangedAfterItsClaimCheckIsNotBuiltAndComesBack(): void
    {
        $this->standings = [new DateTimeImmutable('2026-11-09T10:00:00Z')];
        $claimed = new BuildClaimedTask('alpha', 7, 1, $this->claimedAt());
        $ledger = new InMemoryLedger();
        $handler = $this->handler($ledger);

        try {
            $handler($claimed);
            self::fail('A revision nobody vouched for was built.');
        } catch (IssueRevisionChanged $comesBack) {
            self::assertInstanceOf(RecoverableExceptionInterface::class, $comesBack);
        }

        self::assertSame([], $ledger->payloads());
        self::assertFalse(new FinishedClaims($this->finishedClaims, new MockClock())->finished($claimed));

        // The retry's check vouches for the new revision, so it is built.
        $this->standings = [null];
        $handler($claimed);
        self::assertContains('build_job', array_column($ledger->payloads(), 'step'));
    }

    public function testTheCloneFolderIsRemovedWhenAStepStopsTheRun(): void
    {
        // Three steps recorded (task, mirror, clone), so the clone exists when the fourth is refused.
        $this->failureOf($this->handler(new InMemoryLedger(3)), new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));

        self::assertCount(1, $this->clonedInto);
        self::assertDirectoryDoesNotExist($this->clonedInto[0][1]);
    }

    public function testABuildWhoseFailureCannotBeClassifiedIsMarkedAndItsCloneRemoved(): void
    {
        $ledger = new InMemoryLedger(3);
        $reads = 0;
        $stepsRead = self::createStub(Ledger::class);
        $stepsRead->method('readOfKindsMentioning')->willReturnCallback(static function (Mentions $texts, LedgerEventKind ...$kinds) use (&$reads, $ledger): RecordedEvents {
            if (2 === ++$reads) {
                throw new RuntimeException('Ledger read failed');
            }

            return $ledger->readOfKindsMentioning($texts, ...$kinds);
        });
        $claimed = new BuildClaimedTask('alpha', 7, 1, $this->claimedAt());

        $thrown = $this->failureOf($this->handler($ledger, $stepsRead), $claimed);

        self::assertInstanceOf(UnrecoverableExceptionInterface::class, $thrown);
        self::assertStringContainsString('Ledger read failed', $thrown->getMessage());
        self::assertCount(1, $this->clonedInto);
        self::assertDirectoryDoesNotExist($this->clonedInto[0][1]);
        self::assertTrue(new FinishedClaims($this->finishedClaims, new MockClock())->finished($claimed));
    }

    public function testACopyHandedOutAgainWhileTheBuildStillRunsComesBackLaterWithoutAStep(): void
    {
        $claimed = new BuildClaimedTask('alpha', 7, 1, $this->claimedAt());
        $running = $this->locks->createLock(BuildClaimedTaskHandler::runLockKeyOf($claimed), ttl: null);
        self::assertTrue($running->acquire());
        $ledger = new InMemoryLedger();

        try {
            $this->handler($ledger)($claimed);
            self::fail('The copy was acknowledged as done.');
        } catch (ClaimedBuildStillRunning $comesBack) {
            self::assertInstanceOf(RecoverableExceptionInterface::class, $comesBack);
            self::assertSame(ClaimedBuildStillRunning::RETRY_DELAY_MILLISECONDS, $comesBack->getRetryDelay());
        }

        self::assertSame([], $ledger->payloads());
        self::assertSame([], $this->clonedInto);
    }

    public function testACopyHandedOutAfterTheBuildRanBuildsNothing(): void
    {
        $claimed = new BuildClaimedTask('alpha', 7, 1, $this->claimedAt());
        $ledger = new InMemoryLedger();
        $handler = $this->handler($ledger);

        $handler($claimed);
        $handler($claimed);

        self::assertCount(1, $this->clonedInto);
        self::assertSame(['build_job'], array_values(array_filter(array_column($ledger->payloads(), 'step'), static fn (mixed $step): bool => 'build_job' === $step)));
        self::assertSame(['info'], array_column($this->log->cleanLogs(), 0));
    }

    public function testATaskWhoseWorkerDiedIsBuiltOnceByTheCopyThatComesBack(): void
    {
        $claimed = new BuildClaimedTask('alpha', 7, 1, $this->claimedAt());
        $dying = $this->locks->createLock(BuildClaimedTaskHandler::runLockKeyOf($claimed), ttl: null);
        self::assertTrue($dying->acquire());
        $ledger = new InMemoryLedger();
        $handler = $this->handler($ledger);

        try {
            $handler($claimed);
        } catch (ClaimedBuildStillRunning) {
        }

        $dying->release();
        $handler($claimed);
        $handler($claimed);

        self::assertCount(1, $this->clonedInto);
        self::assertSame(['build_job'], array_values(array_filter(array_column($ledger->payloads(), 'step'), static fn (mixed $step): bool => 'build_job' === $step)));
        self::assertSame(['info'], array_column($this->log->cleanLogs(), 0));
    }

    public function testAClaimReleasedBeforeItsBuildIsDeliveredBuildsNothing(): void
    {
        $this->standings = [ClaimStanding::Released];
        $ledger = new InMemoryLedger();

        $this->handler($ledger)(new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));

        self::assertSame([], $ledger->payloads());
        self::assertSame([], $this->clonedInto);
        self::assertSame(['Slot {slot} no longer holds this claim of issue {issue} of project "{project}", so its queued build is not started.'], array_column($this->log->cleanLogs(), 1));
    }

    public function testAClaimReleasedWhileItsBuildIsSetUpBuildsNothing(): void
    {
        $this->standings = [null, ClaimStanding::Released];
        $ledger = new InMemoryLedger();

        $this->handler($ledger)(new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));

        self::assertSame([], $ledger->payloads());
        self::assertSame([], $this->clonedInto);
    }

    public function testAClaimReleasedDuringTheFirstLedgerReadBuildsNothing(): void
    {
        $ledger = new InMemoryLedger();
        $stepsRead = self::createStub(Ledger::class);
        $stepsRead->method('readOfKindsMentioning')->willReturnCallback(function (Mentions $texts, LedgerEventKind ...$kinds) use ($ledger): RecordedEvents {
            $this->standings = [ClaimStanding::Released];

            return $ledger->readOfKindsMentioning($texts, ...$kinds);
        });
        $claimed = new BuildClaimedTask('alpha', 7, 1, $this->claimedAt());

        $this->handler($ledger, $stepsRead)($claimed);

        self::assertSame([], $ledger->payloads());
        self::assertFalse(new FinishedClaims($this->finishedClaims, new MockClock())->finished($claimed));
    }

    public function testATaskTheWorkSourceNoLongerListsBuildsNothing(): void
    {
        $this->standings = [ClaimStanding::NoLongerEligible];
        $ledger = new InMemoryLedger();

        $this->handler($ledger)(new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));

        self::assertSame([], $ledger->payloads());
        self::assertSame(['Issue {issue} of project "{project}" is no longer eligible (not listed, or its author or last editor lost write access), so its build is not started; slot {slot} stays held.'], array_column($this->log->cleanLogs(), 1));
    }

    public function testAClaimOfAShortListingComesBackLaterWithoutAStep(): void
    {
        $this->standings = [ClaimStanding::Unread];
        $ledger = new InMemoryLedger();

        $this->expectException(ClaimedTaskListingShort::class);

        try {
            $this->handler($ledger)(new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));
        } finally {
            self::assertSame([], $ledger->payloads());
        }
    }

    // A new handler on the same database, because a deploy or cache:clear starts every worker with empty cache pools.
    public function testACopyHandedOutAfterADeployBuildsNothing(): void
    {
        $claimed = new BuildClaimedTask('alpha', 7, 1, $this->claimedAt());
        $ledger = new InMemoryLedger();

        $this->handler($ledger)($claimed);
        $this->handler($ledger)($claimed);

        self::assertCount(1, $this->clonedInto);
    }

    public function testABuildThatFailedBeforeItsFirstStepIsBuiltByTheRetry(): void
    {
        $this->firstReadFails = true;
        $claimed = new BuildClaimedTask('alpha', 7, 1, $this->claimedAt());
        $ledger = new InMemoryLedger();
        $handler = $this->handler($ledger);

        try {
            $handler($claimed);
            self::fail('The first delivery did not fail.');
        } catch (RuntimeException $failure) {
            self::assertSame('Transient local read failure', $failure->getMessage());
        }

        self::assertCount(0, $ledger->payloads());
        $handler($claimed);

        self::assertSame(2, $this->reads);
        self::assertSame(['build_job'], array_values(array_filter(array_column($ledger->payloads(), 'step'), static fn (mixed $step): bool => 'build_job' === $step)));
    }

    public function testTheLockOfOneTaskLeavesAnotherProjectsTaskOfTheSameNumberFree(): void
    {
        $running = $this->locks->createLock(BuildClaimedTaskHandler::runLockKeyOf(new BuildClaimedTask('beta', 7, 1, $this->claimedAt())), ttl: null);
        self::assertTrue($running->acquire());

        $this->handler(new InMemoryLedger())(new BuildClaimedTask('alpha', 7, 2, $this->claimedAt()));

        self::assertCount(1, $this->clonedInto);
    }

    public function testAProjectWithoutAGitHubRepositoryFailsForGoodBeforeAnyStep(): void
    {
        $this->configuredRepository = null;
        $ledger = new InMemoryLedger();

        $thrown = $this->missingSettingOf($this->handler($ledger), new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));

        self::assertInstanceOf(UnrecoverableExceptionInterface::class, $thrown);
        self::assertSame('The build of issue 7 of project "alpha" in slot 1 did not start: the project has no github entry in its watch section, so the build has no remote.', $thrown->getMessage());
        self::assertSame([], $ledger->payloads());
    }

    public function testAProjectWithoutAJobImageFailsForGoodBeforeAnyStep(): void
    {
        $this->images = ['beta' => 'intakt-job/beta:review'];
        $ledger = new InMemoryLedger();

        $thrown = $this->missingSettingOf($this->handler($ledger), new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));

        self::assertInstanceOf(UnrecoverableExceptionInterface::class, $thrown);
        self::assertStringContainsString('did not start: the project has no job image; give it a review_job section with an image.', $thrown->getMessage());
        self::assertSame([], $ledger->payloads());
    }

    // Forced order: the ledger refuses the first append, so no step is recorded and the retry, with the ledger back, builds the task.
    public function testAFirstStepTheLedgerDidNotRecordIsBuiltByTheRetryAndFreesTheTasksLock(): void
    {
        $claimed = new BuildClaimedTask('alpha', 7, 1, $this->claimedAt());

        try {
            $this->handler(new InMemoryLedger(0))($claimed);
            self::fail('The refused first step did not fail.');
        } catch (BuildStepNotRecorded) {
        }

        $free = $this->locks->createLock(BuildClaimedTaskHandler::runLockKeyOf($claimed));
        self::assertTrue($free->acquire());
        $free->release();
        $ledger = new InMemoryLedger();
        $this->handler($ledger)($claimed);

        self::assertSame(['build_job'], array_values(array_filter(array_column($ledger->payloads(), 'step'), static fn (mixed $step): bool => 'build_job' === $step)));
    }

    // A refused write of the finished mark fails for good, so the queue never hands the ran build out again.
    public function testABuildWhoseFinishedMarkIsNotWrittenFailsForGood(): void
    {
        $this->finishedClaims->executeStatement(sprintf("CREATE TRIGGER refuse_mark BEFORE INSERT ON %s BEGIN SELECT RAISE(FAIL, 'disk full'); END", FinishedBuildClaim::TABLE));
        $ledger = new InMemoryLedger();

        $thrown = $this->failureOf($this->handler($ledger), new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));

        self::assertInstanceOf(UnrecoverableExceptionInterface::class, $thrown);
        self::assertStringStartsWith('The build of issue 7 of project "alpha" in slot 1 ran, but its end could not be recorded, so it is not retried:', $thrown->getMessage());
        self::assertContains('build_job', array_column($ledger->payloads(), 'step'));
        self::assertNull($thrown->unreleased);
        self::assertCount(1, $this->ended->releases);
    }

    public function testACrashedBuildWhoseFinishedMarkIsNotWrittenNamesBothFailuresAndIsReleasedOnce(): void
    {
        $this->finishedClaims->executeStatement(sprintf("CREATE TRIGGER refuse_mark BEFORE INSERT ON %s BEGIN SELECT RAISE(FAIL, 'disk full'); END", FinishedBuildClaim::TABLE));

        $thrown = $this->failureOf($this->handler(new InMemoryLedger(3)), new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));

        self::assertStringStartsWith('The build of issue 7 of project "alpha" in slot 1 stopped: ', $thrown->getMessage());
        self::assertStringContainsString(', but its end could not be recorded, so it is not retried:', $thrown->getMessage());
        self::assertNull($thrown->unreleased);
        self::assertSame([BuildEnd::Failed], array_column($this->ended->releases, 1));
    }

    public function testTheBuildMarksItsExactClaimRunningWhileItRunsAndFreesItAfter(): void
    {
        $claimed = new BuildClaimedTask('alpha', 7, 1, $this->claimedAt());
        $own = new SlotClaim('alpha', 7, 1, $this->claimedAt());
        $this->probedWhileCloned = [$own, new SlotClaim('alpha', 7, 1, $this->claimedAt()->modify('+1 microsecond')), new SlotClaim('alpha', 7, 2, $this->claimedAt())];

        $this->handler(new InMemoryLedger())($claimed);

        self::assertSame([true, false, false], $this->runningWhileCloned);
        self::assertFalse(new ClaimRunLock($this->locks)->isRunning($own));
    }

    public function testABuildThatFailsAfterAStepFreesItsClaimsMarker(): void
    {
        $own = new SlotClaim('alpha', 7, 1, $this->claimedAt());
        $this->probedWhileCloned = [$own];

        $this->failureOf($this->handler(new InMemoryLedger(3)), new BuildClaimedTask('alpha', 7, 1, $this->claimedAt()));

        self::assertSame([true], $this->runningWhileCloned);
        self::assertFalse(new ClaimRunLock($this->locks)->isRunning($own));
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-build-claimed-task-'.bin2hex(random_bytes(6));
        $this->files = new Filesystem();
        new Filesystem()->dumpFile($this->folder.'/output/'.RunBuildJob::BUNDLE, 'BUNDLE');
        new Filesystem()->dumpFile($this->folder.'/output/'.RunBuildJob::PULL_REQUEST_TEXT, "feat: task 7\n");
        $this->locks = new LockFactory(new InMemoryStore());
        $this->finishedClaims = ParkedTaskTable::inMemory();
        $this->finishedClaims->executeStatement(sprintf('CREATE TABLE %s (claim VARCHAR(64) NOT NULL, finished_at DATETIME NOT NULL, PRIMARY KEY (claim))', FinishedBuildClaim::TABLE));
        $this->log = new BufferingLogger();
        $this->jobImages = new ArrayObject();
        $this->ended = new RecordingEndedBuilds();
        $this->issue = Issues::task(7);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function missingSettingOf(BuildClaimedTaskHandler $handler, BuildClaimedTask $claimed): ClaimedProjectNotConfigured
    {
        try {
            $handler($claimed);
        } catch (ClaimedProjectNotConfigured $failure) {
            return $failure;
        }

        self::fail('The handler did not miss a setting.');
    }

    private function failureOf(BuildClaimedTaskHandler $handler, BuildClaimedTask $claimed): ClaimedTaskNotBuilt
    {
        try {
            $handler($claimed);
        } catch (ClaimedTaskNotBuilt $failure) {
            return $failure;
        }

        self::fail('The handler did not fail.');
    }

    private function handler(InMemoryLedger $ledger, ?Ledger $stepsRead = null): BuildClaimedTaskHandler
    {
        $repositories = self::createStub(ConfiguredRepositories::class);
        $repositories->method('nameOf')->willReturn($this->configuredRepository);

        $claims = self::createStub(HeldClaims::class);
        $claims->method('standingOf')->willReturnCallback(function (): ClaimStanding|DateTimeImmutable {
            $standing = 1 < count($this->standings) ? array_shift($this->standings) : $this->standings[0];

            return $standing ?? new DateTimeImmutable('2026-11-10T10:00:00Z');
        });

        return new BuildClaimedTaskHandler($this->buildTask($ledger), $repositories, $this->images, $this->folder.'/builds', $this->locks, $this->log, $claims, new FinishedClaims($this->finishedClaims, new MockClock()), new NewestBuildStep($stepsRead ?? $ledger), new ClaimRunLock($this->locks), $this->ended, $this->files);
    }

    private function claimedAt(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-07T10:00:00Z');
    }

    // The same parts as BuildTaskCommandTest's, with a checkout and a job runner that keep what they were given.
    private function buildTask(InMemoryLedger $ledger): BuildTask
    {
        $checkout = $this->recordingCheckout();
        $routing = self::createStub(BuildRouting::class);
        $routing->method('tierFor')->willReturn(new TierChoice(Tier::Standard, TierReason::Default));
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('resolve')->willReturn(new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'));
        $builds = new RunBuildJob($tiers, new DeveloperPrompt(new Fence(), new PromptCut(new Fence())), $this->imageRecordingRunner(), new PhpGate(), new GatesAtOnce(12, 1), 1500, new Filesystem(), self::SCRIPT, self::PRECHECK, $this->folder.'/prompts', new RecordedBuildStops(), new BuildLimits(1, 1, 1, 1, 3000), new IsolatedSessionLog(__DIR__.'/../../../../../vendor/autoload.php'), new BuildJobObserver(new MockClock(), new BundleTrees(new HardenedGit(), new Filesystem(), new ChangedFiles(), new StrippedBlobs(), new GitStream())), new BuildStopRule(new MockClock()), new BuildLoginFile(new Filesystem(), new MockClock(), $this->folder.'/prompts'));
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new AcceptedHandBack(null, str_repeat('a', 40), 0));
        $checkJobs = self::createStub(CheckJobs::class);
        $checkJobs->method('run')->willReturn(new CheckJobOutcome(CheckVerdict::Passed, log: "ok\n"));
        $files = new HandBackFile($checkout, new Filesystem(), $this->folder.'/hand-backs');
        $branches = self::createStub(BranchPush::class);
        $branches->method('push')->willReturn(new PushedBranch(str_repeat('b', 40), 'refs/heads/main', changeRecords: 0));
        $branches->method('openChange')->willReturn(new ChangeId('https://github.com/acme/alpha/pull/1'));
        $parked = new ParkedTasks(ParkedTaskTable::inMemory(), $ledger, self::createStub(ManagerRegistry::class), new MockClock());
        $texts = self::createStub(PullRequestTextRound::class);
        $texts->method('route')->willReturn(new PullRequestTextOutcome(PullRequestTextVerdict::Passed, 0, new MissingEvidenceItems(), 0));
        $mirror = self::createStub(BuildCheckout::class);
        $mirror->method('mirrorOf')->willReturn($this->folder);
        $umbrellas = self::createStub(SplitUmbrellas::class);
        $umbrellas->method('of')->willReturn(new UmbrellaTasks());
        $steps = new ReadBackLedger($ledger);
        $forge = self::createStub(OpenChanges::class);
        $forge->method('listOpen')->willReturn(OpenChangeListing::listed([], null));
        $checkedAgainst = self::createStub(ConfiguredRepositories::class);
        $checkedAgainst->method('nameOf')->willReturn($this->remoteCheckedAgainst);
        $issues = self::createStub(IssueReads::class);
        $issues->method('readOpen')->willReturnCallback(fn (): ListedIssue => 1 === ++$this->reads && $this->firstReadFails ? throw new RuntimeException('Transient local read failure') : $this->issue);
        $admission = new TaskAdmission($issues, $umbrellas, new OpenPullRequestOfTask($steps, $forge));

        return new BuildTask($admission, $checkout, $routing, $builds, new HandBackCheck($checkout, $checks, $files, new BuildChangeSize(new HardenedGit(), __DIR__.'/../../Fixtures/size-within-target.sh')), new PrePushCheck($checkJobs, $files, new NoRegressionTests(), new NullLogger()), new PullRequestTextCheck($mirror, $texts), new PushStep($branches, $checkout), $parked, new PullRequestStep($branches, $checkout), $steps, new PushRemoteCheck($checkedAgainst), new LockFactory(new InMemoryStore()), new EarlierBuildJobs($steps), new FileBuildRemainder(self::createStub(TaskParts::class)), new OneLogin());
    }

    private function recordingCheckout(): BuildCheckout
    {
        $checkout = self::createStub(BuildCheckout::class);
        $checkout->method('updateMirror')->willReturnCallback(function (string $project, string $remote): void {
            $this->mirroredFrom[] = $remote;
        });
        $checkout->method('makeClone')->willReturnCallback(function (string $project, string|BranchHead $branch, string $directory): void {
            if ($this->cloneFails) {
                throw BuildCheckoutFailed::because(new RuntimeException('The remote hung up.'));
            }

            $this->clonedInto[] = [$branch instanceof BranchHead ? $branch->branch : $branch, $directory];
            $this->runningWhileCloned = array_map(fn (SlotClaim $claim): bool => new ClaimRunLock($this->locks)->isRunning($claim), $this->probedWhileCloned);
            new Filesystem()->mkdir($directory);
        });

        return $checkout;
    }

    private function imageRecordingRunner(): JobRunner
    {
        return new readonly class(new ScriptedJobRunner($this->folder.'/output'), $this->jobImages) implements JobRunner {
            /**
             * @param ArrayObject<int, string> $images
             */
            public function __construct(
                private ScriptedJobRunner $scripted,
                private ArrayObject $images,
            ) {
            }

            #[Override]
            public function run(JobSpec $spec, ?JobWatcher $watcher = null): JobResult
            {
                $this->images[] = $spec->image;

                return $this->scripted->run($spec, $watcher);
            }
        };
    }
}
