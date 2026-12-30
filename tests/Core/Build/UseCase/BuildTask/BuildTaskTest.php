<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\CodexSignIn;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\NoAccountEnabled;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierNotMapped;
use Intakt\Core\Ai\Contract\TierProviderDisabled;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\WeeklyBuildShares;
use Intakt\Core\Budget\Contract\WeeklyUseMeter;
use Intakt\Core\Budget\Contract\WeeklyUseStart;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Build\Contract\BuildBrief;
use Intakt\Core\Build\Contract\BuildFacts;
use Intakt\Core\Build\Contract\BuildRouting;
use Intakt\Core\Build\Contract\BuildRoutingNotConfigured;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\Decisions;
use Intakt\Core\Build\Contract\FailedCheck;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Contract\SplitUmbrellas;
use Intakt\Core\Build\Contract\TaskKind;
use Intakt\Core\Build\Contract\TierChoice;
use Intakt\Core\Build\Contract\UmbrellaTasks;
use Intakt\Core\Build\Domain\BugPart;
use Intakt\Core\Build\Domain\BugReport;
use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\BuildStopRule;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\DeveloperPrompt;
use Intakt\Core\Build\Domain\GatesAtOnce;
use Intakt\Core\Build\Domain\GatesByDefault;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Core\Build\Domain\ModelRouting;
use Intakt\Core\Build\Domain\ParkedTaskRecord;
use Intakt\Core\Build\Domain\QuestionRefused;
use Intakt\Core\Build\Domain\ReadableLines;
use Intakt\Core\Build\Domain\RegressionEvidence;
use Intakt\Core\Build\Domain\RoutingRules;
use Intakt\Core\Build\Domain\SessionLog;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\UsageReading;
use Intakt\Core\Build\Infrastructure\ConfiguredBuildRouting;
use Intakt\Core\Build\UseCase\BuildTask\AcceptedChange;
use Intakt\Core\Build\UseCase\BuildTask\AskedQuestion;
use Intakt\Core\Build\UseCase\BuildTask\BuildChangeSize;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\BuildStepNotRecorded;
use Intakt\Core\Build\UseCase\BuildTask\BuildTask;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskOutcome;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\ContinuationTiers;
use Intakt\Core\Build\UseCase\BuildTask\ContinuedBuildJob;
use Intakt\Core\Build\UseCase\BuildTask\EarlierBuildJobs;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
use Intakt\Core\Build\UseCase\BuildTask\FileBuildRemainder;
use Intakt\Core\Build\UseCase\BuildTask\HandBackCheck;
use Intakt\Core\Build\UseCase\BuildTask\HandBackFile;
use Intakt\Core\Build\UseCase\BuildTask\LockedTaskRuns;
use Intakt\Core\Build\UseCase\BuildTask\OpenPullRequestOfTask;
use Intakt\Core\Build\UseCase\BuildTask\ParkedTaskNotCleared;
use Intakt\Core\Build\UseCase\BuildTask\ParkedTasks;
use Intakt\Core\Build\UseCase\BuildTask\PrePushCheck;
use Intakt\Core\Build\UseCase\BuildTask\PrePushResult;
use Intakt\Core\Build\UseCase\BuildTask\PullRequestStep;
use Intakt\Core\Build\UseCase\BuildTask\PullRequestTextCheck;
use Intakt\Core\Build\UseCase\BuildTask\PushRemoteCheck;
use Intakt\Core\Build\UseCase\BuildTask\PushRemoteRefused;
use Intakt\Core\Build\UseCase\BuildTask\PushStep;
use Intakt\Core\Build\UseCase\BuildTask\StoppedWork;
use Intakt\Core\Build\UseCase\BuildTask\TaskAdmission;
use Intakt\Core\Build\UseCase\BuildTask\TaskNotParked;
use Intakt\Core\Build\UseCase\BuildTask\TaskRunMarker;
use Intakt\Core\Build\UseCase\BuildTask\WeeklyShareOfBuild;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobEndFailed;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobObserver;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Build\UseCase\RunBuildJob\BundleTrees;
use Intakt\Core\Build\UseCase\RunBuildJob\ChangedFiles;
use Intakt\Core\Build\UseCase\RunBuildJob\CloneHead;
use Intakt\Core\Build\UseCase\RunBuildJob\IsolatedSessionLog;
use Intakt\Core\Build\UseCase\RunBuildJob\RecordedBuildStops;
use Intakt\Core\Build\UseCase\RunBuildJob\RejectedBuildLogin;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\StrippedBlobs;
use Intakt\Core\Build\UseCase\RunBuildJob\UnsupportedBuildProvider;
use Intakt\Core\Disk\Contract\DiskHold;
use Intakt\Core\Disk\Contract\DiskSpace;
use Intakt\Core\Disk\Contract\FreeSpaceUnreadable;
use Intakt\Core\Disk\Contract\NearestFolder;
use Intakt\Core\Disk\Infrastructure\FlooredDiskSpace;
use Intakt\Core\Disk\Infrastructure\FreeSpaceReader;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BranchPushRequest;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\GitStream;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\NetworkGit;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\Git\Contract\RefusedPush;
use Intakt\Core\Git\Domain\CommitObject;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\Domain\TaskBranch;
use Intakt\Core\Git\Infrastructure\GitBuildCheckout;
use Intakt\Core\Git\UseCase\MakeBuildClone\BuildCloneNotMade;
use Intakt\Core\Git\UseCase\MakeBuildClone\MakeBuildClone;
use Intakt\Core\Git\UseCase\PushBranch\BranchGit;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\PushBranch;
use Intakt\Core\Git\UseCase\PushBranch\PushRecords;
use Intakt\Core\Git\UseCase\PushBranch\SignedCommits;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Core\Git\UseCase\TakeCheckedHead\TakeCheckedHead;
use Intakt\Core\Git\UseCase\UpdateMirror\MirrorNotUpdated;
use Intakt\Core\Git\UseCase\UpdateMirror\UpdateMirror;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\HandBack\Contract\CheckJob;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\FailedPullRequestText;
use Intakt\Core\HandBack\Contract\HandBack;
use Intakt\Core\HandBack\Contract\HandBackNotChecked;
use Intakt\Core\HandBack\Contract\HandBackRefusal;
use Intakt\Core\HandBack\Contract\MissingEvidenceItems;
use Intakt\Core\HandBack\Contract\PullRequestTextOutcome;
use Intakt\Core\HandBack\Contract\PullRequestTextRoute;
use Intakt\Core\HandBack\Contract\PullRequestTextTask;
use Intakt\Core\HandBack\Contract\PullRequestTextVerdict;
use Intakt\Core\HandBack\Contract\RefusedHandBack;
use Intakt\Core\HandBack\Contract\RegressionRun;
use Intakt\Core\HandBack\Contract\RegressionRuns;
use Intakt\Core\HandBack\Contract\RegressionTests;
use Intakt\Core\HandBack\Domain\AttributionLines;
use Intakt\Core\HandBack\Domain\BundleHeader;
use Intakt\Core\HandBack\Domain\CodeSpans;
use Intakt\Core\HandBack\Domain\EvidenceItems;
use Intakt\Core\HandBack\Domain\FencedBlock;
use Intakt\Core\HandBack\Domain\HiddenBlockOpeners;
use Intakt\Core\HandBack\Domain\MarkdownPart;
use Intakt\Core\HandBack\Domain\MarkdownText;
use Intakt\Core\HandBack\Domain\OpenListItems;
use Intakt\Core\HandBack\Domain\ParagraphEnd;
use Intakt\Core\HandBack\Domain\PullRequestTextRule;
use Intakt\Core\HandBack\Infrastructure\DependencySnapshots;
use Intakt\Core\HandBack\Infrastructure\StoredCheckResults;
use Intakt\Core\HandBack\UseCase\CheckHandBack\BundleFile;
use Intakt\Core\HandBack\UseCase\CheckHandBack\BundleSecretScan;
use Intakt\Core\HandBack\UseCase\CheckHandBack\CheckHandBack;
use Intakt\Core\HandBack\UseCase\CheckHandBack\GivenHistory;
use Intakt\Core\HandBack\UseCase\CheckHandBack\IncomingObjects;
use Intakt\Core\HandBack\UseCase\CheckHandBack\RepositoryGit;
use Intakt\Core\HandBack\UseCase\CheckHandBack\StrippedCommits;
use Intakt\Core\HandBack\UseCase\CheckPullRequestText\PullRequestTextRoutes;
use Intakt\Core\HandBack\UseCase\CheckPullRequestText\RoutePullRequestText;
use Intakt\Core\HandBack\UseCase\RunCheckJob\ChangedFile;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckDependencies;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckedLockFiles;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckHeadInJob;
use Intakt\Core\HandBack\UseCase\RunCheckJob\DependencyJobs;
use Intakt\Core\HandBack\UseCase\RunCheckJob\LostContentCheck;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobRefused;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Job\Contract\VendorLimit;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\PathGlob;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\UntrustedSource;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadReview;
use Intakt\Plugin\Forge\Contract\JobCredentials;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\Forge\Contract\OpenedChange;
use Intakt\Plugin\Forge\Contract\ProposedChange;
use Intakt\Plugin\Gate\Contract\DependencyStep;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Intakt\Plugin\PhpGate\Infrastructure\PhpGate;
use Intakt\Tests\Core\Ai\Infrastructure\NoCooldowns;
use Intakt\Tests\Core\Build\CliHosts;
use Intakt\Tests\Core\Build\NeverLimitedBuilds;
use Intakt\Tests\Core\Build\OneLogin;
use Intakt\Tests\Core\Build\ParkedTaskTable;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Core\Build\ScriptedJobRunner;
use Intakt\Tests\Core\Build\UseCase\SizeTask\FiledParts;
use Intakt\Tests\Core\Disk\ControlledFreeSpaceReader;
use Intakt\Tests\Core\Git\RecordingClock;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Git\UseCase\PushBranch\ProgramOnPath;
use Intakt\Tests\Core\Git\UseCase\PushBranch\PushScenario;
use Intakt\Tests\Core\Git\UseCase\PushBranch\RecordingChangeOpening;
use Intakt\Tests\Core\HandBack\CheckJobsFor;
use Intakt\Tests\Core\HandBack\FailingLockStore;
use Intakt\Tests\Core\HandBack\RecordingLedger;
use Intakt\Tests\Core\HandBack\UnreadableLedger;
use Intakt\Tests\Core\HandBack\UnreleasableLockStore;
use Intakt\Tests\Core\Job\OutputFiles;
use Intakt\Tests\Plugin\GitHubWorkSource\Issues;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

#[CoversClass(BuildTask::class)]
#[CoversClass(ContinuedBuildJob::class)]
#[CoversClass(ContinuationTiers::class)]
#[CoversClass(StoppedWork::class)]
#[UsesClass(LockedTaskRuns::class)]
#[UsesClass(TaskRunMarker::class)]
#[UsesClass(FileBuildRemainder::class)]
#[CoversClass(TaskAdmission::class)]
#[CoversClass(OpenPullRequestOfTask::class)]
#[CoversClass(BuildTaskOutcome::class)]
#[CoversClass(BuildTaskRequest::class)]
#[CoversClass(BuildRun::class)]
#[CoversClass(EndedStep::class)]
#[UsesClass(EarlierBuildJobs::class)]
#[UsesClass(AskedQuestion::class)]
#[CoversClass(BuildStepNotRecorded::class)]
#[CoversClass(GitBuildCheckout::class)]
#[CoversClass(BuildCheckoutFailed::class)]
#[CoversClass(HandBackCheck::class)]
#[CoversClass(BuildChangeSize::class)]
#[CoversClass(HandBackFile::class)]
#[CoversClass(PrePushCheck::class)]
#[CoversClass(PullRequestTextCheck::class)]
#[UsesClass(RoutePullRequestText::class)]
#[UsesClass(PullRequestTextRoutes::class)]
#[UsesClass(PullRequestTextTask::class)]
#[UsesClass(FailedPullRequestText::class)]
#[UsesClass(PullRequestTextOutcome::class)]
#[UsesClass(MissingEvidenceItems::class)]
#[UsesClass(PullRequestTextRoute::class)]
#[UsesClass(PullRequestTextVerdict::class)]
#[UsesClass(PullRequestTextRule::class)]
#[UsesClass(EvidenceItems::class)]
#[UsesClass(MarkdownText::class)]
#[UsesClass(MarkdownPart::class)]
#[UsesClass(CodeSpans::class)]
#[UsesClass(FencedBlock::class)]
#[UsesClass(HiddenBlockOpeners::class)]
#[UsesClass(OpenListItems::class)]
#[UsesClass(ParagraphEnd::class)]
#[CoversClass(PushStep::class)]
#[CoversClass(PullRequestStep::class)]
#[UsesClass(AcceptedChange::class)]
#[UsesClass(ForgeWriteFailed::class)]
#[UsesClass(ParkedTasks::class)]
#[UsesClass(PushRemoteCheck::class)]
#[UsesClass(PushRemoteRefused::class)]
#[UsesClass(ParkedTaskRecord::class)]
#[UsesClass(TaskNotParked::class)]
#[UsesClass(ParkedTaskNotCleared::class)]
#[UsesClass(BuildQuestion::class)]
#[UsesClass(QuestionRefused::class)]
#[UsesClass(PushBranch::class)]
#[UsesClass(PushRecords::class)]
#[UsesClass(BranchGit::class)]
#[UsesClass(GuardedRun::class)]
#[UsesClass(SignedCommits::class)]
#[UsesClass(SigningKey::class)]
#[UsesClass(CommitObject::class)]
#[UsesClass(BranchPushRequest::class)]
#[UsesClass(PushedBranch::class)]
#[UsesClass(RefusedPush::class)]
#[UsesClass(ChangeText::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(PullRequestHead::class)]
#[UsesClass(OpenChange::class)]
#[UsesClass(OpenChangeListing::class)]
#[UsesClass(OpenedChange::class)]
#[UsesClass(ProposedChange::class)]
#[UsesClass(RunCheckJob::class)]
#[UsesClass(StoredCheckResults::class)]
#[UsesClass(LostContentCheck::class)]
#[UsesClass(CheckDependencies::class)]
#[UsesClass(CheckedLockFiles::class)]
#[UsesClass(DependencyJobs::class)]
#[UsesClass(DependencySnapshots::class)]
#[UsesClass(DependencyStep::class)]
#[UsesClass(ChangedFile::class)]
#[UsesClass(CheckJob::class)]
#[UsesClass(CheckJobOutcome::class)]
#[UsesClass(CheckVerdict::class)]
#[UsesClass(CheckHandBack::class)]
#[UsesClass(BundleFile::class)]
#[UsesClass(GivenHistory::class)]
#[UsesClass(IncomingObjects::class)]
#[UsesClass(RepositoryGit::class)]
#[UsesClass(StrippedCommits::class)]
#[UsesClass(BundleSecretScan::class)]
#[UsesClass(AttributionLines::class)]
#[UsesClass(BundleHeader::class)]
#[UsesClass(HandBack::class)]
#[UsesClass(AcceptedHandBack::class)]
#[UsesClass(RefusedHandBack::class)]
#[UsesClass(HandBackRefusal::class)]
#[UsesClass(HandBackNotChecked::class)]
#[UsesClass(JobCredentials::class)]
#[UsesClass(UpdateMirror::class)]
#[UsesClass(MakeBuildClone::class)]
#[UsesClass(FlooredDiskSpace::class)]
#[UsesClass(FreeSpaceUnreadable::class)]
#[UsesClass(NearestFolder::class)]
#[UsesClass(DiskHold::class)]
#[UsesClass(ControlledFreeSpaceReader::class)]
#[UsesClass(TakeCheckedHead::class)]
#[UsesClass(BranchHead::class)]
#[UsesClass(MirrorNotUpdated::class)]
#[UsesClass(BuildCloneNotMade::class)]
#[UsesClass(Mirrors::class)]
#[UsesClass(TaskBranch::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(NetworkGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(Issues::class)]
#[UsesClass(ScriptedJobRunner::class)]
#[UsesClass(ReadBackLedger::class)]
#[UsesClass(RunBuildJob::class)]
#[UsesClass(RecordedBuildStops::class)]
#[UsesClass(WeeklyShareOfBuild::class)]
#[UsesClass(WeeklyUseStart::class)]
#[UsesClass(WindowUse::class)]
#[UsesClass(Usage::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(OneLogin::class)]
#[UsesClass(UnsupportedBuildProvider::class)]
#[UsesClass(BuildJobEndFailed::class)]
#[UsesClass(BuildLimits::class)]
#[UsesClass(BuildJobObserver::class)]
#[UsesClass(BundleTrees::class)]
#[UsesClass(CloneHead::class)]
#[UsesClass(GitStream::class)]
#[UsesClass(ChangedFiles::class)]
#[UsesClass(StrippedBlobs::class)]
#[UsesClass(BuildJob::class)]
#[UsesClass(BuildJobOutcome::class)]
#[UsesClass(BuildVerdict::class)]
#[UsesClass(BuildBrief::class)]
#[UsesClass(TaskKind::class)]
#[UsesClass(BugReport::class)]
#[UsesClass(RegressionEvidence::class)]
#[UsesClass(ReadableLines::class)]
#[UsesClass(PrePushResult::class)]
#[UsesClass(BugPart::class)]
#[UsesClass(DeveloperPrompt::class)]
#[UsesClass(GatesAtOnce::class)]
#[UsesClass(GatesByDefault::class)]
#[UsesClass(Fence::class)]
#[UsesClass(PromptCut::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(PhpGate::class)]
#[UsesClass(ConfiguredBuildRouting::class)]
#[UsesClass(BuildRoutingNotConfigured::class)]
#[UsesClass(ModelRouting::class)]
#[UsesClass(RoutingRules::class)]
#[UsesClass(BuildFacts::class)]
#[UsesClass(TierChoice::class)]
#[UsesClass(PathGlob::class)]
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
#[UsesClass(Rework::class)]
#[UsesClass(FailedCheck::class)]
#[UsesClass(HeadReview::class)]
final class BuildTaskTest extends TestCase
{
    use NeverLimitedBuilds;

    private const string SCRIPT = __DIR__.'/../../../../../docker/job/build.sh';
    private const string PRECHECK = __DIR__.'/../../../../../docker/job/precheck.sh';

    private const string CHECK_SCRIPT = __DIR__.'/../../../../../docker/job/check.sh';

    private const string BUG_BODY = "**When:** a\n**Today:** b\n**Expected:** c\n**Must keep working:** d";

    private const string IMAGE = 'intakt-job-alpha:1';

    // Because CI runs as a user without a git identity, and git refuses a commit without one.
    private const array IDENTITY = ['-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', '-c', 'commit.gpgsign=false'];

    private const string REMAINDER = '{"title":"Add the export","body":"Build the export screen. Done when it lists every row."}';

    private string $scanner = 'gitleaks';

    private ?RegressionTests $regressionTests = null;

    private string $mirrors;

    private string $clone;

    private string $output;

    private TemporaryRepository $remote;
    private ?string $configuredRepository = null;

    private ?ProgramOnPath $programs = null;

    private BuildRouting $routing;

    private TierResolver $tiers;

    private JobRunner $runner;

    private LockFactory $locks;

    private JobRunner $checkRunner;

    private MockClock $checkClock;

    private ?JobSpec $checked = null;

    private Filesystem $handBackFiles;

    private RecordingChangeOpening $changes;

    private ?Connection $parkedRows = null;

    // A ledger that reads back for the text round, because InMemoryLedger reads nothing and the round counts the task's earlier lines.
    private ?RecordingLedger $textLedger = null;

    private ?LockFactory $textLocks = null;

    // Kept across the runs of one test, because a retry must find the issue an earlier run filed.
    private ?FiledParts $filedParts = null;

    private ?DiskSpace $disk = null;

    private RecordedBuildStops $stops;

    private BuildLimits $limits;

    private UmbrellaTasks $umbrellas;

    private AccountLogins $logins;

    /** @var list<string> */
    private array $openPullRequests = [];

    private string $jobStartedAt = '';

    private string $jobPrompt = '';

    /** @var list<string> */
    private array $weekEvents = [];

    // Only the output files that differ from a built job's, so null stands for a file the job does not hand back.
    /**
     * @param array<string, ?string> $handedBack
     */
    #[TestWith([[], BuildStep::HandBackCheck, false], 'a job that built')]
    #[TestWith([[RunBuildJob::QUESTION => '{"question":"Which name?","choices":["a","b"],"recommendation":"a"}'], BuildStep::BuildJob, true], 'a job that asked')]
    #[TestWith([[RunBuildJob::BUNDLE => null], BuildStep::BuildJob, false], 'a job that failed')]
    public function testABuildJobThatEndedRecordsOneShareForTheAccountOfItsLogin(array $handedBack, BuildStep $last, bool $parked): void
    {
        foreach ($handedBack as $name => $content) {
            null === $content ? new Filesystem()->remove($this->output.'/'.$name) : new Filesystem()->dumpFile($this->output.'/'.$name, $content);
        }

        $this->measureWeeks();

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([$last, $parked], [$outcome->last, $outcome->parked()]);
        self::assertSame(['start claude_code.team', 'job', 'record claude_code.team 0.05'], $this->weekEvents);
    }

    public function testABuildJobWhoseEndFailedRecordsNoShare(): void
    {
        $this->runner = $this->runnerThatStopsAndFails(null, JobEventNotRecorded::for('job_ended', 'the database is locked'));
        $this->measureWeeks();

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        self::assertSame(['start claude_code.team'], $this->weekEvents);
    }

    /**
     * @param non-empty-list<string> $accounts
     */
    #[TestWith([['default', 'team']], 'it ends on another account')]
    #[TestWith([['default', 'team', 'default']], 'it ends on the account it started on')]
    public function testABuildThatMovedToAnotherAccountRecordsNoShare(array $accounts): void
    {
        $limited = self::createStub(JobRunner::class);
        $limited->method('run')->willReturn($this->limitedWithoutWork());
        $this->runner = $this->runnerOfSessions(...[...array_fill(0, count($accounts) - 1, $limited), $this->runner]);
        $this->measureWeeks();
        $this->logins = $this->loginsOf(...$accounts);

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertSame(['start claude_code.default', ...array_fill(0, count($accounts), 'job')], $this->weekEvents);
    }

    public function testARemoteNamingAnotherGitHubRepositoryThanTheConfiguredOneIsRefusedBeforeAnythingIsRecordedPushedOrAskedOfTheForge(): void
    {
        $this->configuredRepository = 'acme/alpha';
        $ledger = new InMemoryLedger();
        $issues = $this->createMock(IssueReads::class);
        $issues->expects(self::never())->method('readOpen');
        $issues->expects(self::never())->method('listOpen');
        $this->changes->checking = static fn () => self::fail('the forge was asked about the change');

        try {
            (void) $this->buildTask($issues, $this->checkout(), $ledger)->run($this->request(7, 'https://github.com/acme/beta.git'));
            self::fail('the remote was not refused');
        } catch (PushRemoteRefused $refused) {
            self::assertStringContainsString('"https://github.com/acme/beta.git"', $refused->getMessage());
            self::assertStringContainsString('"acme/alpha"', $refused->getMessage());
        }

        self::assertSame([], $ledger->payloads());
        self::assertSame(0, $this->changes->calls);
        self::assertNull($this->remoteTip());
    }

    public function testARemoteNamingTheConfiguredRepositoryWithAGitSuffixAndOtherLetterCaseIsAccepted(): void
    {
        $this->configuredRepository = 'acme/alpha';
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [])->run($this->request(7, 'https://GitHub.com/ACME/Alpha.git'));

        self::assertSame('project "alpha" has no open issue 7', $outcome->failure);
        self::assertSame(['task'], array_column($this->stepsIn($ledger), 'step'));
    }

    public function testANamedTaskWhoseSplitPlanIsRecordedFailsAtTheTaskStepAndRunsNoOtherStep(): void
    {
        $this->umbrellas = new UmbrellaTasks(7);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Task, $outcome->last);
        self::assertSame('issue 7 of project "alpha" is split into parts, which are built in its place', $outcome->failure);
        self::assertSame([['task', 'issue 7 of project "alpha" is split into parts, which are built in its place']], array_map(static fn (array $step): array => [$step['step'], $step['failure'] ?? null], $this->stepsIn($ledger)));
    }

    public function testANamedTaskThatIsNotAnUmbrellaGoesOnPastTheTaskStep(): void
    {
        $this->umbrellas = new UmbrellaTasks(8);
        $ledger = new InMemoryLedger();

        (void) $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame('mirror', $this->stepsIn($ledger)[1]['step'] ?? null);
        self::assertNull($this->stepsIn($ledger)[0]['failure'] ?? null);
    }

    public function testATaskWhoseStepsAllPassEndsWithTheBranchPushedSignedFromTheCheckedHeadAndAPullRequest(): void
    {
        $this->runner = $this->committingRunner();
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertFalse($outcome->failed());
        self::assertSame(BuildStep::PullRequest, $outcome->last);
        self::assertSame([BuildStep::Task, BuildStep::Mirror, BuildStep::Clone, BuildStep::BuildJob, BuildStep::HandBackCheck, BuildStep::PrePushCheck, BuildStep::Push, BuildStep::PullRequest], $outcome->passedSteps());
        self::assertSame('Task 7', $outcome->task?->title);
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push', 'pull_request'], array_column($this->stepsIn($ledger), 'step'));
        self::assertSame(array_fill(0, 8, 'passed'), array_column($this->stepsIn($ledger), 'outcome'));
        self::assertSame('7', $ledger->payloads()[0]['task']);
        self::assertNull($this->stepsIn($ledger)[7]['failure']);
        self::assertSame(['https://github.com/acme/alpha/pull/1'], array_column($this->stepsIn($ledger), 'change'));
        self::assertSame('pull_request', $this->stepsIn($ledger)[7]['step']);
        self::assertSame([LedgerEventKind::PullRequestTextPassed, LedgerEventKind::BuildStepEnded, LedgerEventKind::PushIntended, LedgerEventKind::BranchPushed, LedgerEventKind::BuildStepEnded, LedgerEventKind::ChangeIntended, LedgerEventKind::ChangeOpened, LedgerEventKind::BuildStepEnded], array_slice($ledger->kinds(), 5));
        self::assertFileExists($this->clone.'/a.txt');
        self::assertStringEqualsFile($this->clone.'/b.txt', 'two');
        self::assertSame('', $this->inClone('status', '--porcelain'));
        self::assertSame("Build task 7\n", $this->inClone('log', '-1', '--format=%s', 'feat/task'));
        self::assertSame("commit\n", $this->git(['--git-dir='.new Mirrors($this->mirrors)->pathOf('alpha'), 'cat-file', '-t', trim($this->inClone('rev-parse', 'feat/task'))], $this->mirrors));
        self::assertSame("Build task 7\n", $this->git(['log', '-1', '--format=%s', 'feat/task'], $this->remote->path));
        self::assertStringContainsString("\ngpgsig ", $this->git(['cat-file', 'commit', 'feat/task'], $this->remote->path));
        self::assertSame(1, $this->changes->opened);
        self::assertSame([], glob($this->mirrors.'-hand-backs/*'));
    }

    public function testASecondRunForAnIssueWhosePullRequestIsStillOpenIsRefusedAtTheTaskStepAndBuildsNothing(): void
    {
        $this->runner = $this->committingRunner();
        $ledger = new InMemoryLedger();
        $build = $this->taskOf($ledger, [Issues::task(7)]);
        $first = $build->run($this->request(7, $this->remote->path));
        $this->openPullRequests = ['https://github.com/ACME/alpha/pull/1'];
        $tip = $this->remoteTip();

        $second = $build->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::PullRequest, null], [$first->last, $first->failure]);
        self::assertSame(BuildStep::Task, $second->last);
        self::assertSame('issue 7 of project "alpha" already has an open pull request of this install: https://github.com/acme/alpha/pull/1', $second->failure);
        self::assertSame([['task', 'failed', $second->failure]], array_map(static fn (array $step): array => [$step['step'], $step['outcome'], $step['failure']], array_slice($this->stepsIn($ledger), 8)));
        self::assertSame(1, $this->changes->calls);
        self::assertSame($tip, $this->remoteTip());
    }

    public function testASecondRunOnAnotherBranchForAnIssueWhosePullRequestIsStillOpenIsRefusedAtTheTaskStep(): void
    {
        $this->runner = $this->committingRunner();
        $ledger = new InMemoryLedger();
        $build = $this->taskOf($ledger, [Issues::task(7)]);
        (void) $build->run($this->request(7, $this->remote->path));
        $this->openPullRequests = ['https://github.com/acme/alpha/pull/1'];

        $second = $build->run(new BuildTaskRequest('alpha', 7, $this->remote->path, 'feat/retry', $this->clone, self::IMAGE));

        self::assertSame([BuildStep::Task, 'issue 7 of project "alpha" already has an open pull request of this install: https://github.com/acme/alpha/pull/1'], [$second->last, $second->failure]);
    }

    public function testASecondRunForAnIssueWhosePullRequestIsNoLongerOpenGoesOnPastTheTaskStep(): void
    {
        $this->runner = $this->committingRunner();
        $ledger = new InMemoryLedger();
        $build = $this->taskOf($ledger, [Issues::task(7)]);
        (void) $build->run($this->request(7, $this->remote->path));
        $this->openPullRequests = ['https://github.com/acme/alpha/pull/2'];

        (void) $build->run($this->request(7, $this->remote->path));

        self::assertSame([['task', 'passed'], ['mirror', 'passed']], array_map(static fn (array $step): array => [$step['step'], $step['outcome']], array_slice($this->stepsIn($ledger), 8, 2)));
    }

    public function testABuildJobThatBuiltClearsTheQuestionAnEarlierBuildParkedTheTaskWith(): void
    {
        $this->runner = $this->committingRunner();
        $parkedRows = ParkedTaskTable::inMemory();
        $this->parkedRows = $parkedRows;
        $parkedRows->insert(ParkedTaskRecord::TABLE, new ParkedTaskRecord('alpha', 7, BuildQuestion::fromHandedBack('{"question":"Which name?","choices":["a","b"],"recommendation":"a"}'), new DateTimeImmutable('2026-11-20 10:00:00'), null)->row(), ParkedTaskRecord::rowTypes());
        $parkedRows->insert(ParkedTaskRecord::TABLE, new ParkedTaskRecord('alpha', 8, BuildQuestion::fromHandedBack('{"question":"Which name?","choices":["a","b"],"recommendation":"a"}'), new DateTimeImmutable('2026-11-20 10:00:00'), null)->row(), ParkedTaskRecord::rowTypes());

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::PullRequest, null], [$outcome->last, $outcome->failure]);
        self::assertSame(['alpha:8'], $parkedRows->fetchFirstColumn("SELECT project || ':' || task FROM build_parked_task"));
    }

    public function testAParkedQuestionTheDatabaseDoesNotRemoveFailsTheBuildJobStepWithFixedWordsAndRunsNoLaterStep(): void
    {
        $this->runner = $this->committingRunner();
        $this->parkedRows = ParkedTaskTable::unopenable($this->mirrors.'-missing');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        self::assertSame('Issue 7 of project "alpha" is still parked: the database did not remove its question', $outcome->failure);
        self::assertSame(['task', 'mirror', 'clone', 'build_job'], array_column($ledger->payloads(), 'step'));
        self::assertSame($outcome->failure, $ledger->payloads()[3]['failure']);
        self::assertNull($this->remoteTip());
    }

    #[TestWith([BuildStopCause::NoProgress])]
    #[TestWith([BuildStopCause::RepeatedCommand])]
    #[TestWith([BuildStopCause::RepeatedError])]
    #[TestWith([BuildStopCause::AlternatingActions])]
    #[TestWith([BuildStopCause::RunawayCeiling])]
    #[TestWith([BuildStopCause::PerTaskTotal])]
    public function testABuildStoppedWhileItRanHandsBackItsCommitsThroughTheHandBackAndPrePushChecksToThePush(BuildStopCause $cause): void
    {
        $stopped = new BuildJob('alpha', $this->clone, 'feat/task', new BuildBrief('x', new Decisions(), null), Tier::Standard, self::IMAGE);
        $this->runner = $this->runnerAfterWhich($this->committingRunner(), fn () => $this->stops->record($stopped, $cause));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::Task, BuildStep::Mirror, BuildStep::Clone, BuildStep::BuildJob, BuildStep::HandBackCheck, BuildStep::PrePushCheck, BuildStep::Push, BuildStep::PullRequest], $outcome->passedSteps());
        self::assertSame("Build task 7\n", $this->git(['log', '-1', '--format=%s', 'feat/task'], $this->remote->path));
        self::assertNull($this->stops->causeFor($stopped), 'the build job did not read the recorded cause');
    }

    #[TestWith([BuildStopCause::NoProgress])]
    #[TestWith([BuildStopCause::RepeatedCommand])]
    #[TestWith([BuildStopCause::RepeatedError])]
    #[TestWith([BuildStopCause::AlternatingActions])]
    #[TestWith([BuildStopCause::RunawayCeiling])]
    #[TestWith([BuildStopCause::PerTaskTotal])]
    public function testABuildStoppedWhileItRanNamesItsStopCauseInTheBuildJobLedgerRowOnly(BuildStopCause $cause): void
    {
        $this->runner = $this->runnerAfterWhich($this->committingRunner(), fn () => $this->stops->record($this->stoppedJob(), $cause));
        $ledger = new InMemoryLedger();

        (void) $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([null, null, null, $cause->value, null, null, null, null], array_column($this->stepsIn($ledger), 'stop_cause'));
        self::assertSame('passed', $this->stepsIn($ledger)[3]['outcome']);
    }

    public function testABuildJobThatWasNotStoppedRecordsNoStopCauseInAnyLedgerRow(): void
    {
        $this->runner = $this->committingRunner();
        $ledger = new InMemoryLedger();

        (void) $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertCount(8, $this->stepsIn($ledger));

        foreach ($this->stepsIn($ledger) as $step) {
            self::assertArrayHasKey('stop_cause', $step);
            self::assertNull($step['stop_cause']);
        }
    }

    #[TestWith([BuildStopCause::NoProgress])]
    #[TestWith([BuildStopCause::RepeatedCommand])]
    #[TestWith([BuildStopCause::RepeatedError])]
    #[TestWith([BuildStopCause::AlternatingActions])]
    #[TestWith([BuildStopCause::RunawayCeiling])]
    #[TestWith([BuildStopCause::PerTaskTotal])]
    public function testAStoppedBuildJobThatHandedBackNoCommitNamesItsStopCauseInTheFailedBuildJobRow(BuildStopCause $cause): void
    {
        new Filesystem()->remove($this->output.'/'.RunBuildJob::BUNDLE);
        $this->runner = $this->runnerAfterWhich(new ScriptedJobRunner($this->output), fn () => $this->stops->record($this->stoppedJob(), $cause));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::BuildJob, BuildVerdict::NoCommits->reason()], [$outcome->last, $outcome->failure]);
        self::assertSame(['failed', BuildVerdict::NoCommits->reason(), $cause->value], [$ledger->payloads()[3]['outcome'], $ledger->payloads()[3]['failure'], $ledger->payloads()[3]['stop_cause']]);
    }

    public function testAStoppedBuildJobWhoseParkedQuestionIsNotRemovedStillNamesItsStopCauseInTheFailedRow(): void
    {
        $this->runner = $this->runnerAfterWhich($this->committingRunner(), fn () => $this->stops->record($this->stoppedJob(), BuildStopCause::PerTaskTotal));
        $this->parkedRows = ParkedTaskTable::unopenable($this->mirrors.'-missing');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        self::assertSame(['failed', $outcome->failure, 'per_task_total'], [$ledger->payloads()[3]['outcome'], $ledger->payloads()[3]['failure'], $ledger->payloads()[3]['stop_cause']]);
    }

    #[TestWith([BuildStopCause::NoProgress])]
    #[TestWith([BuildStopCause::RepeatedCommand])]
    #[TestWith([BuildStopCause::RepeatedError])]
    #[TestWith([BuildStopCause::AlternatingActions])]
    #[TestWith([BuildStopCause::RunawayCeiling])]
    #[TestWith([BuildStopCause::PerTaskTotal])]
    public function testAStoppedBuildJobWhoseEndEventIsNotRecordedNamesItsStopCauseInTheFailedBuildJobRow(BuildStopCause $cause): void
    {
        $this->runner = $this->runnerThatStopsAndFails($cause, JobEventNotRecorded::for('job_ended', 'the database is locked'));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::BuildJob, 'The ledger did not record the job event "job_ended": the database is locked'], [$outcome->last, $outcome->failure]);
        self::assertSame(['failed', $outcome->failure, $cause->value], [$ledger->payloads()[3]['outcome'], $ledger->payloads()[3]['failure'], $ledger->payloads()[3]['stop_cause']]);
    }

    #[TestWith([BuildStopCause::NoProgress])]
    #[TestWith([BuildStopCause::RepeatedCommand])]
    #[TestWith([BuildStopCause::RepeatedError])]
    #[TestWith([BuildStopCause::AlternatingActions])]
    #[TestWith([BuildStopCause::RunawayCeiling])]
    #[TestWith([BuildStopCause::PerTaskTotal])]
    public function testAStoppedBuildJobWhoseDockerEngineFailsAtItsEndNamesItsStopCauseInTheFailedBuildJobRow(BuildStopCause $cause): void
    {
        $this->runner = $this->runnerThatStopsAndFails($cause, DockerEngineFailed::notStoppedAfterKill('intakt-job-alpha', 10));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::BuildJob, 'The container intakt-job-alpha did not stop within 10 seconds after the kill; no exit code is recorded.'], [$outcome->last, $outcome->failure]);
        self::assertSame(['failed', $outcome->failure, $cause->value], [$ledger->payloads()[3]['outcome'], $ledger->payloads()[3]['failure'], $ledger->payloads()[3]['stop_cause']]);
    }

    public function testABuildJobWhoseEndEventIsNotRecordedWithoutAStopRecordsNoStopCause(): void
    {
        $this->runner = $this->runnerThatStopsAndFails(null, JobEventNotRecorded::for('job_ended', 'the database is locked'));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(['failed', $outcome->failure, null], [$ledger->payloads()[3]['outcome'], $ledger->payloads()[3]['failure'], $ledger->payloads()[3]['stop_cause']]);
        self::assertSame(['task', 'mirror', 'clone', 'build_job'], array_column($ledger->payloads(), 'step'));
    }

    public function testThePullRequestTextsFirstLineIsTheTitleAndWhatFollowsTheBlankLineTheBody(): void
    {
        $this->runner = $this->committingRunner(text: "feat: task 7\n\nThe body.\n\nEvidence: tests pass.\n");

        (void) $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(['feat: task 7', "The body.\n\nEvidence: tests pass."], [$this->changes->text?->title, $this->changes->text?->body]);
    }

    public function testAFirstPullRequestTextMissEndsAtThePrePushCheckSentBackWithTheMissingItemsAndKeepsTheCommitsUnpushed(): void
    {
        $this->runner = $this->committingRunner(text: "feat: task 7\n\n- E1: red, and the word zebracorn\n");
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [$this->taskWithEvidence()])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame('the pull request text is sent back to the Developer: the pull request text does not reference every top-level Evidence item of the task; missing: E2', $outcome->failure);
        self::assertSame($outcome->failure, $this->stepsIn($ledger)[5]['failure']);
        self::assertContains(LedgerEventKind::PullRequestTextSentBack, $ledger->kinds());
        self::assertStringNotContainsString('zebracorn', (string) json_encode($ledger->payloads()));
        self::assertSame("Build task 7\n", $this->inClone('log', '-1', '--format=%s', 'feat/task'));
        self::assertNull($this->remoteTip());
        self::assertSame(0, $this->changes->calls);
    }

    public function testASecondPullRequestTextMissInARowGoesOnToThePushAndTheReviewers(): void
    {
        $this->runner = $this->committingRunner(text: "feat: task 7\n\n- E1: red\n");
        $this->textLedger = new RecordingLedger();
        $first = $this->taskOf(new InMemoryLedger(), [$this->taskWithEvidence()])->run($this->request(7, $this->remote->path));
        new Filesystem()->remove($this->clone);

        $outcome = $this->taskOf(new InMemoryLedger(), [$this->taskWithEvidence()])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $first->last);
        self::assertFalse($outcome->failed(), (string) $outcome->failure);
        self::assertSame(BuildStep::PullRequest, $outcome->last);
        self::assertSame([LedgerEventKind::PullRequestTextSentBack, LedgerEventKind::PullRequestTextToReviewers], $this->textLedger->kinds());
        self::assertSame("Build task 7\n", $this->git(['log', '-1', '--format=%s', 'feat/task'], $this->remote->path));
        self::assertSame(1, $this->changes->opened);
    }

    public function testALockStoreThatFailsInTheTextRoundEndsAtThePrePushCheckWithFixedTextAndPushesNothing(): void
    {
        $this->runner = $this->committingRunner(text: "feat: task 7\n\n- E1: red\n");
        $this->textLocks = new LockFactory(new FailingLockStore());
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [$this->taskWithEvidence()])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertStringStartsWith('the pull request text round was not recorded, because its lock failed: Failed to acquire the "intakt-pull-request-text-', (string) $outcome->failure);
        self::assertSame($outcome->failure, $this->stepsIn($ledger)[5]['failure']);
        self::assertNull($this->remoteTip());
    }

    public function testATextRoundLockThatCannotBeReleasedStillSendsTheFirstMissBackWithAStepRow(): void
    {
        $this->runner = $this->committingRunner(text: "feat: task 7\n\n- E1: red\n");
        $this->textLocks = new LockFactory(new UnreleasableLockStore());
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [$this->taskWithEvidence()])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertStringStartsWith('the pull request text is sent back to the Developer: ', (string) $outcome->failure);
        self::assertSame($outcome->failure, $this->stepsIn($ledger)[5]['failure']);
        self::assertNull($this->remoteTip());
    }

    public function testALedgerThatCannotBeReadInTheTextRoundEndsAtThePrePushCheckWithFixedTextAndPushesNothing(): void
    {
        $this->runner = $this->committingRunner(text: "feat: task 7\n\n- E1: red\n");
        $this->textLedger = new RecordingLedger(onRead: static fn () => throw new UnreadableLedger('the ledger is unreachable'));

        $outcome = $this->taskOf(new InMemoryLedger(), [$this->taskWithEvidence()])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame('the pull request text round was not recorded, because the ledger could not be read: the ledger is unreachable', $outcome->failure);
        self::assertNull($this->remoteTip());
    }

    public function testAPullRequestBodyOverTheCapEndsAtThePrePushCheckSentBack(): void
    {
        $this->runner = $this->committingRunner(text: "feat: task 7\n\n".str_repeat('a', 4001));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame('the pull request text is sent back to the Developer: the pull request body is over the cap', $outcome->failure);
        self::assertNull($this->remoteTip());
    }

    public function testAFailedCheckJobRecordsNoPullRequestTextLineSoItsMissDoesNotCount(): void
    {
        $this->runner = $this->committingRunner(text: "feat: task 7\n\n- E1: red\n");
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "failed 2\n", RunCheckJob::LOG => "tests failed\n"]);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [$this->taskWithEvidence()])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame([], array_filter($ledger->kinds(), static fn (LedgerEventKind $kind): bool => str_starts_with($kind->value, 'pull_request_text_')));
    }

    public function testABuildThatLeftWorkOutFilesOneReadyIssueForItBeforeThePushAndOpensOnePullRequest(): void
    {
        $this->runner = $this->committingRunner(remainder: self::REMAINDER);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::PullRequest, null], [$outcome->last, $outcome->failure]);
        $filed = $this->filedIssues();
        self::assertCount(1, $filed);
        self::assertSame(['Add the export', ['ready']], [$filed[0]['title'], $filed[0]['labels']]);
        self::assertStringStartsWith('Remainder of #7,', $filed[0]['body']);
        self::assertStringContainsString('Done when it lists every row.', $filed[0]['body']);
        self::assertSame(1, $this->changes->opened);
    }

    public function testABuildWithoutARemainderFilesNoIssue(): void
    {
        $this->runner = $this->committingRunner();

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertNull($outcome->failure);
        self::assertSame([], $this->filedIssues());
    }

    public function testAnIssueTheForgeCannotFileEndsAtThePushStepAndPushesNothing(): void
    {
        $this->runner = $this->committingRunner(remainder: self::REMAINDER);
        $ledger = new InMemoryLedger();
        $this->filedParts = new FiledParts($ledger);
        $this->filedParts->unreadable = new ForgeReadFailed('GitHub is not reachable.');

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::Push, 'the remainder was not filed as a follow-up issue, so nothing is pushed: GitHub is not reachable.'], [$outcome->last, $outcome->failure]);
        self::assertNull($this->remoteTip());
        self::assertSame(0, $this->changes->calls);
    }

    public function testAHeadThatFailsThePrePushCheckFilesNoIssueForItsRemainder(): void
    {
        $this->runner = $this->committingRunner(remainder: self::REMAINDER);
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "failed\n", RunCheckJob::LOG => "no\n"], 1);

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame([], $this->filedIssues());
    }

    #[TestWith(['title'])]
    #[TestWith(['body'])]
    public function testASecretInEitherFieldOfTheRemainderFailsTheHandBackCheckAndNeitherFilesNorPushes(string $field): void
    {
        // Built at run time and random, so the repository holds no key the secrets gates would find.
        $key = 'sk_live_'.bin2hex(random_bytes(12));
        $this->runner = $this->committingRunner(remainder: json_encode(['title' => 'Add the export', 'body' => 'Build it.', $field => 'Use the key '.$key], JSON_THROW_ON_ERROR));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::HandBackCheck, 'the secret scan finds a secret in the title or body of the remainder'], [$outcome->last, $outcome->failure]);
        self::assertSame([], $this->filedIssues());
        self::assertNull($this->remoteTip());
        self::assertSame(0, $this->changes->calls);
        self::assertStringNotContainsString($key, json_encode($ledger->payloads(), JSON_THROW_ON_ERROR));
    }

    public function testARetryAfterALostCreateAnswerFilesTheRemainderOnceAndOpensOnePullRequest(): void
    {
        $this->runner = $this->committingRunner(remainder: self::REMAINDER);
        $ledger = new InMemoryLedger();
        $this->filedParts = new FiledParts($ledger);
        $this->filedParts->answerLostFor = 1;

        $first = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));
        new Filesystem()->remove($this->clone);
        $second = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Push, $first->last);
        self::assertNotNull($first->failure);
        self::assertSame([BuildStep::PullRequest, null], [$second->last, $second->failure]);
        self::assertCount(1, $this->filedIssues());
        self::assertSame(1, $this->changes->opened);
    }

    public function testAReworkThatLeftWorkOutFilesItsRemainderAndUpdatesTheOpenPullRequest(): void
    {
        $ledger = new InMemoryLedger();
        $this->sentBack($ledger);
        $this->runner = $this->withRemainder($this->runner, self::REMAINDER);

        $outcome = $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame([BuildStep::Push, null], [$outcome->last, $outcome->failure]);
        self::assertSame(['Add the export'], array_column($this->filedIssues(), 'title'));
        self::assertSame(1, $this->changes->opened);
    }

    public function testABuildWithoutAUsableLoginFailsTheBuildJobStepAndStartsNoJob(): void
    {
        $refusals = [new NoAccountEnabled(Provider::ClaudeCode), new EveryAccountCoolingDown(Provider::ClaudeCode, 60), new EveryKeyRejected(Provider::ClaudeCode)];
        $this->runner = $this->createMock(JobRunner::class);
        $this->runner->expects(self::never())->method('run');

        foreach ($refusals as $refusal) {
            $logins = self::createStub(AccountLogins::class);
            $logins->method('claudeCode')->willThrowException($refusal);
            $this->logins = $logins;
            $ledger = new InMemoryLedger();

            $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));
            new Filesystem()->remove($this->clone);

            self::assertSame([BuildStep::BuildJob, $refusal->getMessage()], [$outcome->last, $outcome->failure]);
            self::assertSame($refusal->getMessage(), array_last($this->stepsIn($ledger))['failure'] ?? null);
        }
    }

    // The commit message is the login, so the pushed head shows whether the job's value reached the checks.
    public function testAReworkRedactsTheLoginItsJobHeldInTheHeadItPushes(): void
    {
        $ledger = new InMemoryLedger();
        $this->sentBack($ledger);
        $this->logins = new OneLogin('Rework task 7');

        $outcome = $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame([BuildStep::Push, null], [$outcome->last, $outcome->failure]);
        self::assertSame(Redaction::MARKER."\n", $this->git(['log', '-1', '--format=%s', 'feat/task'], $this->remote->path));
    }

    public function testAPullRequestTextWithoutATitleEndsAtThePushStepAndPushesNothing(): void
    {
        $this->runner = $this->committingRunner(text: "\n\nThe body.\n");
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Push, $outcome->last);
        self::assertSame('the pull request text has no title on its first line', $outcome->failure);
        self::assertSame('the pull request text has no title on its first line', $this->stepsIn($ledger)[6]['failure']);
        self::assertNull($this->remoteTip());
        self::assertSame(0, $this->changes->calls);
    }

    public function testAPushTheRemoteRefusesEndsAtThePushStepWithItsRecordedReasonAndOpensNoPullRequest(): void
    {
        $this->runner = $this->committingRunner();
        $this->remote->writeHook('pre-receive', "#!/bin/sh\nexit 1\n");
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Push, $outcome->last);
        self::assertSame('the remote refused the push of feat/task (git push exited with 1)', $outcome->failure);
        self::assertSame([BuildStep::Task, BuildStep::Mirror, BuildStep::Clone, BuildStep::BuildJob, BuildStep::HandBackCheck, BuildStep::PrePushCheck], $outcome->passedSteps());
        self::assertSame(['passed', 'passed', 'passed', 'passed', 'passed', 'passed', 'failed'], array_column($this->stepsIn($ledger), 'outcome'));
        self::assertSame(['push', 'the remote refused the push of feat/task (git push exited with 1)'], [$this->stepsIn($ledger)[6]['step'], $this->stepsIn($ledger)[6]['failure']]);
        self::assertContains(LedgerEventKind::PushRefused, $ledger->kinds());
        self::assertSame(LedgerEventKind::BuildStepEnded, array_last($ledger->kinds()));
        self::assertNull($this->remoteTip());
        self::assertSame(0, $this->changes->calls);
    }

    public function testAFailureAtThePullRequestStepEndsThereWithItsRecordedOutcomeAfterThePush(): void
    {
        $this->runner = $this->committingRunner();
        $this->changes->during = static fn () => throw new ForgeWriteFailed('the forge refused the pull request (HTTP 422)');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PullRequest, $outcome->last);
        self::assertSame('the forge refused the pull request (HTTP 422)', $outcome->failure);
        self::assertSame([BuildStep::Task, BuildStep::Mirror, BuildStep::Clone, BuildStep::BuildJob, BuildStep::HandBackCheck, BuildStep::PrePushCheck, BuildStep::Push], $outcome->passedSteps());
        self::assertSame(['passed', 'passed', 'passed', 'passed', 'passed', 'passed', 'passed', 'failed'], array_column($this->stepsIn($ledger), 'outcome'));
        self::assertSame(['pull_request', 'the forge refused the pull request (HTTP 422)'], [$this->stepsIn($ledger)[7]['step'], $this->stepsIn($ledger)[7]['failure']]);
        self::assertSame([LedgerEventKind::PushIntended, LedgerEventKind::BranchPushed, LedgerEventKind::BuildStepEnded, LedgerEventKind::ChangeIntended, LedgerEventKind::BuildStepEnded], array_slice($ledger->kinds(), 7));
        self::assertNotNull($this->remoteTip());
        self::assertSame(0, $this->changes->opened);
    }

    public function testThePrePushCheckRunsTheGatesStepsOnTheMirrorAndTheBundleInTheProjectsImage(): void
    {
        $this->runner = $this->committingRunner();

        (void) $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertInstanceOf(JobSpec::class, $this->checked);
        self::assertSame(self::IMAGE, $this->checked->image);
        self::assertSame([realpath(new Mirrors($this->mirrors)->pathOf('alpha')), RunCheckJob::MIRROR], [$this->checked->inputs[0]->hostPath, $this->checked->inputs[0]->containerPath]);
        self::assertSame(RunCheckJob::BUNDLE, $this->checked->inputs[1]->containerPath);
        // Without a gates cache, because the sample project has no lock file.
        self::assertSame(['feat/task', '--no-gates-cache', '--', ...new PhpGate()->checkSteps(null)], array_slice([...$this->checked->command], 6));
    }

    public function testAFailureAtThePrePushCheckEndsThereWithItsExitCodeRecordedNothingOfItsLogAndNoPush(): void
    {
        $this->runner = $this->committingRunner();
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "failed 2\n", RunCheckJob::LOG => "PLANT-log tests failed\n"]);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame('the check command failed (exit code 2)', $outcome->failure);
        self::assertSame([BuildStep::Task, BuildStep::Mirror, BuildStep::Clone, BuildStep::BuildJob, BuildStep::HandBackCheck], $outcome->passedSteps());
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check'], array_column($ledger->payloads(), 'step'));
        self::assertSame(['passed', 'passed', 'passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertSame('the check command failed (exit code 2)', $ledger->payloads()[5]['failure']);
        self::assertSame('failed_checks', $ledger->payloads()[5]['cause']);
        self::assertStringNotContainsString('PLANT', (string) json_encode($ledger->payloads()));
        self::assertSame([], glob($this->mirrors.'-hand-backs/*'));
        self::assertSame(array_fill(0, 6, LedgerEventKind::BuildStepEnded), $ledger->kinds());
        self::assertNull($this->remoteTip());
        self::assertSame(0, $this->changes->calls);
    }

    public function testAPrePushCheckThatConflictsWithCurrentMainEndsThereOnTheConflictRouteAndPushesNothing(): void
    {
        $this->runner = $this->committingRunner();
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "conflicts-with-main\n", RunCheckJob::LOG => "CONFLICT (content): PLANT-path.txt\n"]);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame('the branch conflicts with current main, so the check ran no step', $outcome->failure);
        self::assertSame($outcome->failure, $ledger->payloads()[5]['failure']);
        self::assertSame('conflict', $ledger->payloads()[5]['cause']);
        self::assertStringNotContainsString('PLANT', (string) json_encode($ledger->payloads()));
        self::assertNull($this->remoteTip());
        self::assertSame(0, $this->changes->calls);
    }

    public function testThePrePushCheckReadsTheMirrorUpdatedAfterTheBuildJobSoMainThatMovedDuringTheBuildIsInIt(): void
    {
        $this->runner = $this->runnerAfterWhich($this->committingRunner(), fn () => $this->remote->commitFile('moved.txt', 'main moved'));
        $mainInTheMirror = null;
        $this->checkRunner = self::createStub(JobRunner::class);
        $this->checkRunner->method('run')->willReturnCallback(function (JobSpec $spec) use (&$mainInTheMirror): JobResult {
            $mainInTheMirror = $this->git(['rev-parse', 'HEAD'], $spec->inputs[0]->hostPath);

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([RunCheckJob::RESULT => "passed\n", RunCheckJob::LOG => "ok\n"]));
        });

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertNull($outcome->failure);
        self::assertSame($this->git(['rev-parse', 'HEAD'], $this->remote->path), $mainInTheMirror);
    }

    public function testAMirrorThatCannotBeUpdatedBeforeThePrePushCheckEndsThereAndRunsNoCheckJob(): void
    {
        $moved = $this->remote->path.'-moved';
        $this->runner = $this->runnerAfterWhich($this->committingRunner(), fn () => rename($this->remote->path, $moved));

        $ledger = new InMemoryLedger();

        try {
            $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));
        } finally {
            rename($moved, $this->remote->path);
        }

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertNotNull($outcome->failure);
        self::assertArrayNotHasKey('cause', $ledger->payloads()[5]);
        self::assertNull($this->checked);
        self::assertNull($this->remoteTip());
    }

    public function testThePrePushRowOfACheckJobThatRanRecordsTheJobsSeconds(): void
    {
        $this->runner = $this->committingRunner();
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "failed 2\n"], 90);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame(90, $this->stepsIn($ledger)[5]['check_seconds'] ?? null);
    }

    public function testAPullRequestTextMissAfterAPassedCheckJobKeepsTheJobsSecondsInThePrePushRow(): void
    {
        $this->runner = $this->committingRunner(text: "feat: task 7\n\n- E1: red\n");
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [$this->taskWithEvidence()])->run($this->request(7, $this->remote->path));

        self::assertNotNull($outcome->failure);
        self::assertSame(0, $this->stepsIn($ledger)[5]['check_seconds'] ?? null);
    }

    public function testThePrePushRowOfAMirrorThatCannotBeUpdatedRecordsNoCheckRun(): void
    {
        $moved = $this->remote->path.'-moved';
        $this->runner = $this->runnerAfterWhich($this->committingRunner(), fn () => rename($this->remote->path, $moved));
        $ledger = new InMemoryLedger();

        try {
            $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));
        } finally {
            rename($moved, $this->remote->path);
        }

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertArrayNotHasKey('check_seconds', $this->stepsIn($ledger)[5]);
    }

    public function testACheckJobThatLeavesNoResultEndsAtThePrePushCheckWithFixedText(): void
    {
        $this->runner = $this->committingRunner();
        $this->checkRunner = $this->checkLeaving([RunCheckJob::LOG => "PLANT-log\n"]);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame(CheckVerdict::NoResult->reason(), $outcome->failure);
        self::assertSame(CheckVerdict::NoResult->reason(), $ledger->payloads()[5]['failure']);
        self::assertSame('failed_checks', $ledger->payloads()[5]['cause']);
    }

    public function testACheckJobTheRunnerRefusesEndsAtThePrePushCheckWithItsMessage(): void
    {
        $this->runner = $this->committingRunner();
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(JobRefused::forLimits());
        $this->checkRunner = $runner;
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame('A job needs a positive memory limit, CPU share and run time.', $outcome->failure);
        self::assertSame(['passed', 'passed', 'passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertSame([], glob($this->mirrors.'-hand-backs/*'));
    }

    public function testACheckJobWhoseProcessTimesOutEndsAtThePrePushCheckWithFixedWords(): void
    {
        $this->runner = $this->committingRunner();
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(new ProcessTimedOutException(new Process(['docker', 'run', 'PLANT-command'], timeout: 60), ProcessTimedOutException::TYPE_GENERAL));
        $this->checkRunner = $runner;
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame('the pre-push check timed out after 60 seconds', $outcome->failure);
        self::assertSame('the pre-push check timed out after 60 seconds', $ledger->payloads()[5]['failure']);
    }

    public function testABundleFileThatCannotBeRemovedAfterThePrePushCheckFailsItWithTheRemovalFailure(): void
    {
        $this->runner = $this->committingRunner();
        $this->handBackFiles = $this->filesThatCannotRemoveAfter(2, 'Failed to remove file "handback.bundle": Permission denied');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame('Failed to remove file "handback.bundle": Permission denied', $outcome->failure);
        self::assertSame(['passed', 'passed', 'passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
    }

    public function testABundleTheHandBackCheckRefusesEndsThereWithItsRefusalRecordedAndNoLaterStepRuns(): void
    {
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertSame(HandBackRefusal::Unreadable->reason(), $outcome->failure);
        self::assertSame([BuildStep::Task, BuildStep::Mirror, BuildStep::Clone, BuildStep::BuildJob], $outcome->passedSteps());
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check'], array_column($ledger->payloads(), 'step'));
        self::assertSame(['passed', 'passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertSame(HandBackRefusal::Unreadable->reason(), $ledger->payloads()[4]['failure']);
        self::assertSame([], glob($this->mirrors.'-hand-backs/*'));
    }

    public function testABundleTheHandBackCheckRefusesRecordsTheFailedChecksCause(): void
    {
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertSame('failed_checks', $ledger->payloads()[4]['cause']);
        self::assertArrayNotHasKey('cause', $ledger->payloads()[3]);
    }

    public function testABundleOfAnotherBranchEndsAtTheHandBackCheckWithItsRefusal(): void
    {
        $this->runner = $this->committingRunner('feat/other');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertSame(HandBackRefusal::NamesAnotherRef->reason(), $outcome->failure);
        self::assertSame('failed', $ledger->payloads()[4]['outcome']);
        self::assertFileDoesNotExist($this->clone.'/b.txt');
    }

    public function testAGitCallKilledInTheHandBackCheckEndsThereWithFixedWordsAsItsRecordedFailure(): void
    {
        $this->runner = $this->committingRunner();
        $this->programs = new ProgramOnPath();
        $this->programs->killOn('git', 'unbundle');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertSame('the hand-back check was killed by signal 15', $outcome->failure);
        self::assertSame(['passed', 'passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertSame('the hand-back check was killed by signal 15', $ledger->payloads()[4]['failure']);
        self::assertFileDoesNotExist($this->clone.'/b.txt');
        self::assertSame([], glob($this->mirrors.'-hand-backs/*'));
    }

    public function testAGitCallKilledWhileTheCloneTakesTheCheckedHeadEndsAtTheHandBackCheckWithFixedWords(): void
    {
        $this->runner = $this->committingRunner();
        $this->programs = new ProgramOnPath();
        $this->programs->killOn('git', '--hard');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertSame('git was killed by signal 15', $outcome->failure);
        self::assertSame('git was killed by signal 15', $ledger->payloads()[4]['failure']);
    }

    public function testAHandBackCheckWhoseScannerCannotRunEndsThereWithItsMessage(): void
    {
        $this->runner = $this->committingRunner();
        $this->scanner = $this->mirrors.'-no-scanner';
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertStringContainsString('secret scan', (string) $outcome->failure);
        self::assertSame(['passed', 'passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertSame([], glob($this->mirrors.'-hand-backs/*'));
    }

    public function testABundleFolderThatCannotBeCreatedEndsAtTheHandBackCheckWithItsMessage(): void
    {
        touch($this->mirrors.'-hand-backs');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertStringContainsString('-hand-backs', (string) $outcome->failure);
        self::assertSame('failed', $ledger->payloads()[4]['outcome']);
    }

    public function testARefusedBundleWhoseFileCannotBeRemovedEndsAtTheHandBackCheckWithTheRemovalFailureRecorded(): void
    {
        $this->handBackFiles = $this->filesThatCannotRemove('Failed to remove file "handback.bundle": Permission denied');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertSame('Failed to remove file "handback.bundle": Permission denied', $outcome->failure);
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check'], array_column($ledger->payloads(), 'step'));
        self::assertSame(['passed', 'passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertSame('Failed to remove file "handback.bundle": Permission denied', $ledger->payloads()[4]['failure']);
    }

    public function testAnAcceptedBundleWhoseFileCannotBeRemovedFailsTheHandBackCheckWithTheRemovalFailureRecorded(): void
    {
        $this->runner = $this->committingRunner();
        $this->handBackFiles = $this->filesThatCannotRemove('Failed to remove file "handback.bundle": Permission denied');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertSame('Failed to remove file "handback.bundle": Permission denied', $outcome->failure);
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check'], array_column($ledger->payloads(), 'step'));
        self::assertSame(['passed', 'passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertSame('Failed to remove file "handback.bundle": Permission denied', $ledger->payloads()[4]['failure']);
        self::assertStringEqualsFile($this->clone.'/b.txt', 'two');
    }

    public function testABundleThatCannotBeWrittenEndsAtTheHandBackCheckAndLeavesNoFileBehind(): void
    {
        $this->handBackFiles = $this->filesThatCannotWrite('disk full');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertSame('disk full', $outcome->failure);
        self::assertSame(['passed', 'passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertSame([], glob($this->mirrors.'-hand-backs/*'));
    }

    public function testABuildJobThatHandsBackNoCommitEndsAtTheBuildJobStepWithItsVerdictRecorded(): void
    {
        new Filesystem()->remove($this->output.'/'.RunBuildJob::BUNDLE);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        self::assertSame(BuildVerdict::NoCommits->reason(), $outcome->failure);
        self::assertSame([BuildStep::Task, BuildStep::Mirror, BuildStep::Clone], $outcome->passedSteps());
        self::assertSame(['task', 'mirror', 'clone', 'build_job'], array_column($ledger->payloads(), 'step'));
        self::assertSame(['passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertSame(BuildVerdict::NoCommits->reason(), $ledger->payloads()[3]['failure']);
    }

    public function testABuildJobWithoutAPassForItsGatewayFailsTheBuildJobStepNamingThePass(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturn(new JobResult(new JobEnd(JobCause::Exited, RunBuildJob::NO_GATEWAY_PASS), OutputFiles::of([RunBuildJob::LOG => "the login gateway has no pass\n"])));
        $this->runner = $runner;
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::BuildJob, 'the build job had no pass for its login gateway'], [$outcome->last, $outcome->failure]);
        self::assertSame(['build_job', 'failed', 'the build job had no pass for its login gateway'], [$ledger->payloads()[3]['step'], $ledger->payloads()[3]['outcome'], $ledger->payloads()[3]['failure']]);
        self::assertNull($this->remoteTip());
    }

    public function testAQuestionThatBreaksTheQuestionRuleEndsAtTheBuildJobStepWithItsVerdictAndParksNothing(): void
    {
        new Filesystem()->dumpFile($this->output.'/'.RunBuildJob::QUESTION, '{"question":"PLANT-question","choices":[],"recommendation":"x"}');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        self::assertSame(BuildVerdict::QuestionRefused->reason(), $outcome->failure);
        self::assertFalse($outcome->parked());
        self::assertSame(['passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertSame(BuildVerdict::QuestionRefused->reason(), $ledger->payloads()[3]['failure']);
        self::assertStringNotContainsString('PLANT', (string) json_encode($ledger->payloads()));
    }

    public function testAQuestionTheDatabaseDoesNotStoreEndsAtTheBuildJobStepFailedWithFixedWordsAndRunsNoLaterStep(): void
    {
        new Filesystem()->dumpFile($this->output.'/'.RunBuildJob::QUESTION, '{"question":"PLANT-question?","choices":["a","b"],"recommendation":"a"}');
        $this->parkedRows = ParkedTaskTable::unopenable($this->mirrors.'-missing');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        self::assertSame('Issue 7 of project "alpha" was not parked: the database did not store its question', $outcome->failure);
        self::assertFalse($outcome->parked());
        self::assertSame([BuildStep::Task, BuildStep::Mirror, BuildStep::Clone], $outcome->passedSteps());
        self::assertSame(['task', 'mirror', 'clone', 'build_job'], array_column($ledger->payloads(), 'step'));
        self::assertSame(['passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertSame($outcome->failure, $ledger->payloads()[3]['failure']);
        self::assertStringNotContainsString('PLANT', (string) json_encode($ledger->payloads()));
        self::assertSame([], glob($this->mirrors.'-hand-backs/*'));
    }

    public function testABuildJobWithoutPullRequestTextEndsAtTheBuildJobStep(): void
    {
        new Filesystem()->remove($this->output.'/'.RunBuildJob::PULL_REQUEST_TEXT);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        self::assertSame(BuildVerdict::NoPullRequestText->reason(), $outcome->failure);
        self::assertSame('failed', $ledger->payloads()[3]['outcome']);
    }

    public function testABareInvalidArgumentExceptionFromTheBuildJobPassesThrough(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(new InvalidArgumentException('a bug in the build job'));
        $this->runner = $runner;

        $this->expectExceptionObject(new InvalidArgumentException('a bug in the build job'));

        (void) $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));
    }

    public function testABuildJobTheRunnerRefusesEndsAtTheBuildJobStepWithItsMessage(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(JobRefused::forLimits());
        $this->runner = $runner;
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        self::assertSame('A job needs a positive memory limit, CPU share and run time.', $outcome->failure);
        self::assertSame(['passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
    }

    public function testAProjectWithoutRoutingRulesEndsAtTheBuildJobStepAndNoJobRuns(): void
    {
        $runner = $this->createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');
        $this->runner = $runner;
        $this->routing = new ConfiguredBuildRouting([], new ModelRouting());
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        self::assertStringContainsString('"alpha"', (string) $outcome->failure);
        self::assertSame(['task', 'mirror', 'clone', 'build_job'], array_column($ledger->payloads(), 'step'));
        self::assertSame('failed', $ledger->payloads()[3]['outcome']);
    }

    public function testATierOnAProviderOtherThanClaudeCodeEndsAtTheBuildJobStepAndNoJobRuns(): void
    {
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('resolve')->willReturn(new ResolvedModel(Provider::Anthropic, 'claude-sonnet-5-5'));
        $this->tiers = $tiers;
        $runner = $this->createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');
        $this->runner = $runner;
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        self::assertStringContainsString('needs provider "claude_code"', (string) $outcome->failure);
        self::assertSame(['passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
    }

    public function testATierOnAnotherProviderWithoutAClaudeCodeAccountNamesTheProviderAndPicksNoLogin(): void
    {
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('resolve')->willReturn(new ResolvedModel(Provider::Anthropic, 'claude-sonnet-5-5'));
        $this->tiers = $tiers;
        $logins = $this->createMock(AccountLogins::class);
        $logins->expects(self::never())->method('claudeCode')->willThrowException(new NoAccountEnabled(Provider::ClaudeCode));
        $this->logins = $logins;
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        $refusal = new UnsupportedBuildProvider('alpha', Tier::Standard, Provider::Anthropic)->getMessage();
        self::assertSame([BuildStep::BuildJob, $refusal], [$outcome->last, $outcome->failure]);
        self::assertSame($refusal, $ledger->payloads()[3]['failure']);
    }

    public function testABuildPicksOneAccountAndGivesItsLoginToTheJobsProxyAlone(): void
    {
        $logins = $this->createMock(AccountLogins::class);
        $logins->expects(self::once())->method('claudeCode')->willReturn(new AccountLogin(new Account(Provider::ClaudeCode, 'team'), 'PLANT-login'));
        $this->logins = $logins;
        $ran = null;
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec) use (&$ran): JobResult {
            $ran = $spec;

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([]));
        });
        $this->runner = $runner;

        (void) $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertInstanceOf(JobSpec::class, $ran);
        self::assertSame('PLANT-login', $ran->egress->login?->token());
        self::assertStringNotContainsString('PLANT-login', implode("\n", [...$ran->command]));
    }

    public function testACloneThatIsNoFolderAnymoreEndsAtTheBuildJobStepAndNoJobRuns(): void
    {
        $clone = $this->clone;
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('resolve')->willReturnCallback(static function () use ($clone): ResolvedModel {
            new Filesystem()->remove($clone);

            return new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5');
        });
        $this->tiers = $tiers;
        $runner = $this->createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');
        $this->runner = $runner;
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        self::assertStringContainsString('is no folder', (string) $outcome->failure);
        self::assertSame(['passed', 'passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
    }

    public function testTheBuildJobRunsInTheCloneOnTheBranchAndImageWithTheTaskAsItsFencedBrief(): void
    {
        $ran = null;
        $prompt = '';
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec) use (&$ran, &$prompt): JobResult {
            $ran = $spec;
            $prompt = (string) file_get_contents($spec->inputs[1]->hostPath);

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([]));
        });
        $this->runner = $runner;

        (void) $this->taskOf(new InMemoryLedger(), [Issues::task(7, with: ['body' => 'PLANT-body'])])->run($this->request(7, $this->remote->path));

        self::assertInstanceOf(JobSpec::class, $ran);
        self::assertSame([realpath($this->clone), RunBuildJob::CLONE], [$ran->inputs[0]->hostPath, $ran->inputs[0]->containerPath]);
        self::assertSame(self::IMAGE, $ran->image);
        self::assertSame('feat/task', [...$ran->command][6]);
        self::assertStringContainsString(new Fence()->wrap(UntrustedSource::Task, "Task 7\n\nPLANT-body")->rendered(), $prompt);
    }

    public function testABugTaskWithAllFourPartsReachesTheBuildJobWithTheTestFirstInstruction(): void
    {
        $prompt = '';
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec) use (&$prompt): JobResult {
            $prompt = (string) file_get_contents($spec->inputs[1]->hostPath);

            return new JobResult(new JobEnd(JobCause::Exited, 0), new JobOutput());
        });
        $this->runner = $runner;
        $body = "**When:** a\n**Today:** b\n**Expected:** c\n**Must keep working:** d";

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7, ['intakt', 'bug'], ['body' => $body])])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        self::assertStringContainsString('write that test first', $prompt);
    }

    public function testABugHeadWhoseTestFailsOnTheBaseAndPassesOnTheHeadGoesOnToThePushAndReview(): void
    {
        $this->runner = $this->committingRunner();
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "passed\n"]);
        $this->regressionTests = $this->regressionRuns(new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Failed, RegressionRun::Passed));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7, ['intakt', 'bug'], ['body' => self::BUG_BODY])])->run($this->request(7, $this->remote->path));

        self::assertContains(BuildStep::PrePushCheck, $outcome->passedSteps());
        self::assertNotSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertNotNull($this->remoteTip());
        self::assertSame("## Evidence\n\n- Regression tests: `tests/FooTest.php`\n- On the base: failed\n- On the head: passed", $this->changes->text?->body);
    }

    public function testABugHeadWhoseBodyHasASetextEvidenceHeadingGetsTheRegressionLinesInThatSection(): void
    {
        $this->runner = $this->committingRunner(text: "fix: task 7\n\nSummary.\n\n    Evidence\n---\n\nEvidence\n--------\n\n- E1: shown\n\nFollow-ups\n----------\n\n- none\n");
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "passed\n"]);
        $this->regressionTests = $this->regressionRuns(new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Failed, RegressionRun::Passed));

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7, ['intakt', 'bug'], ['body' => self::BUG_BODY])])->run($this->request(7, $this->remote->path));

        self::assertContains(BuildStep::Push, $outcome->passedSteps());
        self::assertSame("Summary.\n\n    Evidence\n---\n\nEvidence\n--------\n\n- E1: shown\n\n- Regression tests: `tests/FooTest.php`\n- On the base: failed\n- On the head: passed\n\nFollow-ups\n----------\n\n- none", $this->changes->text?->body);
    }

    public function testABugHeadWhoseBodyHasAnEvidenceHeadingAfterAnHtmlBlockGetsTheRegressionLinesInThatSection(): void
    {
        $this->runner = $this->committingRunner(text: "fix: task 7\n\n<div>\n## Evidence\n\n## Evidence\n\n- E1: shown\n");
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "passed\n"]);
        $this->regressionTests = $this->regressionRuns(new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Failed, RegressionRun::Passed));

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7, ['intakt', 'bug'], ['body' => self::BUG_BODY])])->run($this->request(7, $this->remote->path));

        self::assertContains(BuildStep::Push, $outcome->passedSteps());
        self::assertSame("<div>\n## Evidence\n\n## Evidence\n\n- E1: shown\n\n- Regression tests: `tests/FooTest.php`\n- On the base: failed\n- On the head: passed", $this->changes->text?->body);
    }

    public function testAFeatureHeadIsPushedWithItsBodyUnchanged(): void
    {
        $this->runner = $this->committingRunner();
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "passed\n"]);
        $this->regressionTests = $this->regressionRuns(new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Failed, RegressionRun::Passed));

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7, ['intakt', 'feature'], ['body' => self::BUG_BODY])])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PullRequest, $outcome->last);
        self::assertSame('', $this->changes->text?->body);
    }

    public function testABugHeadWhoseTestPassesOnTheBaseEndsAtThePrePushCheckWithTheReasonAndPushesNothing(): void
    {
        $this->runner = $this->committingRunner();
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "passed\n"]);
        $this->regressionTests = $this->regressionRuns(new RegressionRuns(new Paths('tests/FooTest.php'), RegressionRun::Passed, RegressionRun::Passed));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7, ['intakt', 'bug'], ['body' => self::BUG_BODY])])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame('the new test of a bug also passes on the base, so it proves nothing', $outcome->failure);
        self::assertSame('failed', $ledger->payloads()[5]['outcome']);
        self::assertSame($outcome->failure, $ledger->payloads()[5]['failure']);
        self::assertNull($this->remoteTip());
    }

    public function testABugHeadWithoutANewTestEndsAtThePrePushCheckWithTheReasonAndPushesNothing(): void
    {
        $this->runner = $this->committingRunner();
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "passed\n"]);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7, ['intakt', 'bug'], ['body' => self::BUG_BODY])])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
        self::assertSame('the head of a bug adds no regression test', $outcome->failure);
        self::assertSame('failed', $ledger->payloads()[5]['outcome']);
        self::assertSame($outcome->failure, $ledger->payloads()[5]['failure']);
        self::assertNull($this->remoteTip());
    }

    public function testATierLabelOfTheIssueChoosesTheBuildsTier(): void
    {
        $tiers = $this->createMock(TierResolver::class);
        $tiers->expects(self::atLeastOnce())->method('resolve')->with('alpha', Tier::Strong)->willReturn(new ResolvedModel(Provider::ClaudeCode, 'claude-opus-5-5'));
        $this->tiers = $tiers;

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7, ['intakt', 'model:strong'])])->run($this->request(7, $this->remote->path));

        self::assertContains(BuildStep::BuildJob, $outcome->passedSteps());
    }

    public function testAFailedCloneStepRunsNoBuildJob(): void
    {
        mkdir($this->clone);
        $runner = $this->createMock(JobRunner::class);
        $runner->expects(self::never())->method('run');
        $this->runner = $runner;
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Clone, $outcome->last);
        self::assertSame(['task', 'mirror', 'clone'], array_column($ledger->payloads(), 'step'));
    }

    public function testAnIssueTheForgeDoesNotListEndsAtTheTaskStepAndNoMirrorIsMade(): void
    {
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(8)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Task, $outcome->last);
        self::assertSame('project "alpha" has no open issue 7', $outcome->failure);
        self::assertSame([], $outcome->passedSteps());
        self::assertSame(['task'], array_column($ledger->payloads(), 'step'));
        self::assertSame('failed', $ledger->payloads()[0]['outcome']);
        self::assertDirectoryDoesNotExist($this->mirrors);
    }

    public function testEveryStepRowOfARunCarriesOneRunIdAndAnotherRunOfTheTaskAnother(): void
    {
        $this->runner = $this->committingRunner();
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "failed 2\n", RunCheckJob::LOG => "tests failed\n"]);
        $ledger = new InMemoryLedger();
        (void) $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        (void) $this->taskOf($ledger, [Issues::task(8)])->run($this->request(7, $this->remote->path));

        $runs = array_values(array_filter(array_column($ledger->payloads(), 'run'), is_string(...)));
        self::assertCount(7, $runs);
        self::assertCount(1, array_unique(array_slice($runs, 0, 6)));
        self::assertNotSame($runs[0], $runs[6]);
    }

    public function testTheIssueReadAndTheTaskRowHappenWhileTheTasksStartLockIsHeld(): void
    {
        $held = [];
        $reads = self::createStub(IssueReads::class);
        $reads->method('readOpen')->willReturnCallback(function () use (&$held): null {
            $held['read'] = !$this->startLockOf(7)->acquire(false);

            return null;
        });
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturnCallback(function () use (&$held): AppendResult {
            $held['row'] = !$this->startLockOf(7)->acquire(false);

            return AppendResult::appended(Uuid::v4());
        });

        (void) $this->buildTask($reads, $this->checkout(), $ledger)->run($this->request(7, $this->remote->path));

        self::assertSame(['read' => true, 'row' => true], $held);
        self::assertTrue($this->startLockOf(7)->acquire(false));
    }

    public function testTheStartLockOfAnotherTaskDoesNotHoldTheRunBack(): void
    {
        $other = $this->startLockOf(8);
        self::assertTrue($other->acquire(false));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [])->run($this->request(7, $this->remote->path));

        self::assertSame('project "alpha" has no open issue 7', $outcome->failure);
        self::assertSame(['task'], array_column($ledger->payloads(), 'step'));
    }

    public function testAStartLockThatCannotBeTakenFailsTheTaskStepWithFixedWordsAndReadsNoIssue(): void
    {
        $store = self::createStub(PersistingStoreInterface::class);
        $store->method('save')->willThrowException(new RuntimeException('lock folder var/PLANT-locks is not writable'));
        $this->locks = new LockFactory($store);
        $reads = $this->createMock(IssueReads::class);
        $reads->expects(self::never())->method('readOpen');
        $ledger = new InMemoryLedger();

        $outcome = $this->buildTask($reads, $this->checkout(), $ledger)->run($this->request(7, $this->remote->path));

        self::assertSame(BuildTask::START_NOT_LOCKED, $outcome->failure);
        self::assertSame(BuildStep::Task, $outcome->last);
        self::assertSame([['task', 'failed', BuildTask::START_NOT_LOCKED]], array_map(static fn (array $row): array => [$row['step'], $row['outcome'], $row['failure']], $ledger->payloads()));
    }

    public function testAStartLockHeldByAnotherRunOfTheTaskFailsTheTaskStepAtOnceAndRunsNoOtherStep(): void
    {
        $other = $this->startLockOf(7);
        self::assertTrue($other->acquire(false));
        $reads = $this->createMock(IssueReads::class);
        $reads->expects(self::never())->method('readOpen');
        $ledger = new InMemoryLedger();

        $outcome = $this->buildTask($reads, $this->checkout(), $ledger)->run($this->request(7, $this->remote->path));

        self::assertTrue($other->isAcquired());
        self::assertSame(BuildTask::START_BUSY, $outcome->failure);
        self::assertSame(BuildStep::Task, $outcome->last);
        self::assertSame([['task', 'failed', BuildTask::START_BUSY]], array_map(static fn (array $row): array => [$row['step'], $row['outcome'], $row['failure']], $ledger->payloads()));
        self::assertDirectoryDoesNotExist($this->mirrors);
    }

    // Probed as each step's row is appended; the mirror step fails, so the run ends there.
    public function testATaskCountsAsRunningOnlyWhileItsRunWorksOnTheStepsAfterTheTask(): void
    {
        $running = new LockedTaskRuns($this->locks);
        $probes = [];
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturnCallback(static function () use ($running, &$probes): AppendResult {
            $probes[] = [$running->isRunning('alpha', 7), $running->isRunning('alpha', 8)];

            return AppendResult::appended(Uuid::v7());
        });

        $outcome = $this->buildTask($this->listing([Issues::task(7)]), $this->checkout(), $ledger)->run($this->request(7, $this->remote->path.'-gone'));

        self::assertSame(BuildStep::Mirror, $outcome->last);
        self::assertSame([[false, false], [true, false]], $probes);
        self::assertFalse($running->isRunning('alpha', 7));
    }

    public function testTheStartLockKeyOfOneProjectsTaskIsNotThatOfAnotherProjectWhoseNameRunsOn(): void
    {
        self::assertNotSame(BuildRun::runLockKeyOf('alpha:1', 2), BuildRun::runLockKeyOf('alpha', 12));
        self::assertNotSame(new BuildRun('alpha:1', 2, 'a')->startLockKey(), new BuildRun('alpha', 12, 'a')->startLockKey());
        self::assertNotSame(new BuildRun('alpha', 7, 'a')->startLockKey(), new BuildRun('alpha', 8, 'a')->startLockKey());
    }

    public function testTheTaskIsReadThroughTheSingleIssueReadNeverTheListing(): void
    {
        $reads = $this->createMock(IssueReads::class);
        $reads->expects(self::once())->method('readOpen')->with('alpha', 7)->willReturn(null);
        $reads->expects(self::never())->method('listOpen');

        $outcome = $this->buildTask($reads, $this->checkout(), new InMemoryLedger())->run($this->request(7, $this->remote->path));

        self::assertSame('project "alpha" has no open issue 7', $outcome->failure);
    }

    public function testAForgeThatCannotBeReadEndsAtTheTaskStepWithItsMessage(): void
    {
        $reads = self::createStub(IssueReads::class);
        $reads->method('readOpen')->willThrowException(new ForgeReadFailed('GitHub answered 500'));
        $ledger = new InMemoryLedger();

        $outcome = $this->buildTask($reads, $this->checkout(), $ledger)->run($this->request(7, $this->remote->path));

        self::assertSame('GitHub answered 500', $outcome->failure);
        self::assertSame(['task'], array_column($ledger->payloads(), 'step'));
        self::assertDirectoryDoesNotExist($this->mirrors);
    }

    public function testAMirrorThatCannotBeUpdatedEndsAtTheMirrorStepAndNoCloneIsMade(): void
    {
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->mirrors.'-missing-remote'));

        self::assertSame(BuildStep::Mirror, $outcome->last);
        self::assertSame([BuildStep::Task], $outcome->passedSteps());
        self::assertSame(['task', 'mirror'], array_column($ledger->payloads(), 'step'));
        self::assertSame(['passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertNotEmpty($ledger->payloads()[1]['failure']);
        self::assertDirectoryDoesNotExist($this->clone);
    }

    public function testAMirrorsFolderThatCannotBeCreatedEndsAtTheMirrorStepWithItsFailureRecorded(): void
    {
        touch($this->mirrors);
        $ledger = new InMemoryLedger();
        $task = $this->buildTask($this->listing([Issues::task(7)]), $this->checkoutIn($this->mirrors.'/mirrors'), $ledger);

        try {
            $outcome = $task->run($this->request(7, $this->remote->path));
        } finally {
            unlink($this->mirrors);
        }

        self::assertSame(BuildStep::Mirror, $outcome->last);
        self::assertTrue($outcome->failed());
        self::assertSame(['task', 'mirror'], array_column($ledger->payloads(), 'step'));
        self::assertSame('failed', $ledger->payloads()[1]['outcome']);
        self::assertDirectoryDoesNotExist($this->clone);
    }

    public function testAMirrorWhoseAttributesFileIsRefusedEndsAtTheMirrorStepWithItsFailureRecorded(): void
    {
        $mirrors = new Mirrors($this->mirrors);
        $this->mirrorUpdate($mirrors, new InMemoryStore())->update('alpha', $this->remote->path);
        new Filesystem()->dumpFile($mirrors->pathOf('alpha').'/info/attributes', '*.txt text');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Mirror, $outcome->last);
        self::assertStringContainsString('info/attributes', (string) $outcome->failure);
        self::assertSame(['task', 'mirror'], array_column($ledger->payloads(), 'step'));
        self::assertSame(['passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertDirectoryDoesNotExist($this->clone);
    }

    public function testADiskThatFallsBelowAFloorAfterTheBuildJobDoesNotHoldThePrePushCheckOfThatBuild(): void
    {
        $reader = new ControlledFreeSpaceReader();
        $this->disk = new FlooredDiskSpace($reader, 10, 10);
        $this->runner = $this->runnerAfterWhich($this->committingRunner(), static fn () => $reader->report(0, 100));
        $checked = false;
        $this->checkRunner = self::createStub(JobRunner::class);
        $this->checkRunner->method('run')->willReturnCallback(static function () use (&$checked): JobResult {
            $checked = true;

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([RunCheckJob::RESULT => "failed 2\n", RunCheckJob::LOG => "tests failed\n"]));
        });

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertTrue($checked, (string) $outcome->failure);
        self::assertSame(BuildStep::PrePushCheck, $outcome->last);
    }

    public function testAFreeSpaceReaderThatThrowsAtTheMirrorsFolderEndsAtTheMirrorStepWithItsFailureRecorded(): void
    {
        new Filesystem()->mkdir($this->mirrors);
        $this->disk = $this->diskUnreadableAt($this->mirrors);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Mirror, $outcome->last);
        self::assertStringEndsWith(sprintf('The free space of %s cannot be read: the file system is gone.', $this->mirrors), (string) $outcome->failure);
        self::assertSame(['task', 'mirror'], array_column($ledger->payloads(), 'step'));
        self::assertSame(['passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertDirectoryDoesNotExist($this->clone);
    }

    public function testAFreeSpaceReaderThatThrowsAtTheClonesFolderEndsAtTheCloneStepWithItsFailureRecorded(): void
    {
        new Filesystem()->mkdir($this->mirrors);
        $this->disk = $this->diskUnreadableAt(dirname($this->clone));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Clone, $outcome->last);
        self::assertStringEndsWith(sprintf('The free space of %s cannot be read: the file system is gone.', dirname($this->clone)), (string) $outcome->failure);
        self::assertSame(['task', 'mirror', 'clone'], array_column($ledger->payloads(), 'step'));
        self::assertSame(['passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertDirectoryDoesNotExist($this->clone);
    }

    public function testAMirrorLockThatCannotBeAcquiredEndsAtTheMirrorStepWithItsFailureRecorded(): void
    {
        $locks = self::createStub(PersistingStoreInterface::class);
        $locks->method('save')->willThrowException(new LockStorageException('the store is down'));
        $ledger = new InMemoryLedger();
        $task = $this->buildTask($this->listing([Issues::task(7)]), $this->checkoutWith(new Mirrors($this->mirrors), $locks), $ledger);

        $outcome = $task->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Mirror, $outcome->last);
        self::assertSame('Failed to acquire the "git-mirror-alpha" lock.', $outcome->failure);
        self::assertSame(['task', 'mirror'], array_column($ledger->payloads(), 'step'));
        self::assertSame(['passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertDirectoryDoesNotExist($this->clone);
    }

    public function testAGitCallKilledInTheMirrorStepEndsThereWithFixedWordsAsItsRecordedFailure(): void
    {
        $this->programs = new ProgramOnPath();
        $this->programs->killOn('git', '--remove-section');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Mirror, $outcome->last);
        self::assertSame('git was killed by signal 15', $outcome->failure);
        self::assertSame(['task', 'mirror'], array_column($ledger->payloads(), 'step'));
        self::assertSame('git was killed by signal 15', $ledger->payloads()[1]['failure']);
        self::assertDirectoryDoesNotExist($this->clone);
    }

    public function testAGitCallKilledInTheCloneStepEndsThereWithFixedWordsAndNoCloneIsLeft(): void
    {
        $this->programs = new ProgramOnPath();
        $this->programs->killOn('git', 'checkout');
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Clone, $outcome->last);
        self::assertSame('git was killed by signal 15', $outcome->failure);
        self::assertSame(['task', 'mirror', 'clone'], array_column($ledger->payloads(), 'step'));
        self::assertSame(['passed', 'passed', 'failed'], array_column($ledger->payloads(), 'outcome'));
        self::assertDirectoryDoesNotExist($this->clone);
    }

    public function testACloneFolderWhoseRepositoryHasAnAttributesFileEndsAtTheCloneStep(): void
    {
        new Filesystem()->dumpFile($this->remote->path.'/.git/info/attributes', '*.txt text');
        $ledger = new InMemoryLedger();
        $request = new BuildTaskRequest('alpha', 7, $this->remote->path, 'feat/task', $this->remote->path.'/clone', self::IMAGE);

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($request);

        self::assertSame(BuildStep::Clone, $outcome->last);
        self::assertStringContainsString('info/attributes', (string) $outcome->failure);
        self::assertSame(['task', 'mirror', 'clone'], array_column($ledger->payloads(), 'step'));
        self::assertSame('failed', $ledger->payloads()[2]['outcome']);
        self::assertDirectoryDoesNotExist($this->remote->path.'/clone');
    }

    public function testABuildCloneThatCannotBeMadeEndsAtTheCloneStepAndLeavesTheFolderAlone(): void
    {
        mkdir($this->clone);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildStep::Clone, $outcome->last);
        self::assertStringContainsString('the folder already exists', (string) $outcome->failure);
        self::assertSame([BuildStep::Task, BuildStep::Mirror], $outcome->passedSteps());
        self::assertSame(['task', 'mirror', 'clone'], array_column($ledger->payloads(), 'step'));
        self::assertSame('failed', $ledger->payloads()[2]['outcome']);
    }

    public function testABranchGitDoesNotAcceptEndsAtTheCloneStep(): void
    {
        $request = new BuildTaskRequest('alpha', 7, $this->remote->path, 'bad..name', $this->clone, self::IMAGE);

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($request);

        self::assertSame(BuildStep::Clone, $outcome->last);
        self::assertStringContainsString('is not a branch name git accepts', (string) $outcome->failure);
    }

    public function testALedgerThatDoesNotRecordAStepStopsTheRunBeforeTheNextStep(): void
    {
        $ledger = new InMemoryLedger(1);

        try {
            (void) $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));
            self::fail('the run must stop');
        } catch (BuildStepNotRecorded $failure) {
            self::assertStringContainsString('did not record the mirror step of issue 7', $failure->getMessage());
        }

        self::assertDirectoryDoesNotExist($this->clone);
    }

    public function testAReworkStartsItsBuildJobFromTheSentBackHeadOfThePullRequestsBranch(): void
    {
        $ledger = new InMemoryLedger();
        $sentBack = $this->sentBack($ledger);

        (void) $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame($sentBack, $this->jobStartedAt);
    }

    public function testAReworkWhoseChecksPassPushesANewHeadOnTopOfTheSentBackOneAndOpensNoSecondPullRequest(): void
    {
        $ledger = new InMemoryLedger();
        $sentBack = $this->sentBack($ledger);

        $outcome = $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame([BuildStep::Push, null, false], [$outcome->last, $outcome->failure, $outcome->parked()]);
        self::assertSame([BuildStep::Task, BuildStep::Mirror, BuildStep::Clone, BuildStep::BuildJob, BuildStep::HandBackCheck, BuildStep::PrePushCheck, BuildStep::Push], $outcome->passedSteps());
        self::assertSame($sentBack, trim($this->git(['rev-parse', 'feat/task^'], $this->remote->path)));
        self::assertSame('three', trim($this->git(['show', 'feat/task:c.txt'], $this->remote->path)));
        self::assertStringContainsString("\ngpgsig ", $this->git(['cat-file', 'commit', 'feat/task'], $this->remote->path));
        self::assertSame(1, $this->changes->opened);
    }

    public function testAReworkRecordsOneRowForEachStepItRanEndingAtThePushThatNamesNoNextStep(): void
    {
        $ledger = new InMemoryLedger();
        $this->sentBack($ledger);
        $before = count($this->stepsIn($ledger));

        (void) $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        $rows = array_slice($this->stepsIn($ledger), $before);
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push'], array_column($rows, 'step'));
        self::assertSame(array_fill(0, 7, 'passed'), array_column($rows, 'outcome'));
        self::assertSame(array_fill(0, 7, $rows[0]['run']), array_column($rows, 'run'));
        self::assertArrayNotHasKey('next', $rows[6]);
        self::assertSame(['feat/task', $this->remoteTip()], [$rows[6]['branch'], $rows[6]['head']]);
    }

    public function testAReworkStoppedAtALimitGoesOnFromTheHeadItPushedAndItsLastPushIsAccepted(): void
    {
        $ledger = new InMemoryLedger();
        $sentBack = $this->sentBack($ledger);
        $before = count($this->stepsIn($ledger));
        $this->logins = $this->loginsOf('default', 'team');
        $this->runner = $this->limitedBefore($this->reworkingRunner());

        $outcome = $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame([BuildStep::Push, null], [$outcome->last, $outcome->failure]);
        self::assertSame([$this->jobStartedAt, $sentBack], explode("\n", trim($this->git(['rev-parse', 'feat/task^', 'feat/task^^'], $this->remote->path))));
        self::assertSame(['three', 'unfinished'], [$this->git(['show', 'feat/task:c.txt'], $this->remote->path), $this->git(['show', 'feat/task:e.txt'], $this->remote->path)]);
        self::assertCount(7, array_slice($this->stepsIn($ledger), $before));
    }

    public function testAReworkStoppedBeforeItMergedAConflictingMainGoesOnAndOnlyItsFinishedHeadIsRefused(): void
    {
        $ledger = new InMemoryLedger();
        $this->sentBack($ledger);
        $this->remote->commitFile('e.txt', 'of main');
        $this->logins = $this->loginsOf('default', 'team');
        $this->runner = $this->limitedBefore($this->reworkingRunner());

        $outcome = $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame([BuildStep::Push, 'the branch conflicts with main, so nothing was pushed (conflicting paths: 1)'], [$outcome->last, $outcome->failure]);
        self::assertSame($this->jobStartedAt, $this->remoteTip());
        self::assertSame('unfinished', $this->git(['show', 'feat/task:e.txt'], $this->remote->path));
    }

    public function testAReworkThatNeedsAnOutsideChangeAfterAHandOffHoldsTheHeadItPushed(): void
    {
        $ledger = new InMemoryLedger();
        $sentBack = $this->sentBack($ledger);
        $this->logins = $this->loginsOf('default', 'team');
        $unchanged = self::createStub(JobRunner::class);
        $unchanged->method('run')->willReturn(new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([RunBuildJob::PULL_REQUEST_TEXT => "feat: task 7\n\nNeeds outside change: a release of the tool\n"])));
        $this->runner = $this->limitedBefore($unchanged);

        $outcome = $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame([BuildStep::BuildJob, HoldReason::RedCi], [$outcome->last, $outcome->hold]);
        self::assertNotSame($sentBack, $this->remoteTip());
        self::assertSame($this->remoteTip(), $outcome->pullRequestHead?->head->hash);
    }

    #[TestWith([null], 'its job is refused')]
    #[TestWith([BuildStopCause::NoProgress], 'it is stopped and fails at its end')]
    public function testABuildWhoseNextSessionCannotRunFailsWithItsStopCauseAndWhatTheStoppedOneSpentAndPushed(?BuildStopCause $cause): void
    {
        $this->logins = $this->loginsOf('default', 'team');
        $failure = $cause instanceof BuildStopCause ? JobEventNotRecorded::for('job_ended', 'the database is locked') : JobRefused::forLimits();
        $this->runner = $this->limitedBefore($this->runnerThatStopsAndFails($cause, $failure));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame(BuildJobOutcome::AT_A_LIMIT.', and its work could not be handed on: '.$failure->getMessage(), $outcome->failure);
        self::assertSame('unfinished', $this->git(['show', 'feat/task:e.txt'], $this->remote->path));
        $row = array_last($this->stepsIn($ledger));
        self::assertSame($cause?->value, $row['stop_cause'] ?? null);
        self::assertNotNull($row['usage'] ?? null);
    }

    public function testAStoppedSessionIsPushedAndWhatItSpentRecordedAlsoWhenTheCooldownStoreIsDown(): void
    {
        $this->cooldownStoreIsDown();
        $this->runner = $this->limitedBefore($this->reworkingRunner());
        $this->measureWeeks();
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::BuildJob, BuildJobOutcome::AT_A_LIMIT], [$outcome->last, $outcome->failure]);
        self::assertSame('unfinished', $this->git(['show', 'feat/task:e.txt'], $this->remote->path));
        self::assertNotNull(array_last($this->stepsIn($ledger))['usage'] ?? null);
        self::assertSame(['start claude_code.team', 'job', 'record claude_code.team 0.05'], $this->weekEvents);
    }

    public function testAFinishedBuildSucceedsAlsoWhenTheCooldownOfItsLimitedAccountCannotBeStored(): void
    {
        $this->cooldownStoreIsDown();
        $built = $this->committingRunner();
        $this->runner = self::createStub(JobRunner::class);
        $this->runner->method('run')->willReturnCallback(static fn (JobSpec $spec): JobResult => new JobResult(new JobEnd(JobCause::Exited, 0), $built->run($spec)->output, vendorLimit: new VendorLimit(null)));

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::PullRequest, null], [$outcome->last, $outcome->failure]);
    }

    public function testABuildLimitedOnEveryAccountItGetsEndsAfterTheMostHandOffs(): void
    {
        $started = 0;
        $this->logins = self::createStub(AccountLogins::class);
        $next = static function () use (&$started): AccountLogin {
            return new AccountLogin(new Account(Provider::ClaudeCode, 0 === ++$started % 2 ? 'team' : 'default'), 'PLANT-login');
        };
        $this->logins->method('claudeCode')->willReturnCallback($next);
        $this->logins->method('firstFreeOf')->willReturnCallback($next);
        $this->runner = self::createStub(JobRunner::class);
        $this->runner->method('run')->willReturn($this->limitedWithoutWork());
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::BuildJob, BuildJobOutcome::AT_A_LIMIT], [$outcome->last, $outcome->failure]);
        self::assertSame(1 + ContinuedBuildJob::MOST_HAND_OFFS, $started);
        self::assertSame(['task', 'mirror', 'clone', 'build_job'], array_column($this->stepsIn($ledger), 'step'));
    }

    /**
     * @param array<string, Provider|TierResolutionFailure> $others
     * @param list<Provider>                                $allowed
     */
    #[DataProvider('tiersBesideTheRoutedOne')]
    public function testALimitedBuildAsksOnlyForAccountsOfItsOwnAndStrongerTiersABuildCanRunOn(array $others, array $allowed): void
    {
        $this->mapTiers(['standard' => Provider::ClaudeCode, ...$others]);
        $this->logins = $this->createMock(AccountLogins::class);
        $this->logins->method('claudeCode')->willReturn(new AccountLogin(new Account(Provider::ClaudeCode, 'default'), 'PLANT-login'));
        $this->logins->expects(self::once())->method('firstFreeOf')->with($allowed, 'claude_code.default')->willReturn(null);
        $this->runner = self::createStub(JobRunner::class);
        $this->runner->method('run')->willReturn($this->limitedWithoutWork());

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::BuildJob, BuildJobOutcome::AT_A_LIMIT], [$outcome->last, $outcome->failure]);
    }

    /**
     * @return iterable<string, array{array<string, Provider|TierResolutionFailure>, list<Provider>}>
     */
    public static function tiersBesideTheRoutedOne(): iterable
    {
        yield 'a stronger tier of another vendor' => [['strong' => Provider::Codex], [Provider::ClaudeCode, Provider::Codex]];
        yield 'a stronger tier of the same vendor' => [['strong' => Provider::ClaudeCode], [Provider::ClaudeCode]];
        yield 'another vendor on a cheaper tier only' => [['strong' => Provider::ClaudeCode, 'light' => Provider::Codex], [Provider::ClaudeCode]];
        yield 'a vendor whose CLI no build runs' => [['strong' => Provider::OpenAi], [Provider::ClaudeCode]];
        yield 'a disabled vendor' => [['strong' => new TierProviderDisabled('alpha', Tier::Strong, 'it is disabled')], [Provider::ClaudeCode]];
        yield 'a tier the project does not map' => [['strong' => new TierNotMapped('alpha', Tier::Strong)], [Provider::ClaudeCode]];
    }

    public function testEachSessionRunsOnTheModelOfItsAccountsTierAndTheThirdOnTheRoutedTierAgain(): void
    {
        $this->mapTiers(['standard' => Provider::ClaudeCode, 'strong' => Provider::Codex]);
        $this->logins = $this->loginsInTurn(
            new AccountLogin(new Account(Provider::ClaudeCode, 'default'), 'PLANT-first'),
            new AccountLogin(new Account(Provider::Codex, 'default'), 'PLANT-file', new CodexSignIn('dummy-account', 'PLANT-second')),
            new AccountLogin(new Account(Provider::ClaudeCode, 'team'), 'PLANT-third'),
        );
        $sessions = [];
        $this->runner = self::createStub(JobRunner::class);
        $this->runner->method('run')->willReturnCallback(function (JobSpec $spec) use (&$sessions): JobResult {
            $sessions[] = [[...$spec->command][7], $spec->egress->login?->token()];

            return $this->limitedWithoutWork();
        });

        (void) $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([['claude_code-standard', 'PLANT-first'], ['codex-strong', 'PLANT-second'], ['claude_code-standard', 'PLANT-third']], $sessions);
    }

    public function testAThirdSessionReceivesTheFirstSessionsNoteAndConversationWhenTheSecondMadeNoCommit(): void
    {
        $idle = self::createStub(JobRunner::class);
        $idle->method('run')->willReturn($this->limitedWithoutWork());
        $this->logins = $this->loginsOf('default', 'team', 'default');
        $this->runner = $this->limitedBefore($idle, $this->reworkingRunner());

        $outcome = $this->taskOf(new InMemoryLedger(), [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([BuildStep::PullRequest, null], [$outcome->last, $outcome->failure]);
        self::assertSame('unfinished', $this->git(['show', $this->jobStartedAt.':e.txt'], $this->remote->path));
        self::assertMatchesRegularExpression('/<<<UNTRUSTED project memory (\S+)>>>\n[^<]*the branch feat\/task is at '.$this->jobStartedAt.'\.[^<]*<<<END \1>>>/', $this->jobPrompt);
        self::assertMatchesRegularExpression('/<<<UNTRUSTED kept conversation (\S+)>>>\nThe test is next\.\n<<<END \1>>>/', $this->jobPrompt);
    }

    // Each below what one session alone may take, because only the first session's 2500 seconds and 900 tokens may bring the total this close.
    #[TestWith([1500, 0], 'by its time')]
    #[TestWith([0, 600], 'by its tokens')]
    public function testAStoppedSessionsTimeAndTokensCountTowardTheNextSessionsTaskTotal(int $seconds, int $tokens): void
    {
        $clock = $this->buildClock = new MockClock();
        $this->limits = new BuildLimits(1000, 3000, 1000, 1500, 4000);
        $limited = self::createStub(JobRunner::class);
        $limited->method('run')->willReturnCallback(function () use ($clock): JobResult {
            $clock->sleep(2500);

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of($this->usageOf(900)), vendorLimit: new VendorLimit(null));
        });
        $asked = [];
        $watched = self::createStub(JobRunner::class);
        $watched->method('run')->willReturnCallback(function (JobSpec $spec, ?JobWatcher $watcher) use ($clock, $seconds, $tokens, &$asked): JobResult {
            self::assertInstanceOf(JobWatcher::class, $watcher);
            $clock->sleep(max(0, $seconds - 1));
            $asked[] = $watcher->shouldWindDown(OutputFiles::of($this->usageOf(max(0, $tokens - 1))));
            $clock->sleep(min(1, $seconds));
            $asked[] = $watcher->shouldWindDown(OutputFiles::of($this->usageOf($tokens)));
            $watcher->signalled();

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([...$this->usageOf($tokens), RunBuildJob::LOG => "claude stopped by the orchestrator, its commits are kept\n"]));
        });
        $this->logins = $this->loginsOf('default', 'team');
        $this->runner = $this->runnerOfSessions($limited, $watched);
        $ledger = new InMemoryLedger();

        (void) $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));

        self::assertSame([false, true], $asked, 'the look just below the total and the one at it');
        self::assertSame(BuildStopCause::PerTaskTotal->value, array_last($this->stepsIn($ledger))['stop_cause'] ?? null);
    }

    public function testAReworkBriefsTheBuildJobWithTheOtherReviewsInsideTheirFence(): void
    {
        $ledger = new InMemoryLedger();
        $this->sentBack($ledger);

        (void) $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertMatchesRegularExpression('/<<<UNTRUSTED other reviews (fence-[0-9a-f]{16})>>>\ncarol wrote:\nPlease rename the class\.\n<<<END \1>>>/', $this->jobPrompt);
        self::assertStringContainsString('Task 7', $this->jobPrompt);
    }

    public function testAReworkWhosePrePushCheckFailsPushesNothingAndLeavesTheSentBackHeadOnTheBranch(): void
    {
        $ledger = new InMemoryLedger();
        $sentBack = $this->sentBack($ledger);
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "failed 2\n", RunCheckJob::LOG => "tests failed\n"]);

        $outcome = $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame([BuildStep::PrePushCheck, 'the check command failed (exit code 2)'], [$outcome->last, $outcome->failure]);
        self::assertSame($sentBack, $this->remoteTip());
        self::assertSame(1, $this->changes->opened);
    }

    public function testASmallReworkThatTakesTheWholeBranchAboveTheSizeTargetFailsTheHandBackCheckAndLeavesThePublishedHead(): void
    {
        $ledger = new InMemoryLedger();
        $this->sentBack($ledger);
        $this->git(['checkout', '--quiet', 'feat/task'], $this->remote->path);
        $published = trim($this->remote->commitFile('big.php', str_repeat('a', 119800)."\n"));
        $this->git(['checkout', '--quiet', '-'], $this->remote->path);

        $outcome = $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertStringEndsWith('characters of diff against main, above the build size target of 120000, so nothing is pushed', (string) $outcome->failure);
        self::assertSame(['hand_back_check', 'failed', 'failed_checks'], array_values(array_intersect_key(array_last($this->stepsIn($ledger)) ?? [], array_flip(['step', 'outcome', 'cause']))));
        self::assertSame($published, $this->remoteTip());
        self::assertSame(1, $this->changes->opened);
    }

    public function testAReworkWhoseBranchMovedOnTheRemoteWhileTheBuildJobRanIsRefusedAtThePrePushCheck(): void
    {
        $ledger = new InMemoryLedger();
        $this->sentBack($ledger);
        $moved = '';
        $this->runner = $this->runnerAfterWhich($this->reworkingRunner(), function () use (&$moved): void {
            $moved = $this->moveTheRemoteBranch();
        });

        $outcome = $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame([BuildStep::PrePushCheck, 'the bundle is not a fast-forward of the pushed branch, or does not start on main before the first push'], [$outcome->last, $outcome->failure]);
        self::assertSame($moved, $this->remoteTip());
    }

    // The branch moves on the remote after the pre-push check passed, so the push meets a remote tip that is not the base the hand-back was checked on.
    public function testAReworkWhoseBranchMovedOnTheRemoteAfterThePrePushCheckIsRefusedAtThePushAndForcesNothing(): void
    {
        $ledger = new InMemoryLedger();
        $this->sentBack($ledger);
        $moved = '';
        $this->checkRunner = $this->runnerAfterWhich($this->checkLeaving([RunCheckJob::RESULT => "passed\n", RunCheckJob::LOG => "ok\n"]), function () use (&$moved): void {
            $moved = '' === $moved ? $this->moveTheRemoteBranch() : $moved;
        });

        $outcome = $this->reworkOf($ledger)->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame([BuildStep::Push, 'The branch was not pushed: the remote branch feat/task moved since the hand-back was checked'], [$outcome->last, $outcome->failure]);
        self::assertSame($moved, $this->remoteTip());
    }

    // Regression: the branch goes while the build job runs and a mirror refresh prunes it before the hand-back check, so the check reads no pushed branch at all.
    public function testAReworkWhoseBranchWasDeletedAndPrunedFromTheMirrorBeforeTheHandBackCheckPushesNothingAndDoesNotRecreateTheBranch(): void
    {
        $ledger = new InMemoryLedger();
        $this->sentBack($ledger);
        $request = $this->reworkRequest();
        $before = count($ledger->kinds());
        $this->runner = $this->runnerAfterWhich($this->reworkingRunner(), function () use ($request): void {
            $this->git(['update-ref', '-d', 'refs/heads/feat/task'], $this->remote->path);
            $this->checkout()->refreshMirror($request->project, $request->remote);
        });

        $outcome = $this->reworkOf($ledger)->rework($request, Issues::task(7), $this->reworkInput());

        self::assertSame(BuildStep::HandBackCheck, $outcome->last);
        self::assertStringContainsString('not on the sent-back head', (string) $outcome->failure);
        self::assertNull($this->remoteTip());
        self::assertNotContains(LedgerEventKind::PushIntended, array_slice($ledger->kinds(), $before));
    }

    // Regression: the branch moved after the decision accepted its head and before the clone, so feedback on that head must not reach a build of the later one.
    public function testAReworkWhoseBranchMovedAfterItsHeadWasAcceptedEndsAtTheCloneStepAndStartsNoBuildJob(): void
    {
        $ledger = new InMemoryLedger();
        $accepted = $this->sentBack($ledger);
        $request = $this->reworkRequest();
        $moved = $this->moveTheRemoteBranch();

        $outcome = $this->reworkOf($ledger)->rework($request, Issues::task(7), $this->reworkInput());

        self::assertSame([BuildStep::Clone, ''], [$outcome->last, $this->jobStartedAt]);
        self::assertStringContainsString(sprintf('the branch feat/task is at %s, not at the head %s the build was asked to start at', $moved, $accepted), (string) $outcome->failure);
        self::assertSame($moved, $this->remoteTip());
        self::assertDirectoryDoesNotExist($this->clone);
    }

    public function testAReworkBriefsTheBuildJobWithTheTaskItWasGivenNotTheIssueReadAgain(): void
    {
        $ledger = new InMemoryLedger();
        $this->sentBack($ledger);
        $assembled = Issues::task(7, with: ['body' => 'The body the rework was assembled with.']);

        (void) $this->reworkOf($ledger)->rework($this->reworkRequest(), $assembled, $this->reworkInput());

        self::assertStringContainsString('The body the rework was assembled with.', $this->jobPrompt);
    }

    public function testAReworkWhileAnotherRunOfTheTaskIsStartingFailsAtTheTaskStepAndRunsNoOtherStep(): void
    {
        $other = $this->startLockOf(7);
        self::assertTrue($other->acquire(false));
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame([BuildStep::Task, BuildTask::START_BUSY], [$outcome->last, $outcome->failure]);
        self::assertSame(['task'], array_column($this->stepsIn($ledger), 'step'));
    }

    public function testAReworkOfAnUmbrellaEndsAtTheTaskStep(): void
    {
        $this->umbrellas = new UmbrellaTasks(7);
        $ledger = new InMemoryLedger();

        $outcome = $this->taskOf($ledger, [Issues::task(7)])->rework($this->reworkRequest(), Issues::task(7), $this->reworkInput());

        self::assertSame([BuildStep::Task, 'issue 7 of project "alpha" is split into parts, which are built in its place'], [$outcome->last, $outcome->failure]);
        self::assertDirectoryDoesNotExist($this->mirrors);
    }

    protected function setUp(): void
    {
        $this->locks = new LockFactory(new InMemoryStore());
        $this->stops = new RecordedBuildStops();
        $this->limits = new BuildLimits(1, 1, 1, 1, 3000);
        $this->umbrellas = new UmbrellaTasks();
        $this->handBackFiles = new Filesystem();
        $this->changes = new RecordingChangeOpening();
        $this->mirrors = sys_get_temp_dir().'/intakt-build-task-'.bin2hex(random_bytes(6));
        $this->clone = $this->mirrors.'-clone';
        $this->output = $this->mirrors.'-output';
        $this->routing = new ConfiguredBuildRouting(['alpha' => ['tier' => 'standard', 'sensitive_paths' => [], 'escalate_on' => []]], new ModelRouting());
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('resolve')->willReturn(new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'));
        $this->tiers = $tiers;
        $this->logins = new OneLogin();
        $this->runner = new ScriptedJobRunner($this->output);
        $this->checkClock = new MockClock();
        $this->checkRunner = $this->checkLeaving([RunCheckJob::RESULT => "passed\n", RunCheckJob::LOG => "ok\n"]);
        new Filesystem()->dumpFile($this->output.'/'.RunBuildJob::BUNDLE, 'BUNDLE');
        new Filesystem()->dumpFile($this->output.'/'.RunBuildJob::PULL_REQUEST_TEXT, "feat: task 7\n");
        $this->remote = new TemporaryRepository();
        $this->remote->commitFile('a.txt', 'one');
    }

    protected function tearDown(): void
    {
        $this->programs?->remove();
        new Filesystem()->remove([$this->mirrors, $this->clone, $this->clone.'-job', $this->output, $this->mirrors.'-prompts', $this->mirrors.'-hand-backs', $this->mirrors.'-key', $this->mirrors.'-key.pub', $this->mirrors.'-checks']);
        $this->remote->remove();
    }

    // The start, the job and the record in one list, because a start read after the job ran would measure nothing.
    private function measureWeeks(): void
    {
        $logins = self::createStub(AccountLogins::class);
        $logins->method('claudeCode')->willReturn(new AccountLogin(new Account(Provider::ClaudeCode, 'team'), 'dummy'));
        $this->logins = $logins;
        $meter = self::createStub(WeeklyUseMeter::class);
        $meter->method('startOf')->willReturnCallback(function (Account $account): WeeklyUseStart {
            $this->weekEvents[] = 'start '.$account->key();

            $now = new DateTimeImmutable('2026-12-08T10:00:00Z');

            return new WeeklyUseStart($account, $now, new WindowUse(new Usage(20.0, null), $now, 0));
        });
        $meter->method('shareSince')->willReturn(0.05);
        $shares = self::createStub(WeeklyBuildShares::class);
        $shares->method('record')->willReturnCallback(function (Account $account, float $share): void {
            $this->weekEvents[] = 'record '.$account->key().' '.$share;
        });
        $this->weeklyShares = new WeeklyShareOfBuild($meter, $shares, self::createStub(ManagerRegistry::class), new NullLogger());
        $this->runner = $this->runnerAfterWhich($this->runner, function (): void {
            $this->weekEvents[] = 'job';
        });
    }

    /**
     * @param list<ListedIssue> $issues
     */
    private function taskOf(InMemoryLedger $ledger, array $issues): BuildTask
    {
        return $this->buildTask($this->listing($issues), $this->checkout(), $ledger);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function stepsIn(InMemoryLedger $ledger): array
    {
        return array_values(array_filter($ledger->payloads(), static fn (array $payload): bool => isset($payload['step'])));
    }

    /**
     * @param array<string, string> $files
     */
    private function checkLeaving(array $files, int $seconds = 0): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($files, $seconds): JobResult {
            $this->checked = $spec;
            $this->checkClock->sleep($seconds);

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of($files));
        });

        return $runner;
    }

    // Removes the earlier bundle files as the real filesystem does, because the run reaches the pre-push check only when the hand-back check passed.
    private function filesThatCannotRemoveAfter(int $checks, string $message): Filesystem
    {
        $real = new Filesystem();
        $removed = 0;
        $files = self::createStub(Filesystem::class);
        $files->method('mkdir')->willReturnCallback($real->mkdir(...));
        $files->method('tempnam')->willReturnCallback($real->tempnam(...));
        $files->method('dumpFile')->willReturnCallback($real->dumpFile(...));
        $files->method('remove')->willReturnCallback(static function (string $file) use ($real, &$removed, $checks, $message): void {
            if (++$removed >= $checks) {
                throw new IOException($message);
            }

            $real->remove($file);
        });

        return $files;
    }

    // Writes the bundle file as the real filesystem does, so the check runs on it, and fails only its removal.
    private function filesThatCannotRemove(string $message): Filesystem
    {
        $real = new Filesystem();
        $files = self::createStub(Filesystem::class);
        $files->method('mkdir')->willReturnCallback($real->mkdir(...));
        $files->method('tempnam')->willReturnCallback($real->tempnam(...));
        $files->method('dumpFile')->willReturnCallback($real->dumpFile(...));
        $files->method('remove')->willThrowException(new IOException($message));

        return $files;
    }

    private function filesThatCannotWrite(string $message): Filesystem
    {
        $real = new Filesystem();
        $files = self::createStub(Filesystem::class);
        $files->method('mkdir')->willReturnCallback($real->mkdir(...));
        $files->method('tempnam')->willReturnCallback($real->tempnam(...));
        $files->method('dumpFile')->willThrowException(new IOException($message));
        $files->method('remove')->willReturnCallback($real->remove(...));

        return $files;
    }

    // In a clone of the build clone, because the job commits in a clone of its own in the container, and bundled against main, because docker/job/build.sh bundles it so.
    private function committingRunner(string $ref = 'feat/task', string $text = "feat: task 7\n", ?string $remainder = null): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($ref, $text, $remainder): JobResult {
            $job = $this->clone.'-job';
            $this->git(['clone', '--quiet', $spec->inputs[0]->hostPath, $job], dirname($job));
            new Filesystem()->dumpFile($job.'/b.txt', 'two');
            $this->git(['add', 'b.txt'], $job);
            $this->git([...self::IDENTITY, 'commit', '--quiet', '-m', 'Build task 7'], $job);
            $this->git(['update-ref', 'refs/heads/'.$ref, 'HEAD'], $job);
            $this->git(['bundle', 'create', '--quiet', $job.'.bundle', $ref, '^origin/main'], $job);
            $bundle = (string) file_get_contents($job.'.bundle');
            new Filesystem()->remove([$job, $job.'.bundle']);

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([RunBuildJob::BUNDLE => $bundle, RunBuildJob::PULL_REQUEST_TEXT => $text, ...(null === $remainder ? [] : [RunBuildJob::REMAINDER => $remainder])]));
        });

        return $runner;
    }

    // Through a whole first build, because a rework starts from its head and rows; the clone is removed, because a rework needs a new folder.
    private function sentBack(InMemoryLedger $ledger): string
    {
        $this->runner = $this->committingRunner();
        $first = $this->taskOf($ledger, [Issues::task(7)])->run($this->request(7, $this->remote->path));
        self::assertSame([BuildStep::PullRequest, null], [$first->last, $first->failure]);
        $this->openPullRequests = ['https://github.com/acme/alpha/pull/1'];
        new Filesystem()->remove($this->clone);
        $this->runner = $this->reworkingRunner();

        return (string) $this->remoteTip();
    }

    // The job's own output with the remainder file added, because the rework runner hands back no remainder of its own.
    private function withRemainder(JobRunner $inner, string $remainder): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec, ?JobWatcher $watcher = null) use ($inner, $remainder): JobResult {
            $result = $inner->run($spec, $watcher);

            return new JobResult($result->end, OutputFiles::of([RunBuildJob::BUNDLE => (string) $result->output->contents(RunBuildJob::BUNDLE), RunBuildJob::PULL_REQUEST_TEXT => (string) $result->output->contents(RunBuildJob::PULL_REQUEST_TEXT), RunBuildJob::REMAINDER => $remainder]));
        });

        return $runner;
    }

    /**
     * @return list<array{number: int, title: string, body: string, marker: string, labels: list<string>}>
     */
    private function filedIssues(): array
    {
        return $this->filedParts instanceof FiledParts ? $this->filedParts->filed : [];
    }

    private function reworkOf(InMemoryLedger $ledger): BuildTask
    {
        return $this->taskOf($ledger, [Issues::task(7)]);
    }

    // At the remote's tip when the rework is asked for, because that is the head its decision accepted; any head for a rework that ends at the task step before a branch exists.
    private function reworkRequest(): BuildTaskRequest
    {
        return new BuildTaskRequest('alpha', 7, $this->remote->path, 'feat/task', $this->clone, self::IMAGE, new PullRequestHead(new ChangeId('https://github.com/acme/alpha/pull/1'), new CommitId($this->remoteTip() ?? str_repeat('a', 40))));
    }

    private function reworkInput(): Rework
    {
        return new Rework([], null, "feat: task 7\n\nThe first text.", [new FailedCheck('ci')], [new HeadReview('carol', 'Please rename the class.')]);
    }

    // Commits on the clone's head, keeping it and the prompt, so a test sees where the job started and what it was told.
    private function reworkingRunner(string $file = 'c.txt', string $content = 'three'): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($file, $content): JobResult {
            $job = $this->clone.'-job';
            $this->git(['clone', '--quiet', $spec->inputs[0]->hostPath, $job], dirname($job));
            $this->jobStartedAt = trim($this->git(['rev-parse', 'HEAD'], $job));
            $prompt = array_find($spec->inputs, static fn (JobInput $input): bool => RunBuildJob::PROMPT === $input->containerPath);
            $this->jobPrompt = null === $prompt ? '' : (string) file_get_contents($prompt->hostPath);
            new Filesystem()->dumpFile($job.'/'.$file, $content);
            $this->git(['add', $file], $job);
            $this->git([...self::IDENTITY, 'commit', '--quiet', '-m', 'Rework task 7'], $job);
            $this->git(['bundle', 'create', '--quiet', $job.'.bundle', 'feat/task', '^origin/main'], $job);
            $bundle = (string) file_get_contents($job.'.bundle');
            new Filesystem()->remove([$job, $job.'.bundle']);

            return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([RunBuildJob::BUNDLE => $bundle, RunBuildJob::PULL_REQUEST_TEXT => "feat: task 7\n"]));
        });

        return $runner;
    }

    // Hands back no pull request text for the first session, because a session with one had finished and its account's limit stopped nothing.
    private function limitedBefore(JobRunner ...$next): JobRunner
    {
        $working = $this->reworkingRunner('e.txt', 'unfinished');
        $limited = self::createStub(JobRunner::class);
        $limited->method('run')->willReturnCallback(static function (JobSpec $spec) use ($working): JobResult {
            $stopped = $working->run($spec);

            return new JobResult($stopped->end, OutputFiles::of([RunBuildJob::BUNDLE => (string) $stopped->output->contents(RunBuildJob::BUNDLE), RunBuildJob::CONVERSATION => "\"The test is next.\"\n"]), vendorLimit: new VendorLimit(null));
        });

        return $this->runnerOfSessions($limited, ...$next);
    }

    /**
     * @param array<string, Provider|TierResolutionFailure> $providers
     */
    private function mapTiers(array $providers): void
    {
        $this->tiers = self::createStub(TierResolver::class);
        $this->tiers->method('resolve')->willReturnCallback(static function (string $project, Tier $tier) use ($providers): ResolvedModel {
            $mapped = $providers[$tier->value] ?? new TierNotMapped($project, $tier);

            return $mapped instanceof Provider ? new ResolvedModel($mapped, $mapped->value.'-'.$tier->value) : throw $mapped;
        });
    }

    private function cooldownStoreIsDown(): void
    {
        $this->cooldowns = self::createStub(AccountCooldowns::class);
        $this->cooldowns->method('coolDownUntilPlanResets')->willThrowException(new RuntimeException('The lock store is down.'));
    }

    private function limitedWithoutWork(): JobResult
    {
        return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([]), vendorLimit: new VendorLimit(null));
    }

    private function runnerOfSessions(JobRunner ...$sessions): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec, ?JobWatcher $watcher = null) use (&$sessions): JobResult {
            return (array_shift($sessions) ?? self::fail('the run started one session too many'))->run($spec, $watcher);
        });

        return $runner;
    }

    /**
     * @return array<string, string>
     */
    private function usageOf(int $tokens): array
    {
        return [RunBuildJob::USAGE => sprintf('{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":0,"output_tokens":%d,"cache_read_input_tokens":0,"cache_creation_input_tokens":0}}}'."\n", $tokens)];
    }

    private function loginsOf(string ...$accounts): AccountLogins
    {
        return $this->loginsInTurn(...array_map(static fn (string $name): AccountLogin => new AccountLogin(new Account(Provider::ClaudeCode, $name), 'PLANT-'.$name), array_values($accounts)));
    }

    // The first apart from the others, because a build's start and its hand-offs ask for their login in different ways.
    private function loginsInTurn(AccountLogin $first, AccountLogin ...$next): AccountLogins
    {
        $logins = self::createStub(AccountLogins::class);
        $logins->method('claudeCode')->willReturn($first);
        $logins->method('firstFreeOf')->willReturnOnConsecutiveCalls(...array_values($next), ...[null]);

        return $logins;
    }

    // Another writer's commit on the task's branch, because a rework must never push over it.
    private function moveTheRemoteBranch(): string
    {
        $this->git(['checkout', '--quiet', 'feat/task'], $this->remote->path);
        $moved = trim($this->remote->commitFile('d.txt', 'someone else'));
        $this->git(['checkout', '--quiet', '-'], $this->remote->path);

        return $moved;
    }

    // Because the remote can move while the build job runs, and only a change after the job shows which mirror the pre-push check reads.
    private function runnerAfterWhich(JobRunner $built, callable $change): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec) use ($built, $change): JobResult {
            $result = $built->run($spec);
            $change();

            return $result;
        });

        return $runner;
    }

    // Stopped while it ran and failed at its end, because that is the order in which a watched build's job-end failure arrives.
    private function runnerThatStopsAndFails(?BuildStopCause $cause, DockerEngineFailed|JobEventNotRecorded|JobRefused $failure): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($cause, $failure): never {
            if ($cause instanceof BuildStopCause) {
                $this->stops->record($this->stoppedJob(), $cause);
            }

            throw $failure;
        });

        return $runner;
    }

    // The job BuildTask hands to RunBuildJob for task 7, because RecordedBuildStops keys a stop by the job's id.
    private function stoppedJob(): BuildJob
    {
        return new BuildJob('alpha', $this->clone, 'feat/task', new BuildBrief('x', new Decisions(), null), Tier::Standard, self::IMAGE);
    }

    private function taskWithEvidence(): ListedIssue
    {
        return Issues::task(7, with: ['body' => "Build it.\n\nEvidence:\n- E1. A red check.\n- E2. A green check.\n"]);
    }

    private function inClone(string ...$arguments): string
    {
        return $this->git(array_values($arguments), $this->clone);
    }

    /**
     * @param list<string> $arguments
     */
    private function git(array $arguments, string $directory): string
    {
        $process = new Process(['git', ...$arguments], $directory);
        $process->mustRun();

        return $process->getOutput();
    }

    /**
     * @param list<ListedIssue> $issues
     */
    private function listing(array $issues): IssueReads
    {
        $reads = self::createStub(IssueReads::class);
        $reads->method('readOpen')->willReturnCallback(static fn (string $project, int $number): ?ListedIssue => array_find($issues, static fn (ListedIssue $issue): bool => $issue->number === $number));

        return $reads;
    }

    private function checkout(): GitBuildCheckout
    {
        return $this->checkoutIn($this->mirrors);
    }

    private function startLockOf(int $task): SharedLockInterface
    {
        return $this->locks->createLock(new BuildRun('alpha', $task, 'any run')->startLockKey());
    }

    private function regressionRuns(RegressionRuns $runs): RegressionTests
    {
        $regressionTests = self::createStub(RegressionTests::class);
        $regressionTests->method('run')->willReturn($runs);

        return $regressionTests;
    }

    private function buildTask(IssueReads $issues, GitBuildCheckout $checkout, Ledger $ledger): BuildTask
    {
        $configured = self::createStub(ConfiguredRepositories::class);
        $configured->method('nameOf')->willReturn($this->configuredRepository);
        $builds = new RunBuildJob($this->tiers, new DeveloperPrompt(new Fence(), new PromptCut(new Fence())), $this->runner, new PhpGate(), new GatesAtOnce(12, 1), 1500, new Filesystem(), self::SCRIPT, self::PRECHECK, $this->mirrors.'-prompts', $this->stops, $this->limits, new IsolatedSessionLog(__DIR__.'/../../../../../vendor/autoload.php'), new BuildJobObserver(new MockClock(), new BundleTrees(new HardenedGit(), new Filesystem(), new ChangedFiles(), new StrippedBlobs(), new GitStream())), new BuildStopRule($this->buildClock ?? new MockClock()), new RejectedBuildLogin(new NoCooldowns(), new NullLogger()), CliHosts::ALL);
        $git = new RepositoryGit(new HardenedGit());
        $checks = new CheckHandBack($git, new BundleFile(), new StrippedCommits(), new IncomingObjects(), new BundleSecretScan($this->scanner));
        $files = new HandBackFile($checkout, $this->handBackFiles, $this->mirrors.'-hand-backs');
        $jobs = new CheckJobsFor($this->mirrors.'-checks');
        $dependencies = $jobs->dependencies($this->checkRunner, new PhpGate());
        $heads = new CheckHeadInJob($dependencies, $jobs->gatesCache($this->checkRunner, new PhpGate()), $this->checkRunner, new PhpGate(), new Filesystem(), $this->checkClock, new StoredCheckResults(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), new NullLogger()), self::CHECK_SCRIPT);
        $checkJobs = new RunCheckJob($checks, new LostContentCheck($git), $heads);

        // The parked-task table alone, because a parking that works is proven on the install's own database in BuildTaskParksOnSqliteTest.
        $parked = new ParkedTasks($this->parkedRows ??= ParkedTaskTable::inMemory(), $ledger, self::createStub(ManagerRegistry::class), new MockClock());

        $texts = new PullRequestTextCheck($checkout, new RoutePullRequestText(new PullRequestTextRoutes($this->textLedger ?? $ledger, $this->textLocks ?? $this->locks)));

        $branches = $this->branchPush($ledger);
        $umbrellas = self::createStub(SplitUmbrellas::class);
        $umbrellas->method('of')->willReturnCallback(fn (string $project): UmbrellaTasks => 'alpha' === $project ? $this->umbrellas : new UmbrellaTasks());
        // Read back by the admission, because a later run finds the task's pull request in the step rows an earlier run recorded.
        $steps = new ReadBackLedger($ledger);
        $admission = new TaskAdmission($issues, $umbrellas, new OpenPullRequestOfTask($steps, $this->openChanges()));

        $handBacks = new HandBackCheck($checkout, $checks, $files, new BuildChangeSize(new HardenedGit(), self::PRECHECK));
        $pushes = new PushStep($branches, $checkout);

        return new BuildTask($admission, $checkout, $this->routing, $builds, $handBacks, new PrePushCheck($checkJobs, $files, $this->regressionTests ?? new NoRegressionTests(), new NullLogger()), $texts, $pushes, $parked, new PullRequestStep($branches, $checkout), $steps, new PushRemoteCheck($configured), $this->locks, new EarlierBuildJobs($steps), new FileBuildRemainder($this->filedParts ??= new FiledParts(new InMemoryLedger())), $this->logins, $this->continuedWith($builds, new StoppedWork($handBacks, $pushes, $checkout), $this->logins));
    }

    // Records in the run's own ledger, as the container wires it, so the push's events sit between the steps' events.
    private function branchPush(Ledger $ledger): PushBranch
    {
        $branches = new BranchGit(new HardenedGit(), new GuardedRun());
        $file = $this->mirrors.'-key';
        $key = new SigningKey(is_file($file) ? $file : PushScenario::generateKey($file), new Filesystem(), new GuardedRun());

        return new PushBranch($branches, new SignedCommits($branches, $key), new PushRecords(new ReadBackLedger($ledger)), $this->changes, new LockFactory(new InMemoryStore()), new StoredCheckResults(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), new NullLogger()));
    }

    // Lists what the test leaves open at the moment of the read, so one run can open a pull request and the next find it open or closed.
    private function openChanges(): OpenChanges
    {
        $forge = self::createStub(OpenChanges::class);
        $forge->method('listOpen')->willReturnCallback(fn (): OpenChangeListing => OpenChangeListing::listed(array_map(static fn (string $change): OpenChange => new OpenChange(new ChangeId($change), new CommitId(str_repeat('a', 40)), new DateTimeImmutable('2026-12-01T10:00:00Z')), $this->openPullRequests), null));

        return $forge;
    }

    private function checkoutIn(string $directory): GitBuildCheckout
    {
        return $this->checkoutWith(new Mirrors($directory), new InMemoryStore());
    }

    private function checkoutWith(Mirrors $mirrors, PersistingStoreInterface $locks): GitBuildCheckout
    {
        return new GitBuildCheckout($this->mirrorUpdate($mirrors, $locks), new MakeBuildClone(new HardenedGit(), new Filesystem(), $mirrors, $this->disk()), $mirrors, new TakeCheckedHead(new HardenedGit(), $mirrors));
    }

    private function mirrorUpdate(Mirrors $mirrors, PersistingStoreInterface $locks): UpdateMirror
    {
        $network = new NetworkGit(new RecordingClock(), new NullLogger());

        return new UpdateMirror(new HardenedGit(), $network, new Filesystem(), new LockFactory($locks), $mirrors, $this->disk());
    }

    private function disk(): DiskSpace
    {
        return $this->disk ?? self::createStub(DiskSpace::class);
    }

    private function diskUnreadableAt(string $folder): DiskSpace
    {
        $reader = self::createStub(FreeSpaceReader::class);
        $reader->method('freeInodes')->willReturn(PHP_INT_MAX);
        $reader->method('freeBytes')->willReturnCallback(static fn (string $measured): int => $measured === $folder ? throw new FreeSpaceUnreadable($folder, 'the file system is gone') : PHP_INT_MAX);

        return new FlooredDiskSpace($reader, 1, 1);
    }

    private function request(int $issue, string $remote): BuildTaskRequest
    {
        return new BuildTaskRequest('alpha', $issue, $remote, 'feat/task', $this->clone, self::IMAGE);
    }

    private function remoteTip(): ?string
    {
        $process = new Process(['git', 'rev-parse', '--verify', '--quiet', 'refs/heads/feat/task'], $this->remote->path);

        return 0 === $process->run() ? trim($process->getOutput()) : null;
    }
}
