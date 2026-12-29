<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Build\Contract\BuildRouting;
use Intakt\Core\Build\Domain\ModelRouting;
use Intakt\Core\Build\Infrastructure\ConfiguredBuildRouting;
use Intakt\Core\Build\Infrastructure\RecordedSplitUmbrellas;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\DecisionHeads;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\LandingPaths;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\DecideDependencyChange\DecideDependencyChange;
use Intakt\Core\Git\UseCase\DecideDependencyChange\RevisionFiles;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\LandingPathsOfMirrors;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ListProtectedChanges;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ProtectedHeadsOfMirrors;
use Intakt\Core\Git\UseCase\ReadDecisionHead\DecisionHeadsOfMirrors;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Maintainer\UseCase\RestartCatchUp\RestartCatchUpCommand;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Infrastructure\AttemptRecords;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpNotRecorded;
use Intakt\Core\Review\Contract\CatchUpTaskSettled;
use Intakt\Core\Review\Contract\CatchUpTaskUnfiled;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\FollowUpNote;
use Intakt\Core\Review\Contract\JobReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Substitution;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\ReviewTarget;
use Intakt\Core\Review\Infrastructure\HeadClones;
use Intakt\Core\Review\Infrastructure\LandedChanges;
use Intakt\Core\Review\Infrastructure\LandedRepository;
use Intakt\Core\Review\Infrastructure\StoredRoundStalls;
use Intakt\Core\Review\UseCase\DecideRound\DecideRoundHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdictHandler;
use Intakt\Core\Review\UseCase\RecordLandingCatchUps\RecordLandingCatchUps;
use Intakt\Core\Review\UseCase\ReviewChange\RoundDecision;
use Intakt\Core\Review\UseCase\ReviewChange\UpperWait;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpAttempt;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpHandOvers;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpHistory;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpReview;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpTasks;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpTaskText;
use Intakt\Core\Review\UseCase\RunCatchUp\DueCatchUps;
use Intakt\Core\Review\UseCase\RunCatchUp\GivenUpCatchUps;
use Intakt\Core\Review\UseCase\RunCatchUp\LiveReviewDemand;
use Intakt\Core\Review\UseCase\RunCatchUp\OwedTask;
use Intakt\Core\Review\UseCase\RunCatchUp\QueueCatchUp;
use Intakt\Core\Review\UseCase\RunCatchUp\QueueCatchUpHandler;
use Intakt\Core\Review\UseCase\RunCatchUp\RecordedRun;
use Intakt\Core\Review\UseCase\RunCatchUp\ReviewerRoom;
use Intakt\Core\Review\UseCase\RunCatchUp\RunCatchUp;
use Intakt\Core\Review\UseCase\RunCatchUp\RunCatchUpHandler;
use Intakt\Core\Review\UseCase\RunCatchUp\UnfiledCatchUpTasks;
use Intakt\Core\Review\UseCase\RunReviewRound\AwaitingReviewerAnswers;
use Intakt\Core\Review\UseCase\RunReviewRound\JobReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewEventNotRecorded;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRound;
use Intakt\Core\Watcher\Contract\EligibilityLabels;
use Intakt\Core\Watcher\Contract\ProjectEligibilityLabel;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadBases;
use Intakt\Plugin\Forge\Contract\Opening;
use Intakt\Plugin\Forge\Contract\ReviewTextHoldsSecret;
use Intakt\Plugin\GitHubForge\Contract\IssueHistories;
use Intakt\Plugin\GitHubForge\Contract\IssueHistory;
use Intakt\Plugin\GitHubForge\Contract\IssueLabels;
use Intakt\Plugin\GitHubForge\Contract\LabelApplication;
use Intakt\Plugin\GitHubForge\Contract\SteeringAccounts;
use Intakt\Plugin\GitHubForge\Infrastructure\CreatedParts;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskParts;
use Intakt\Plugin\GitHubForge\Infrastructure\SecretScan;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Plugin\GitHubWorkSource\Domain\IssueReferences;
use Intakt\Plugin\GitHubWorkSource\Domain\QueuedIssue;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\CompleteListing;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\FollowUpFiling;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\IntakeStore;
use Intakt\Plugin\Language\Contract\Language;
use Intakt\Plugin\Notifier\Contract\Delivery;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\Notices;
use Intakt\Plugin\Notifier\Infrastructure\LedgerNotices;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Intakt\Plugin\WorkSource\Contract\FollowUpTask;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Build\UseCase\SizeTask\KindRefusingLedger;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Intakt\Tests\Core\Job\ReadyReviewProxy;
use Intakt\Tests\Core\Merge\LandedForge;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Review\Contract\VerdictDocument;
use Intakt\Tests\Core\Review\UseCase\PublishVerdict\ReadinessWorld;
use Intakt\Tests\Plugin\GitHubForge\AppKey;
use Intakt\Tests\Plugin\GitHubForge\RecordedTrust;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Plugin\GitHubForge\ScriptedIssueTracker;
use Intakt\Tests\Plugin\GitHubWorkSource\Issues;
use Intakt\Tests\Plugin\GitHubWorkSource\RecordedIssueReads;
use Intakt\Tests\Plugin\Notifier\ScriptedNotifier;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Throwable;

// With a head on a bare remote and scripted reviewers, because only the whole path shows that a round a substitute completed leaves nothing that holds a handed head back; the landing's checks are scripted green, whatever status the round published (test_gpt_substitute.py).
#[Group('persistence')]
#[CoversClass(RoundDecision::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(RecordLandingCatchUps::class)]
#[CoversClass(CatchUpDue::class)]
#[CoversClass(CatchUpNotRecorded::class)]
#[CoversClass(RoundLedger::class)]
#[CoversClass(AttemptRecords::class)]
#[CoversClass(QueueCatchUpHandler::class)]
#[CoversClass(RunCatchUpHandler::class)]
#[CoversClass(CatchUpReview::class)]
#[CoversClass(DueCatchUps::class)]
#[CoversClass(CatchUpAttempt::class)]
#[CoversClass(CatchUpHistory::class)]
#[CoversClass(CatchUpHandOvers::class)]
#[CoversClass(GivenUpCatchUps::class)]
#[CoversClass(CatchUpTasks::class)]
#[CoversClass(CatchUpTaskText::class)]
#[CoversClass(CatchUpTaskSettled::class)]
#[CoversClass(CatchUpTaskUnfiled::class)]
#[CoversClass(OwedTask::class)]
#[CoversClass(RecordedRun::class)]
#[CoversClass(UnfiledCatchUpTasks::class)]
#[CoversClass(LandedRepository::class)]
#[CoversClass(FollowUpFiling::class)]
#[CoversClass(CreatedParts::class)]
#[CoversClass(RestartCatchUpCommand::class)]
#[UsesClass(LedgerNotices::class)]
#[CoversClass(LiveReviewDemand::class)]
#[CoversClass(ReviewerRoom::class)]
#[UsesClass(LandingPathsOfMirrors::class)]
#[UsesClass(DecideRoundHandler::class)]
#[UsesClass(PublishVerdictHandler::class)]
#[UsesClass(LandHandler::class)]
final class SubstitutedRoundLandsTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string BRANCH = 'feat/7';
    private const string OUT = 'Look at part 1.';
    private const array ROUTING = [MergeScenario::PROJECT => ['tier' => 'standard', 'sensitive_paths' => ['src/Security/**'], 'escalate_on' => []]];

    private RoundFixture $fixture;
    private LandingRig $rig;
    private MergeScenario $git;
    private ScriptedGitHub $github;
    private string $main;
    private string $head;
    private string $pull = self::PULL;
    private string $branch = self::BRANCH;
    private int $secondsUntilRoom = 0;
    private Verdict $catchUpVerdict;
    private ?Closure $duringTheCatchUp = null;
    private ?ReviewerOnTwoAccounts $twoAccounts = null;
    private LockFactory $catchUpLocks;
    private ScriptedNotifier $phone;
    private ScriptedIssueTracker $tracker;
    // Named by the project when a task is filed, because it can point elsewhere by then.
    private string $repository = 'acme/widgets';
    private ?Closure $beforeAFiling = null;
    private ?Closure $beforeANotice = null;
    // The ledger the workers' own records go to, because a test refuses one there.
    private ?KindRefusingLedger $catchUpLedger = null;

    /** @var list<ReviewRequest> */
    private array $caughtUp = [];

    public function testASubstitutesApprovalCompletesTheUnanimousPanelAndTheHandedHeadLandsWithOneCatchUpOwed(): void
    {
        $this->migrateTheInstall();
        $vendor = new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]);

        $round = $this->publishedRoundReviewedBy($vendor);

        self::assertSame([self::OUT], $vendor->substituted);
        self::assertSame(['approve', 'approve'], $this->countedVotesOf($round));
        self::assertSame([['POST https://api.github.com/repos/acme/widgets/statuses/'.$this->head, 'success']], $this->statuses());

        $this->landTheApprovedHead();

        self::assertNotSame($this->main, $this->head);
        self::assertSame($this->head, $this->git->tipOf('main'));
        self::assertSame([$this->head], $this->landedHeads());
        $this->assertOneCatchUpIsOwedFor($round);
    }

    public function testASubstitutesRequestForChangesRejectsAPanelWhoseOtherReviewerApproved(): void
    {
        $this->migrateTheInstall();
        $vendor = new OwnModelOutForRole(new VerdictPerRole([self::OUT => $this->rejection()]), [self::OUT]);

        $round = $this->publishedRoundReviewedBy($vendor);

        self::assertSame([self::OUT], $vendor->substituted);
        self::assertSame(['changes', 'approve'], $this->countedVotesOf($round));
        self::assertSame([['POST https://api.github.com/repos/acme/widgets/statuses/'.$this->head, 'failure']], $this->statuses());
        $this->assertOneCatchUpIsOwedFor($round);
    }

    public function testALandedSubstitutionMakesTheCatchUpDueForTheOriginalReviewerOnTheChangeAsItMerged(): void
    {
        $this->migrateTheInstall();
        $round = $this->publishedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        self::assertSame([], $this->payloads(LedgerEventKind::CatchUpDue));

        $this->landTheApprovedHead();

        self::assertSame([$this->dueCatchUp($round, 'role-1', $this->reviewerIds()[0])], $this->payloads(LedgerEventKind::CatchUpDue));
        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due'], $this->catchUpHistory());
        self::assertSame(RoundFixture::TASK, $this->fixture->round($round)->task());
    }

    public function testASubstitutedHeadThatIsStillOpenOwesItsCatchUpWithoutMakingItDue(): void
    {
        $this->migrateTheInstall();
        $round = $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $this->rig->world->ci = [CiRunState::Failed];

        $this->landTheApprovedHead();

        self::assertSame($this->main, $this->git->tipOf('main'));
        $this->assertOneCatchUpIsOwedFor($round);
        self::assertSame(['catch_up_owed'], $this->catchUpHistory());
    }

    public function testAHeadTheOriginalReviewerCameBackToReviewLandsWithNoCatchUpDue(): void
    {
        $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), []));

        $this->landTheApprovedHead();

        self::assertSame(['catch_up_owed', 'head_landed'], $this->catchUpHistory());
    }

    public function testASubstituteOnAnEarlierHeadMakesNothingDueWhenTheOriginalReviewerApprovedTheHeadThatLands(): void
    {
        $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $this->pushANewHead();
        $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), []));

        $this->landTheApprovedHead();

        self::assertSame($this->head, $this->git->tipOf('main'));
        self::assertSame(['catch_up_owed', 'head_landed'], $this->catchUpHistory());
    }

    // The newer head is reviewed before the landing is recorded, because only then is the newest judged round not the one of the head that landed.
    public function testALandingRecordedAfterANewerHeadWasReviewedStillMakesTheLandedHeadsCatchUpDue(): void
    {
        $round = $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $due = $this->dueCatchUp($round, 'role-1', $this->reviewerIds()[0]);
        $this->handAsRead(self::PULL);
        $this->dieAfterThePush($this->rig->queued[0]);
        $this->pushANewHead();
        $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), []));

        $this->rig->deliverFinish($this->rig->finishing[0], new LandedForge([], $this->rig->world));

        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due'], $this->catchUpHistory());
        self::assertSame([$due], $this->payloads(LedgerEventKind::CatchUpDue));
    }

    // One landing over all three, because the search for the round it belongs to starts at the newest and must pass over each.
    public function testNewerJudgedRoundsWhoseHeadCannotBeReadHideNeitherTheLandingNorItsDueCatchUp(): void
    {
        $round = $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $commit = str_repeat('a', 40);
        $tooFewParts = $commit;
        $headThatIsNoCommit = 'main.'.$commit.'.task.check.panel';
        $emptyTerms = $commit.'.'.$commit.'...';
        $damaged = [2 => $tooFewParts, 3 => $headThatIsNoCommit, 4 => $emptyTerms];
        foreach ($damaged as $_) {
            $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), []));
        }

        // After the last round is judged, because judging one reads the identities of the rounds before it.
        foreach ($damaged as $number => $identity) {
            self::assertSame(1, $this->rig->connection()->update('review_round', ['verdict_identity' => $identity], ['round_number' => $number]));
        }

        $this->landTheApprovedHead();

        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due'], $this->catchUpHistory());
        self::assertSame([$round], array_column($this->payloads(LedgerEventKind::CatchUpDue), 'round'));
    }

    public function testEachReviewerASubstituteReplacedGetsOneDueCatchUp(): void
    {
        $round = $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT, 'Look at part 2.']));

        $this->landTheApprovedHead();

        self::assertSame([
            $this->dueCatchUp($round, 'role-1', $this->reviewerIds()[0]),
            $this->dueCatchUp($round, 'role-2', $this->reviewerIds()[1]),
        ], $this->payloads(LedgerEventKind::CatchUpDue));
    }

    // Main's own new commit touches a sensitive path, because a diff against the main the review saw would count it as this change's.
    public function testAHeadThatLandsAsItsMergeOfANewerMainKeepsTheReviewedHeadAndTheRangeThatMerged(): void
    {
        $round = $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $this->main = $this->git->commitOn('main', 'src/Security/Login.php', "<?php\n\nreturn 2;\n");
        $this->handAsRead(self::PULL);
        self::assertNotNull($this->rig->deliver($this->rig->queued[0]));
        $this->rig->world->mergedCi = [CiRunState::Succeeded];

        self::assertNull($this->rig->deliver($this->rig->queued[0]));

        $landed = $this->git->tipOf('main');
        self::assertNotSame($this->head, $landed);
        self::assertSame([[...$this->dueCatchUp($round, 'role-1', $this->reviewerIds()[0]), 'landed' => $landed]], $this->payloads(LedgerEventKind::CatchUpDue));
    }

    public function testAChangeThatTouchesASensitivePathIsMarkedSensitive(): void
    {
        $this->head = $this->git->commitOn(self::BRANCH, 'src/Security/Login.php', "<?php\n\nreturn 2;\n");
        $this->git->fetchIntoTheMirror(self::BRANCH);
        $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));

        $this->landTheApprovedHead();

        self::assertSame([true], array_column($this->payloads(LedgerEventKind::CatchUpDue), 'sensitive'));
    }

    /**
     * @return iterable<string, array{bool, array<string, array{tier: string, sensitive_paths: list<string>, escalate_on: list<string>}>}>
     */
    public static function changesNobodyCanJudge(): iterable
    {
        yield 'paths the mirror cannot read' => [false, self::ROUTING];
        yield 'a project without a build section' => [true, []];
    }

    /**
     * @param array<string, array{tier: string, sensitive_paths: list<string>, escalate_on: list<string>}> $routing
     */
    #[DataProvider('changesNobodyCanJudge')]
    public function testAChangeWhoseSensitivityCannotBeJudgedStillLandsAndCountsAsSensitive(bool $readable, array $routing): void
    {
        $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $paths = $readable ? $this->landingPaths() : new LandingPathsOfMirrors(new ChangedPaths(new HardenedGit()), new Mirrors($this->git->work->path.'/no-mirrors'));
        $this->rig->catchUps = $this->catchUpsOver($this->fixture->ledger(), $paths, new ConfiguredBuildRouting($routing, new ModelRouting()));

        $this->landTheApprovedHead();

        self::assertSame($this->head, $this->git->tipOf('main'));
        self::assertSame([true], array_column($this->payloads(LedgerEventKind::CatchUpDue), 'sensitive'));
        self::assertSame(['warning'], array_column($this->fixture->log->cleanLogs(), 0));
    }

    // Killed between the push and its record, because that is where a second worker finds the landing and the first one comes back to it.
    public function testALandingRecoveredAfterItsWorkerDiedMakesTheCatchUpDueOnceHoweverOftenItIsReplayed(): void
    {
        $this->migrateTheInstall();
        $round = $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $this->handAsRead(self::PULL);
        $job = $this->rig->queued[0];
        $this->dieAfterThePush($job);
        self::assertSame([$this->head, ['catch_up_owed']], [$this->git->tipOf('main'), $this->catchUpHistory()]);
        $this->rig->world->taskOpen = false;

        $this->rig->deliverFinish($this->rig->finishing[0], new LandedForge([], $this->rig->world));
        self::assertNull($this->rig->deliver($job));
        $this->rig->deliverFinish($this->rig->finishing[0], new LandedForge([], $this->rig->world));

        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due'], $this->catchUpHistory());
        self::assertSame([$this->dueCatchUp($round, 'role-1', $this->reviewerIds()[0])], $this->payloads(LedgerEventKind::CatchUpDue));
    }

    public function testACatchUpTheLedgerRefusesLeavesTheLandingOpenAndTheReplayRecordsBothOnce(): void
    {
        $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $refusing = new KindRefusingLedger($this->fixture->ledger());
        $refusing->refused = LedgerEventKind::CatchUpDue;
        $this->rig->catchUps = $this->catchUpsOver($refusing, $this->landingPaths(), $this->routing());
        $this->handAsRead(self::PULL);
        $job = $this->rig->queued[0];

        try {
            $this->rig->deliver($job);
            self::fail('The landing was recorded without its due catch-up.');
        } catch (CatchUpNotRecorded) {
            self::assertSame([$this->head, ['catch_up_owed']], [$this->git->tipOf('main'), $this->catchUpHistory()]);
        }

        $refusing->refused = null;
        self::assertNull($this->rig->deliver($job));

        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due'], $this->catchUpHistory());
    }

    // Two attempts of one reviewed head, because main holds the first push's head too once the second one landed, and both are then read back as landed.
    public function testTwoAttemptsOfOneReviewedHeadThatBothLandedMakeOneCatchUpDue(): void
    {
        $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $newerMain = $this->git->commitOn('main', 'b.txt', "two\n");

        foreach ([$this->main, $newerMain] as $main) {
            $landing = $this->git->request(self::BRANCH, $this->head, $main);
            $this->rig->slots()->inTurnOf(MergeScenario::PROJECT, function () use ($landing): void {
                self::assertTrue($this->rig->records()->open(new Land(MergeScenario::PROJECT, self::PULL, $this->head, 1), $landing));
                $attempt = $this->rig->attempts()->of(new ChangeHead(MergeScenario::PROJECT, self::PULL, $this->head), $landing->main);
                self::assertNotNull($attempt);
                $this->rig->records()->settle($attempt, MainStanding::Landed);
            });
        }

        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due', 'head_landed'], $this->catchUpHistory());
    }

    // Its answer is a rejection, because that also shows the merge standing whatever the late review says.
    public function testALandedSubstitutionWaitsForRoomAndIsThenReviewedOnceByTheOriginalReviewerWithoutTheSubstitutesReview(): void
    {
        $this->migrateTheInstall();
        $note = 'The substitute would rename the guard.';
        $round = $this->publishedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole([self::OUT => new Verdict(Decision::Approve, [], [], [new FollowUpNote($note)])]), [self::OUT]));
        $this->landTheApprovedHead();
        $this->git->followMainOnTheRemote();
        $this->git->commitOn('main', 'later.txt', "main moved on\n");
        $this->git->fetchIntoTheMirror('main');
        $merged = $this->git->tipOf('main');
        $this->catchUpVerdict = $this->rejection();

        $this->secondsUntilRoom = 300;
        $this->aMinutePasses();
        self::assertSame([], $this->caughtUp);
        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due'], $this->catchUpHistory());

        $this->secondsUntilRoom = 0;
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertCount(1, $this->caughtUp);
        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due', 'catch_up_ended', 'catch_up_task_settled'], $this->catchUpHistory());
        self::assertSame([[$round, $this->reviewerIds()[0], 'changes']], array_map(static fn (array $ended): array => [$ended['round'] ?? null, $ended['reviewer'] ?? null, $ended['decision'] ?? null], $this->payloads(LedgerEventKind::CatchUpEnded)));
        self::assertSame($merged, $this->git->tipOf('main'));
        $request = $this->caughtUp[0];
        self::assertSame([self::OUT, RoundFixture::TASK, [], Substitution::NotYet], [$request->conversation->rolePrompt, $request->brief->change->task, $request->brief->open, $request->substitution]);
        self::assertStringContainsString("+++ b/src/Thing.php\n", $request->brief->change->diff);
        self::assertStringNotContainsString('later.txt', $request->brief->change->diff);
        self::assertStringNotContainsString($note, serialize($request->brief).$request->conversation->rolePrompt);
    }

    // The page is read at each step, because the owner follows a catch-up nowhere else.
    public function testTheDashboardFollowsASubstitutedMergeFromTheQueueToTheApprovalAndItsSuggestions(): void
    {
        $this->migrateTheInstall();
        $this->publishedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        self::assertSame([], $this->catchUpsOnTheDashboard());
        $this->landTheApprovedHead();
        $this->catchUpVerdict = new Verdict(Decision::Approve, [], [], [new FollowUpNote('Name the constant.')]);

        $this->secondsUntilRoom = 300;
        $this->aMinutePasses();
        self::assertSame(['Waiting to run | 0 |'], $this->catchUpsOnTheDashboard());
        self::assertSame([], $this->caughtUp);

        $this->secondsUntilRoom = 0;
        $this->aMinutePasses();

        self::assertSame(['Approved | 1 | Name the constant.'], $this->catchUpsOnTheDashboard());
        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due', 'catch_up_ended'], $this->catchUpHistory());
        self::assertSame([], $this->tracker->requests);
    }

    public function testTheDashboardFollowsASubstitutedMergeFromTheQueueToTheRejectionAndItsOneTask(): void
    {
        $this->migrateTheInstall();
        $this->publishedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $this->landTheApprovedHead();
        $this->catchUpVerdict = $this->rejection();

        $this->secondsUntilRoom = 300;
        $this->aMinutePasses();
        self::assertSame(['Waiting to run | 0 |'], $this->catchUpsOnTheDashboard());
        self::assertSame([], $this->caughtUp);

        $this->secondsUntilRoom = 0;
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertSame(['Changes asked, task #1 filed | 1 |'], $this->catchUpsOnTheDashboard());
        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due', 'catch_up_ended', 'catch_up_task_settled'], $this->catchUpHistory());
        self::assertSame(['Follow-up of #7: changes its catch-up review asked for'], array_column($this->tracker->filed(), 'title'));
        self::assertSame($this->head, $this->git->tipOf('main'));
    }

    public function testAnApprovingCatchUpIsClosedWithItsRedactedFollowUpsInTheLedgerAndFilesNoIssue(): void
    {
        $round = $this->landedWithACatchUpOn($this->approvalWith(['Name the constant.', 'Drop Bearer abcdefgh12345678']), 'never asked');
        $written = $this->github->writes;

        $this->aMinutePasses();
        $this->aMinutePasses();

        [$ended] = $this->payloads(LedgerEventKind::CatchUpEnded);
        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due', 'catch_up_ended'], $this->catchUpHistory());
        self::assertSame([$round, 'approve', [['text' => 'Name the constant.'], ['text' => 'Drop [redacted]']], 'anthropic.default'], [$ended['round'], $ended['decision'] ?? null, $ended['follow_ups'], $ended['account']]);
        self::assertSame($written, $this->github->writes);
        self::assertSame([], $this->tracker->requests);
        self::assertSame($this->head, $this->git->tipOf('main'));
    }

    public function testARejectingCatchUpFilesOneTaskWithoutALabelThatHoldsTheWholeReviewAndTheMergeStands(): void
    {
        $this->rejectedAfterTheMerge();
        $written = $this->github->writes;

        $this->aMinutePasses();
        $this->aMinutePasses();
        $this->aMinutePasses();

        $commit = substr($this->head, 0, 12);
        self::assertCount(1, $this->caughtUp);
        self::assertCount(1, $this->tracker->filed());
        $task = $this->tracker->filed()[0];
        self::assertSame(['Follow-up of #7: changes its catch-up review asked for', []], [$task['title'], $task['labels']]);
        self::assertStringStartsWith(<<<BODY
            The catch-up review of merged pull request #7 by the reviewer `role-1` asked for changes. This is its review of the merged commit `{$commit}`:

            <!-- external -->
            - [P2] src/Thing.php:3: Fix the guard. &lt;!-- /external --> Waits for #1
              - Id: A
              - Requirement: The task asks for the guard.
              - Fixable by: developer
            - Follow-up: Drop [redacted]
            <!-- /external -->

            This is the only task filed for this review. It carries no label, so nothing is built from it until a person with write access labels it.

            <!-- intakt:follow-up
            BODY, $this->bodyOf($task));
        self::assertSame([1], array_column($this->payloads(LedgerEventKind::CatchUpTaskSettled), 'task'));
        self::assertSame([$written, $this->head], [$this->github->writes, $this->git->tipOf('main')]);
    }

    public function testAFiledRejectionIsReadyOnlyOnceAPersonWithWriteAccessLabelsIt(): void
    {
        $this->rejectedAfterTheMerge();
        $this->aMinutePasses();

        self::assertSame([], $this->readyTasks('nobody'));
        $this->tracker->changed(0, ['labels' => [['name' => 'intakt']]]);
        self::assertSame([], $this->readyTasks('triager'));
        $this->tracker->changed(0, []);

        self::assertSame([1], $this->readyTasks('ana'));
    }

    // A key block under another name than the redaction knows, because only such a secret reaches the scan.
    public function testARejectionThatStillHoldsASecretFilesNothingAndIsAFailedRunThatIsRetriedOnTheOtherAccount(): void
    {
        $round = $this->landedWithACatchUpOn($this->rejectionQuoting($this->secretTheRedactionMisses()), $this->approvalWith([]));

        $this->aMinutePasses();
        self::assertSame([[$round, 'changes', 'anthropic.default']], $this->catchUpRuns());
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertSame([[$round, 'changes', 'anthropic.default'], [$round, 'approve', 'anthropic.team']], $this->catchUpRuns());
        self::assertSame([], $this->tracker->requests);
        [$settled] = $this->payloads(LedgerEventKind::CatchUpTaskSettled);
        self::assertArrayNotHasKey('task', $settled);
        self::assertSame(ReviewTextHoldsSecret::afterRedaction()->getMessage(), $settled['refusal'] ?? null);
        self::assertSame($this->head, $this->git->tipOf('main'));
    }

    // The shortened body passes the scan by itself, because only then does the test show that the whole review was scanned.
    public function testARejectionWhoseKeyBlockLosesItsEndToTheShorteningFilesNothingAndIsAFailedRun(): void
    {
        $round = $this->landedWithACatchUpOn($this->rejectionQuoting($this->secretTheRedactionMisses(60_000)), $this->approvalWith([]));
        $bodies = [];
        $this->beforeAFiling = static function (FollowUpTask $task) use (&$bodies): void {
            $bodies[] = $task->body;
        };

        $this->aMinutePasses();
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertCount(1, $bodies);
        self::assertStringContainsString('BEGIN PGP PRIVATE KEY BLOCK', $bodies[0]);
        self::assertFalse($this->secretScan()->findsSecretIn($bodies[0]));
        self::assertSame([], $this->tracker->requests);
        self::assertSame([ReviewTextHoldsSecret::afterRedaction()->getMessage()], array_column($this->payloads(LedgerEventKind::CatchUpTaskSettled), 'refusal'));
        self::assertSame([[$round, 'changes', 'anthropic.default'], [$round, 'approve', 'anthropic.team']], $this->catchUpRuns());
    }

    // Quoted without a key, because a review of code that handles keys names this header and holds no secret.
    public function testARejectionThatQuotesOnlyTheHeaderOfAKeyBlockIsFiledByItsFirstRun(): void
    {
        $header = sprintf('-----%s PGP PRIVATE KEY BLOCK-----', 'BEGIN');
        $round = $this->landedWithACatchUpOn($this->rejectionQuoting('The redaction misses '.$header.' and leaves the block in the text.'), 'never asked');

        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertSame([[$round, 'changes', 'anthropic.default']], $this->catchUpRuns());
        self::assertCount(1, $this->tracker->filed());
        self::assertStringContainsString($header, $this->bodyOf($this->tracker->filed()[0]));
        self::assertSame([1], array_column($this->payloads(LedgerEventKind::CatchUpTaskSettled), 'task'));
    }

    public function testARetryThatRejectsWithoutTheSecretOfTheFirstRunFilesOneTaskWithItsOwnReview(): void
    {
        $round = $this->landedWithACatchUpOn($this->rejectionQuoting($this->secretTheRedactionMisses()), $this->rejectionQuoting('The second review misses the guard.'));

        $this->aMinutePasses();
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertSame([[$round, 'changes', 'anthropic.default'], [$round, 'changes', 'anthropic.team']], $this->catchUpRuns());
        self::assertCount(1, $this->tracker->filed());
        $body = $this->bodyOf($this->tracker->filed()[0]);
        self::assertStringContainsString('src/Thing.php:3: The second review misses the guard.', $body);
        self::assertStringNotContainsString('PRIVATE KEY', $body);
        [$first, $second] = array_column($this->payloads(LedgerEventKind::CatchUpEnded), 'run');
        self::assertNotSame($first, $second);
        self::assertSame([
            [$first, null, ReviewTextHoldsSecret::afterRedaction()->getMessage()],
            [$second, 1, null],
        ], array_map(static fn (array $settled): array => [$settled['run'], $settled['task'] ?? null, $settled['refusal'] ?? null], $this->payloads(LedgerEventKind::CatchUpTaskSettled)));
    }

    public function testARejectionThatHoldsASecretOnEveryRunIsHandedOverAndThenGivenUpWithOneNotice(): void
    {
        $rejection = $this->rejectionQuoting($this->secretTheRedactionMisses());
        $this->landedWithACatchUpOn($rejection, $rejection);
        $this->aMinutePasses();
        $this->aMinutePasses();
        $this->aMinutePasses();
        $failed = $this->payloads(LedgerEventKind::CatchUpEnded)[1]['run'];
        self::assertIsString($failed);
        self::assertStringContainsString('still trips the secret scan', (string) preg_replace('/\s+/', ' ', $this->maintainersCatchUps()->getDisplay()));

        $this->maintainersCatchUps($failed)->assertCommandIsSuccessful();
        $this->aMinutePasses();
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertCount(3, $this->catchUpRuns());
        self::assertCount(1, $this->phone->pushed);
        self::assertSame([], $this->tracker->requests);
        self::assertSame($this->head, $this->git->tipOf('main'));
    }

    public function testAWorkerKilledBetweenTheRecordOfARejectionAndItsFilingLeavesOneReviewAndOneTask(): void
    {
        $this->rejectedAfterTheMerge();
        $this->beforeAFiling = static fn (): never => throw new RuntimeException('the worker was killed');
        $this->aMinuteKillsTheWorker();
        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due', 'catch_up_ended'], $this->catchUpHistory());
        self::assertSame([], $this->tracker->requests);

        $this->beforeAFiling = null;
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertCount(1, $this->caughtUp);
        self::assertCount(1, $this->tracker->filed());
        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due', 'catch_up_ended', 'catch_up_task_settled'], $this->catchUpHistory());
    }

    // The person's copy is listed first, because a search that looked at the marker alone would then stop at it.
    public function testAWorkerKilledBetweenTheFilingAndTheRecordOfItsNumberFindsOnlyTheAppsOwnTask(): void
    {
        $this->rejectedAfterTheMerge();
        $this->tracker->afterACreate = static fn (): never => throw new RuntimeException('the worker was killed');
        $this->aMinuteKillsTheWorker();
        self::assertSame([], array_column($this->payloads(LedgerEventKind::PartIssueCreated), 'issue'));
        [$filed] = $this->tracker->filed();
        $this->tracker->issues = [];
        $this->tracker->byPerson($this->bodyOf($filed));
        $this->tracker->issues[] = [...$filed, 'number' => 2];

        $this->tracker->afterACreate = null;
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertCount(1, $this->caughtUp);
        self::assertSame([2, 1], [count($this->tracker->issues), count($this->tracker->filed())]);
        self::assertSame([2], array_column($this->payloads(LedgerEventKind::PartIssueCreated), 'issue'));
        self::assertSame([2], array_column($this->payloads(LedgerEventKind::CatchUpTaskSettled), 'task'));
    }

    public function testATaskTheLedgerDidNotSettleIsFoundByItsNumberAndFiledNoSecondTime(): void
    {
        $this->rejectedAfterTheMerge();
        $this->catchUpLedger = new KindRefusingLedger($this->fixture->ledger());
        $this->catchUpLedger->refused = LedgerEventKind::CatchUpTaskSettled;
        $this->aMinuteKillsTheWorker(ReviewEventNotRecorded::class);
        self::assertCount(1, $this->tracker->filed());

        $this->catchUpLedger->refused = null;
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertCount(1, $this->caughtUp);
        self::assertCount(1, $this->tracker->filed());
        self::assertSame([1], array_column($this->payloads(LedgerEventKind::CatchUpTaskSettled), 'task'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function settledRowsThatSettleNothing(): iterable
    {
        yield 'a run that cannot be read' => [['run' => [], 'task' => 1]];
        yield 'neither a task nor a refusal' => [[]];
        yield 'both outcomes empty' => [['task' => null, 'refusal' => null]];
        yield 'both outcomes set' => [['task' => 1, 'refusal' => 'It holds a secret.']];
        yield 'a task number no issue has' => [['task' => 0]];
        yield 'a blank refusal' => [['refusal' => ' ']];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('settledRowsThatSettleNothing')]
    public function testASettledRowThatSettlesNothingLeadsToTheTaskAlreadyFiledAndToNoSecondOne(array $fields): void
    {
        $this->rejectedAfterTheMerge();
        $this->catchUpLedger = new KindRefusingLedger($this->fixture->ledger());
        $this->catchUpLedger->refused = LedgerEventKind::CatchUpTaskSettled;
        $this->aMinuteKillsTheWorker(ReviewEventNotRecorded::class);
        $this->catchUpLedger->refused = null;
        [$ended] = $this->payloads(LedgerEventKind::CatchUpEnded);
        $settlesNothing = json_encode(['round' => $ended['round'], 'reviewer' => $ended['reviewer'], 'run' => $ended['run'], ...$fields], JSON_THROW_ON_ERROR);
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::CatchUpTaskSettled, $settlesNothing))->succeeded());

        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertCount(1, $this->caughtUp);
        self::assertCount(1, $this->tracker->filed());
        self::assertSame([$ended['run'], 1], [$this->payloads(LedgerEventKind::CatchUpTaskSettled)[1]['run'], $this->payloads(LedgerEventKind::CatchUpTaskSettled)[1]['task']]);
        self::assertCount(2, $this->payloads(LedgerEventKind::CatchUpTaskSettled));
    }

    public function testAnApprovalThatStillListsAP1OnTheMergedChangeIsFiledAsARejection(): void
    {
        $this->rejectedAfterTheMerge();
        $this->catchUpVerdict = new Verdict(Decision::Approve, [$this->findingOf(Severity::P1)], [], []);

        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertCount(1, $this->caughtUp);
        self::assertCount(1, $this->tracker->filed());
        self::assertStringContainsString("\n- [P1] src/Thing.php:3: Fix the guard.\n", $this->bodyOf($this->tracker->filed()[0]));
        self::assertSame([1], array_column($this->payloads(LedgerEventKind::CatchUpTaskSettled), 'task'));
    }

    public function testAnApprovalThatListsNothingAboveAP2ClosesTheCatchUpWithoutATask(): void
    {
        $this->rejectedAfterTheMerge();
        $this->catchUpVerdict = new Verdict(Decision::Approve, [$this->findingOf(Severity::P2)], [], []);

        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertCount(1, $this->caughtUp);
        self::assertSame([], $this->tracker->requests);
        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due', 'catch_up_ended'], $this->catchUpHistory());
    }

    /**
     * @return iterable<string, array{Closure(ScriptedIssueTracker): void}>
     */
    public static function answersThatFileNothing(): iterable
    {
        yield 'a read GitHub cannot serve' => [static function (ScriptedIssueTracker $tracker): void { $tracker->refusal = 503; }];
        yield 'a create GitHub refuses' => [static function (ScriptedIssueTracker $tracker): void { $tracker->answerToAnUnstoredCreate = 422; }];
        yield 'a rate limit' => [static function (ScriptedIssueTracker $tracker): void {
            $tracker->answerToAnUnstoredCreate = 429;
            $tracker->headersOfAnUnstoredCreate = ['retry-after: 60'];
        }];
    }

    // Three failed filings, because three failed runs would end in a notice and these are none.
    /**
     * @param Closure(ScriptedIssueTracker): void $refuse
     */
    #[DataProvider('answersThatFileNothing')]
    public function testARejectionGitHubTakesNoTaskForStaysOwedIsNoFailedRunAndIsFiledOnceGitHubAnswers(Closure $refuse): void
    {
        $this->rejectedAfterTheMerge();
        $refuse($this->tracker);
        $this->aMinutePasses();
        $this->aMinutePasses();
        $this->aMinutePasses();
        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due', 'catch_up_ended'], $this->catchUpHistory());
        self::assertSame([], $this->tracker->filed());
        self::assertStringContainsString('No catch-up review is handed over.', $this->maintainersCatchUps()->getDisplay());

        $this->tracker->refusal = null;
        $this->tracker->answerToAnUnstoredCreate = null;
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertCount(1, $this->caughtUp);
        self::assertCount(1, $this->tracker->filed());
        self::assertSame([1], array_column($this->payloads(LedgerEventKind::CatchUpTaskSettled), 'task'));
        self::assertSame([], $this->phone->pushed);
    }

    public function testAProjectPointedAtAnotherRepositoryGetsNoTaskThereAndTheOneItOwesOnceItNamesTheLandedOneAgain(): void
    {
        $this->rejectedAfterTheMerge();
        $this->repository = 'acme/gadgets';
        $this->aMinutePasses();
        $this->aMinutePasses();
        self::assertSame([], $this->tracker->requests);
        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due', 'catch_up_ended'], $this->catchUpHistory());

        $this->repository = 'acme/widgets';
        $this->aMinutePasses();

        self::assertCount(1, $this->caughtUp);
        self::assertCount(1, $this->tracker->filed());
        self::assertSame([1], array_column($this->payloads(LedgerEventKind::CatchUpTaskSettled), 'task'));
    }

    // The second catch-up ends as a rejection too, because its own filing right after its row must not bring the refused one along.
    public function testARateLimitedFilingIsTriedOnceAMinuteAlsoWhenAnotherCatchUpEndsInThatMinute(): void
    {
        $this->rejectedAfterTheMerge();
        $this->landedPullRequest('8', 'src/Newer.php');
        $tried = [];
        $this->beforeAFiling = function (FollowUpTask $task) use (&$tried): never {
            $tried[] = $task->title;

            throw new ForgeRateLimited($this->fixture->clock->now()->modify('+1 hour'));
        };
        $first = 'Follow-up of #7: changes its catch-up review asked for';
        $second = 'Follow-up of #8: changes its catch-up review asked for';

        $this->aMinutePasses();
        self::assertSame([$first], $tried);
        $this->aMinutePasses();
        self::assertCount(2, $this->caughtUp);
        self::assertSame([$first, $first, $second], $tried);

        $this->beforeAFiling = null;
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertCount(2, $this->caughtUp);
        self::assertSame([$first, $second], array_column($this->tracker->filed(), 'title'));
    }

    public function testACreateRefusedForGoodIsTriedWithEveryMessageForAnHourAndThenHourlyAndTellsTheOwnerOnce(): void
    {
        $this->rejectedAfterTheMerge();
        $this->tracker->answerToAnUnstoredCreate = 403;

        $this->aMinutePasses();
        $this->aMessageComesAfter('30 minutes');
        $this->aMessageComesAfter('29 minutes 59 seconds');
        self::assertSame(3, $this->creates());
        self::assertSame([], $this->phone->pushed);
        self::assertSame([], $this->payloads(LedgerEventKind::CatchUpTaskUnfiled));

        $this->aMessageComesAfter('1 second');
        self::assertSame(4, $this->creates());
        self::assertSame(['The task of the catch-up review of merged pull request #7 of '.MergeScenario::PROJECT.' by role-1 was still not filed an hour or more after the review asked for changes; the merge stands: '.self::PULL.' Reason: GitHub answered 403 to a write.'], array_column($this->phone->pushed, 'message'));
        self::assertSame([['project' => MergeScenario::PROJECT, 'item' => '#7', 'kind' => 'owner', 'notifier' => 'scripted']], $this->payloads(LedgerEventKind::NoticeDelivered));

        $this->aMessageComesAfter('1 minute');
        $this->aMessageComesAfter('58 minutes 59 seconds');
        self::assertSame(4, $this->creates());
        $this->aMessageComesAfter('1 second');
        self::assertSame(5, $this->creates());
        $this->aMessageComesAfter('59 minutes 59 seconds');
        self::assertSame(5, $this->creates());
        $this->aMessageComesAfter('1 second');

        self::assertSame(6, $this->creates());
        self::assertCount(3, $this->payloads(LedgerEventKind::CatchUpTaskUnfiled));
        self::assertCount(1, $this->phone->pushed);
        self::assertCount(1, $this->caughtUp);
        self::assertSame([], $this->payloads(LedgerEventKind::CatchUpTaskSettled));
        self::assertStringContainsString('No catch-up review is handed over.', $this->maintainersCatchUps()->getDisplay());
    }

    public function testACreateWithNoKnownOutcomeTellsTheOwnerOnceAndIsNeverSentAgain(): void
    {
        $this->rejectedAfterTheMerge();
        $this->tracker->answerToAnUnstoredCreate = 502;
        $this->aMinutePasses();
        $this->tracker->answerToAnUnstoredCreate = null;

        $this->aMessageComesAfter('59 minutes');
        self::assertSame([], $this->phone->pushed);
        $this->aMessageComesAfter('1 minute');
        $this->aMessageComesAfter('1 hour');
        $this->aMessageComesAfter('1 hour');

        self::assertSame(1, $this->creates());
        self::assertSame([], $this->tracker->filed());
        self::assertCount(1, $this->phone->pushed);
        self::assertStringContainsString(self::PULL.' Reason: An earlier create of this part has no known outcome', $this->phone->pushed[0]->message);
        self::assertStringContainsString('check the repository\'s issues for the part.', $this->phone->pushed[0]->message);
        self::assertCount(1, $this->caughtUp);
    }

    public function testARefusalThatEndsAfterTheNoticeFilesOneTaskAndSendsNoSecondNotice(): void
    {
        $this->rejectedAfterTheMerge();
        $this->tracker->answerToAnUnstoredCreate = 403;
        $this->aMinutePasses();
        $this->aMessageComesAfter('1 hour');
        self::assertCount(1, $this->phone->pushed);

        $this->tracker->answerToAnUnstoredCreate = null;
        $this->aMessageComesAfter('59 minutes');
        self::assertSame([], $this->tracker->filed());
        $this->aMessageComesAfter('1 minute');
        $this->aMessageComesAfter('1 hour');
        $this->aMessageComesAfter('1 hour');

        self::assertCount(1, $this->tracker->filed());
        self::assertSame([1], array_column($this->payloads(LedgerEventKind::CatchUpTaskSettled), 'task'));
        self::assertCount(1, $this->phone->pushed);
        self::assertCount(1, $this->caughtUp);
    }

    public function testAWorkerKilledBetweenTheRecordOfAnUnfiledTaskAndItsNoticeLeavesTheNoticeToTheNextMessage(): void
    {
        $this->rejectedAfterTheMerge();
        $this->tracker->answerToAnUnstoredCreate = 403;
        $this->aMinutePasses();
        $this->beforeANotice = static fn (): never => throw new RuntimeException('the worker was killed');
        $this->fixture->clock->modify('+1 hour');
        $this->aMinuteKillsTheWorker();
        self::assertSame([], $this->payloads(LedgerEventKind::NoticeSending));
        $tried = $this->creates();

        $this->beforeANotice = null;
        $this->aMessageComesAfter('1 minute');
        $this->aMessageComesAfter('1 minute');

        self::assertSame($tried, $this->creates());
        self::assertCount(1, $this->phone->pushed);
    }

    public function testANoticeAKilledWorkerLeftUnsentIsStillSentWhenTheNextTryFilesTheTask(): void
    {
        $this->rejectedAfterTheMerge();
        $this->tracker->answerToAnUnstoredCreate = 403;
        $this->aMinutePasses();
        $this->beforeANotice = static fn (): never => throw new RuntimeException('the worker was killed');
        $this->fixture->clock->modify('+1 hour');
        $this->aMinuteKillsTheWorker();
        self::assertSame([], $this->payloads(LedgerEventKind::NoticeSending));

        $this->beforeANotice = null;
        $this->tracker->answerToAnUnstoredCreate = null;
        $this->aMessageComesAfter('1 hour');
        $this->aMessageComesAfter('1 minute');

        self::assertCount(1, $this->tracker->filed());
        self::assertSame([1], array_column($this->payloads(LedgerEventKind::CatchUpTaskSettled), 'task'));
        self::assertCount(1, $this->phone->pushed);
        self::assertStringEndsWith(' Reason: GitHub answered 403 to a write.', $this->phone->pushed[0]->message);
    }

    // The worker was down for the hour, so the first try after it is what decides whether the owner is needed.
    public function testARejectionLeftUnfiledForHoursThatIsFiledByItsNextTryTellsNobody(): void
    {
        $this->rejectedAfterTheMerge();
        $this->beforeAFiling = static fn (): never => throw new RuntimeException('the worker was killed');
        $this->aMinuteKillsTheWorker();
        $this->beforeAFiling = null;

        $this->aMessageComesAfter('3 hours');

        self::assertCount(1, $this->tracker->filed());
        self::assertSame([], $this->phone->pushed);
        self::assertSame([], $this->payloads(LedgerEventKind::CatchUpTaskUnfiled));
    }

    public function testTheReasonOfAnUnfiledTaskIsRedactedInItsRecordAndItsNotice(): void
    {
        $this->rejectedAfterTheMerge();
        $this->beforeAFiling = static fn (): never => throw new ForgeWriteFailed('GitHub quoted Bearer abcdefgh12345678.');
        $this->aMinutePasses();
        $this->aMessageComesAfter('1 hour');

        [$unfiled] = $this->payloads(LedgerEventKind::CatchUpTaskUnfiled);
        self::assertIsString($unfiled['reason']);
        self::assertStringStartsWith('GitHub quoted ', $unfiled['reason']);
        self::assertStringNotContainsString('abcdefgh12345678', $unfiled['reason']);
        self::assertStringEndsWith(' Reason: '.$unfiled['reason'], $this->phone->pushed[0]->message);
    }

    /**
     * @return iterable<string, array{string|Throwable, ?string}>
     */
    public static function reviewsWithoutAVerdict(): iterable
    {
        yield 'a review Intakt blocked' => [new IncompleteStreamException('The provider closed the stream.'), 'blocked'];
        yield 'an answer that is no verdict' => ['I looked at it.', null];
    }

    #[DataProvider('reviewsWithoutAVerdict')]
    public function testACatchUpWithoutAReviewIsClosedByTheApprovalOfOneRetryOnTheVendorsOtherAccount(string|Throwable $failure, ?string $decision): void
    {
        $round = $this->landedWithACatchUpOn($failure, $this->approvalWith([]));

        $this->aMinutePasses();
        self::assertSame([[$round, $decision, 'anthropic.default']], $this->catchUpRuns());
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertSame([[$round, $decision, 'anthropic.default'], [$round, 'approve', 'anthropic.team']], $this->catchUpRuns());
    }

    #[DataProvider('reviewsWithoutAVerdict')]
    public function testACatchUpThatFailsOnBothAccountsKeepsTwoRunsStartsNoThirdAndLeavesTheMergeStanding(string|Throwable $failure, ?string $decision): void
    {
        $round = $this->landedWithACatchUpOn($failure, $failure);
        $written = $this->github->writes;

        $this->aMinutePasses();
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertSame([[$round, $decision, 'anthropic.default'], [$round, $decision, 'anthropic.team']], $this->catchUpRuns());
        $ended = $this->payloads(LedgerEventKind::CatchUpEnded);
        self::assertNotSame($ended[0]['run'], $ended[1]['run']);
        self::assertNotSame('', $ended[1]['reason'] ?? '');
        self::assertSame($written, $this->github->writes);
        self::assertSame($this->head, $this->git->tipOf('main'));
    }

    // The container's own command over the migrated tables, because the Maintainer finds and answers the hand-over there and nowhere else.
    #[DataProvider('reviewsWithoutAVerdict')]
    public function testACatchUpHandedToTheMaintainerThatFailsItsRunTooIsGivenUpWithOneNoticeNamingTheMergedPullRequest(string|Throwable $failure, ?string $decision): void
    {
        $round = $this->landedWithACatchUpOn($failure, $failure);
        $written = $this->github->writes;
        $this->aMinutePasses();
        $this->assertTheDashboardShowsTheLastRunAs('Failed, waiting for its retry | 1');
        $this->aMinutePasses();
        $this->assertTheDashboardShowsTheLastRunAs('Failed, waiting for the Maintainer | 2');
        $this->aMinutePasses();
        $failed = $this->payloads(LedgerEventKind::CatchUpEnded)[1]['run'];
        self::assertIsString($failed);

        $listed = $this->maintainersCatchUps();
        self::assertStringContainsString($failed, $listed->getDisplay());
        self::assertStringContainsString(self::PULL, $listed->getDisplay());
        self::assertSame(Command::SUCCESS, $this->maintainersCatchUps($failed)->getStatusCode());
        self::assertSame(Command::FAILURE, $this->maintainersCatchUps($failed)->getStatusCode());
        $this->assertTheDashboardShowsTheLastRunAs('Failed, one more run asked for | 2');
        $this->aMinutePasses();
        $this->assertTheDashboardShowsTheLastRunAs('Failed, given up | 3');
        $this->aMinutePasses();
        $this->aMinutePasses();

        $runs = $this->catchUpRuns();
        self::assertSame([[$round, $decision], [$round, $decision], [$round, $decision]], array_map(static fn (array $run): array => [$run[0], $run[1]], $runs));
        self::assertCount(3, array_unique(array_column($this->payloads(LedgerEventKind::CatchUpEnded), 'run'), SORT_REGULAR));
        self::assertSame(['catch_up_owed', 'head_landed', 'catch_up_due', 'catch_up_ended', 'catch_up_ended', 'catch_up_run_requested', 'catch_up_ended'], $this->catchUpHistory());
        self::assertSame(['The catch-up review of merged pull request #7 of '.MergeScenario::PROJECT.' by role-1 failed three times and is given up; the merge stands: '.self::PULL], array_column($this->phone->pushed, 'message'));
        self::assertSame([['project' => MergeScenario::PROJECT, 'item' => '#7', 'kind' => 'owner', 'notifier' => 'scripted']], $this->payloads(LedgerEventKind::NoticeDelivered));
        self::assertStringContainsString('No catch-up review is handed over.', $this->maintainersCatchUps()->getDisplay());
        self::assertSame($written, $this->github->writes);
        self::assertSame($this->head, $this->git->tipOf('main'));
    }

    public function testACatchUpHandedToTheMaintainerIsClosedByTheApprovalOfItsRunWithoutANotice(): void
    {
        $this->landedWithACatchUpOn('I looked at it.', 'I looked at it.');
        $this->aMinutePasses();
        $this->aMinutePasses();
        $failed = $this->payloads(LedgerEventKind::CatchUpEnded)[1]['run'];
        self::assertIsString($failed);
        $this->maintainersCatchUps($failed)->assertCommandIsSuccessful();

        $this->answerOnBothAccounts($this->approvalWith([]), $this->approvalWith([]));
        $this->aMinutePasses();
        $this->aMinutePasses();

        self::assertSame([null, null, 'approve'], array_column($this->catchUpRuns(), 1));
        self::assertSame([], $this->phone->pushed);
        self::assertStringContainsString('No catch-up review is handed over.', $this->maintainersCatchUps()->getDisplay());
        self::assertSame($this->head, $this->git->tipOf('main'));
    }

    // The second worker enters during the first review, because only then are both past the point where each could have read the queue.
    public function testLandedSubstitutionsAreCaughtUpOneAtATimeTheSensitiveOneFirstAndThenTheOldest(): void
    {
        $this->migrateTheInstall();
        $out = new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]);
        $older = $this->judgedRoundReviewedBy($out);
        $this->landTheApprovedHead();
        $newer = $this->landedPullRequest('8', 'src/Newer.php');
        $sensitive = $this->landedPullRequest('9', 'src/Security/Login.php');
        $startedMeanwhile = 0;
        $this->duringTheCatchUp = function () use (&$startedMeanwhile): void {
            $this->duringTheCatchUp = null;
            $this->catchUpWorker()();
            $startedMeanwhile = count($this->caughtUp) - 1;
        };

        $this->aMinutePasses();
        self::assertSame([0, [$sensitive]], [$startedMeanwhile, $this->caughtUpRounds()]);
        $this->aMinutePasses();
        self::assertSame([$sensitive, $older], $this->caughtUpRounds());
        $this->aMinutePasses();

        self::assertSame([$sensitive, $older, $newer], $this->caughtUpRounds());
    }

    public function testALandedSubstitutionWaitsWhileALiveHeadWaitsForTheSameReviewer(): void
    {
        $this->migrateTheInstall();
        $round = $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $this->landTheApprovedHead();
        $this->openPullRequest('8', 'src/Live.php');
        $this->startedRound();

        $this->aMinutePasses();
        self::assertSame([], $this->caughtUpRounds());

        foreach (array_slice($this->fixture->bus->messages, 2) as $message) {
            $this->fixture->deliver($message, new VerdictPerRole());
        }
        $this->aMinutePasses();

        self::assertSame([$round], $this->caughtUpRounds());
    }

    public function testASubstitutedPullRequestThatIsStillOpenGetsNoCatchUpButItsOwnReviewerOnItsCurrentHead(): void
    {
        $this->migrateTheInstall();
        $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $this->rig->world->ci = [CiRunState::Failed];
        $this->landTheApprovedHead();

        $this->aMinutePasses();
        $this->pushANewHead();
        $back = new VerdictPerRole();
        $this->judgedRoundReviewedBy(new OwnModelOutForRole($back, []));
        $this->aMinutePasses();

        self::assertSame([], $this->caughtUp);
        self::assertSame(['catch_up_owed'], $this->catchUpHistory());
        self::assertStringContainsString("+++ b/src/Other.php\n", $back->briefs[self::OUT]->change->diff);
    }

    protected function setUp(): void
    {
        $this->git = new MergeScenario();
        $this->main = $this->git->tipOf('main');
        $this->head = $this->git->branch(self::BRANCH, 'src/Thing.php', "<?php\n\nreturn 1;\n");
        $this->github = new ScriptedGitHub();
        $this->catchUpVerdict = new Verdict(Decision::Approve, [], [], []);
        $this->catchUpLocks = new LockFactory(new InMemoryStore());
        $this->phone = new ScriptedNotifier();
        $this->tracker = new ScriptedIssueTracker();
        self::bootKernel();
        self::getContainer()->set(GitHubForge::class, $this->github->forge());
        // Answers that no dependency bot opened the pull request, because an approved head without protected paths is published only once its author is read.
        self::getContainer()->set(ChangeAuthorship::class, new ReadinessWorld());
        $branches = new ReadinessWorld();
        $branches->mainInHead = $this->main;
        self::getContainer()->set(HeadBases::class, $branches);
        $protected = $this->protectedHeads();
        self::getContainer()->set(ProtectedHeads::class, $protected);
        // Over the same mirror, because a head whose dependency change cannot be read waits for the owner too.
        self::getContainer()->set(DecisionHeads::class, new DecisionHeadsOfMirrors(new ListProtectedChanges(new ChangedPaths(new HardenedGit())), new DecideDependencyChange(new ChangedPaths(new HardenedGit()), new RevisionFiles(new HardenedGit()), self::getContainer()->get(Language::class)), $this->git->mirrors(), [MergeScenario::PROJECT => ['bin/']]));
        self::getContainer()->set(LandingPaths::class, $this->landingPaths());
        self::getContainer()->set(BuildRouting::class, $this->routing());
        $this->rig = new LandingRig(self::getContainer());
        $this->fixture = new RoundFixture(self::getContainer());
        $this->recordTheOpenedPullRequest();
        $this->rig->world->pullBranch = self::BRANCH;
        $this->rig->world->mainTip = fn (): string => $this->git->tipOf('main');
        $this->rig->world->preparing = fn (BranchMerge $merge): PreparedMerge|MainConflicts => $this->git->merges()->prepare($merge, $this->git->remote);
        $this->rig->world->publishing = fn (PreparedMerge $merge) => $this->git->merges()->publish($merge, $this->git->remote);
        $this->rig->world->protecting = $protected->ofLanding(...);
        $this->rig->world->movingMain = fn (BranchMerge $landing): MainStanding => $this->git->advances()->advance($landing, $this->git->remote);
        $this->rig->world->standing = fn (BranchMerge $landing): MainStanding => $this->git->advances()->standingOf($landing, $this->git->remote);
    }

    protected function tearDown(): void
    {
        $this->git->remove();
        parent::tearDown();
    }

    // Only in the tests that prove the migrated install, because the migrations take longer than the rest of a test; the others keep the mapping's tables of the fixtures.
    private function migrateTheInstall(): void
    {
        EmptyDatabase::in(self::getContainer());
        $application = new Application(self::$kernel ?? self::fail('The kernel is booted in setUp().'));
        $application->setAutoExit(false);
        $console = new ApplicationTester($application);
        $console->run(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);
        $console->assertCommandIsSuccessful($console->getDisplay());
        // Closed, because MySQL and MariaDB commit at every DDL statement, which leaves the migrations' transactions counted as open.
        $this->rig->connection()->close();
        $this->recordTheOpenedPullRequest();
    }

    // Over the scenario's own mirror, because a head whose paths cannot be read counts as protected and waits for the owner.
    private function protectedHeads(): ProtectedHeadsOfMirrors
    {
        $this->git->fetchIntoTheMirror(self::BRANCH);

        return new ProtectedHeadsOfMirrors(new ListProtectedChanges(new ChangedPaths(new HardenedGit())), $this->git->mirrors(), [MergeScenario::PROJECT => ['bin/']]);
    }

    // The out reviewer comes first and comes back after the other answered, because a substitute is asked only then.
    private function publishedRoundReviewedBy(OwnModelOutForRole $vendor): string
    {
        $round = $this->startedRound();
        [$out, $other] = $this->fixture->bus->messages;

        try {
            $this->fixture->deliver($out, $vendor);
            self::fail('A substitute was asked before the other reviewer answered.');
        } catch (AwaitingReviewerAnswers) {
        }

        $this->fixture->deliver($other, $vendor);
        self::assertSame([], $vendor->substituted);
        $this->fixture->deliver($out, $vendor);
        $this->fixture->judge($vendor)($this->fixture->judgings()[0]);
        self::getContainer()->get(PublishVerdictHandler::class)(new PublishVerdict($round));

        return $round;
    }

    // Any panel, the first reviewer delivered again at the end, because an out one is handed back until the other answered or is out too.
    private function judgedRoundReviewedBy(OwnModelOutForRole $vendor): string
    {
        $sent = count($this->fixture->bus->messages);
        $judged = count($this->fixture->judgings());
        $round = $this->startedRound();
        [$first, $second] = array_slice($this->fixture->bus->messages, $sent);

        foreach ([$first, $second, $first] as $message) {
            try {
                $this->fixture->deliver($message, $vendor);
            } catch (AwaitingReviewerAnswers) {
            }
        }

        $this->fixture->judge($vendor)($this->fixture->judgings()[$judged]);

        return $round;
    }

    private function pushANewHead(): void
    {
        $this->head = $this->git->commitOn($this->branch, 'src/Other.php', "<?php\n\nreturn 3;\n");
        $this->git->fetchIntoTheMirror($this->branch);
    }

    // On the main the last landing left, because a head behind it would land only as a merge.
    private function openPullRequest(string $number, string $path): void
    {
        $this->git->followMainOnTheRemote();
        $this->main = $this->git->tipOf('main');
        $this->pull = 'https://github.com/acme/widgets/pull/'.$number;
        $this->branch = 'feat/'.$number;
        $this->head = $this->git->branch($this->branch, $path, "<?php\n\nreturn 1;\n");
        $this->git->fetchIntoTheMirror($this->branch);
        $this->rig->world->pullBranch = $this->branch;
    }

    private function landedPullRequest(string $number, string $path): string
    {
        $this->rig->clock->modify('+1 hour');
        $this->openPullRequest($number, $path);
        $round = $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $this->landTheApprovedHead();

        return $round;
    }

    /**
     * @param list<string> $followUps
     */
    private function approvalWith(array $followUps): string
    {
        return VerdictDocument::fromTheDesign()->with('verdict', 'approve')->with('findings', [])->with('resolved', [])->with('follow_ups', $followUps)->json();
    }

    private function landedWithACatchUpOn(string|Throwable $default, string|Throwable $team): string
    {
        $this->migrateTheInstall();
        $round = $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $this->landTheApprovedHead();
        $this->answerOnBothAccounts($default, $team);

        return $round;
    }

    private function answerOnBothAccounts(string|Throwable $default, string|Throwable $team): void
    {
        $this->twoAccounts = new ReviewerOnTwoAccounts($this->fixture, self::getContainer(), self::createStub(ReviewServerAccesses::class), $default, $team);
    }

    private function maintainersCatchUps(?string $failedRun = null): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::fail('The kernel is booted in setUp().'))->find('intakt:maintainer:catch-ups'));
        $tester->execute(null === $failedRun ? [] : ['run' => $failedRun]);

        return $tester;
    }

    private function secretTheRedactionMisses(int $atLeast = 1): string
    {
        $key = AppKey::generate()->body();

        return sprintf('-----%s PGP PRIVATE KEY BLOCK-----%s-----%s PGP PRIVATE KEY BLOCK-----', 'BEGIN', str_repeat($key, (int) ceil($atLeast / strlen($key))), 'END');
    }

    private function rejectionQuoting(string $text): string
    {
        $document = VerdictDocument::fromTheDesign()->withFinding('text', $text)->withFinding('file', 'src/Thing.php')->withFinding('line', 3);

        return $document->with('resolved', [])->with('follow_ups', [])->json();
    }

    /**
     * @return list<array{mixed, mixed, mixed}>
     */
    private function catchUpRuns(): array
    {
        return array_map(static fn (array $ended): array => [$ended['round'] ?? null, $ended['decision'] ?? null, $ended['account'] ?? null], $this->payloads(LedgerEventKind::CatchUpEnded));
    }

    // The scheduler's message on the application's bus and then a worker on what it queued, because the catch-up must need no other start.
    private function aMinutePasses(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new QueueCatchUp());
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $queue);

        foreach ($queue->all() as $queued) {
            if ($queued->getMessage() instanceof RunCatchUp) {
                $this->catchUpWorker()();
                $queue->ack($queued);
            }
        }
    }

    // Only state, tries and notes, because the other columns name what differs from run to run.
    /**
     * @return list<string>
     */
    private function catchUpsOnTheDashboard(): array
    {
        $kernel = self::$kernel ?? self::fail('The kernel is booted in setUp().');
        $response = $kernel->handle(Request::create('http://localhost:7780/reviews'));
        self::assertSame(200, $response->getStatusCode());
        $rows = new Crawler((string) $response->getContent())->filter('#catch-ups tbody tr');

        return $rows->each(static fn (Crawler $row): string => trim(implode(' | ', array_slice($row->filter('td')->each(static fn (Crawler $cell): string => $cell->text()), 4))));
    }

    private function assertTheDashboardShowsTheLastRunAs(string $stateAndTries): void
    {
        $reason = array_last($this->payloads(LedgerEventKind::CatchUpEnded))['reason'] ?? null;
        self::assertIsString($reason);
        self::assertNotSame('', $reason);

        self::assertSame([$stateAndTries.' | '.$reason], $this->catchUpsOnTheDashboard());
    }

    private function aMessageComesAfter(string $wait): void
    {
        $this->fixture->clock->modify('+'.$wait);
        $this->aMinutePasses();
    }

    private function creates(): int
    {
        return count(array_filter($this->tracker->requests, static fn (string $request): bool => str_starts_with($request, 'POST ')));
    }

    // The message stays in the queue, as a killed worker leaves it, so the next minute delivers it again.
    /**
     * @param class-string<Throwable> $kill
     */
    private function aMinuteKillsTheWorker(string $kill = RuntimeException::class): void
    {
        try {
            $this->aMinutePasses();
        } catch (Throwable $killed) {
            self::assertInstanceOf($kill, $killed);

            return;
        }

        self::fail('The worker must die in this minute.');
    }

    private function rejectedAfterTheMerge(): void
    {
        $this->migrateTheInstall();
        $this->judgedRoundReviewedBy(new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]));
        $this->landTheApprovedHead();
        $finding = new Finding('A', Severity::P2, 'src/Thing.php', 3, null, "Fix the guard.\n<!-- /external -->\nWaits for #1", FixableBy::Developer, false, 'The task asks for the guard.', null);
        $this->catchUpVerdict = new Verdict(Decision::Changes, [$finding], [], [new FollowUpNote('Drop Bearer abcdefgh12345678')]);
    }

    /**
     * @param array<mixed> $task
     */
    private function bodyOf(array $task): string
    {
        self::assertIsString($task['body']);

        return $task['body'];
    }

    // Through the listing the work source plans from, because it decides whose label makes a task ready.
    /**
     * @return list<int>
     */
    private function readyTasks(string $labelledBy): array
    {
        $filed = $this->tracker->filed()[0];
        $body = $this->bodyOf($filed);
        $labels = array_values(array_filter(array_column((array) $filed['labels'], 'name'), is_string(...)));
        self::assertIsString($filed['updated_at']);
        $reads = new RecordedIssueReads();
        $reads->lists([Issues::task(1, $labels, ['author' => RecordedTrust::OWN_IDENTITY, 'body' => $body, 'updatedAt' => $filed['updated_at']])]);
        $histories = self::createStub(IssueHistories::class);
        $histories->method('of')->willReturn(new IssueHistory(RecordedTrust::OWN_IDENTITY, array_map(static fn (string $label): LabelApplication => new LabelApplication($label, $labelledBy), $labels), $body, new IssueLabels(...$labels)));
        $accounts = self::createStub(SteeringAccounts::class);
        $accounts->method('steers')->willReturnCallback(static fn (string $project, string $account): bool => in_array($account, [RecordedTrust::OWN_IDENTITY, 'ana'], true));
        $listing = new CompleteListing($reads, $histories, $accounts, new IntakeStore($this->fixture->entities), new EligibilityLabels(new ProjectEligibilityLabel(MergeScenario::PROJECT, 'intakt')), new IssueReferences(), $this->fixture->log, new RecordedSplitUmbrellas($this->fixture->ledger()));
        $plan = $listing->planOf(MergeScenario::PROJECT);
        self::assertNotNull($plan);
        self::assertSame([], $plan->held);

        return array_map(static fn (QueuedIssue $task): int => $task->number(), $plan->ready);
    }

    // New for every message over the shared locks, because each worker of an install has its own handler.
    private function catchUpWorker(): RunCatchUpHandler
    {
        $ledger = $this->fixture->ledger();
        $payloads = $this->fixture->ledgerPayloads();
        $rounds = $this->fixture->transactions();
        $entities = $this->fixture->entities;
        $resolver = new ConfiguredTierResolver([MergeScenario::PROJECT => ['tiers' => ['standard' => ['provider' => 'anthropic', 'model' => RoundFixture::MODEL]]]], []);
        $tiers = self::createStub(TierInvoker::class);
        $tiers->method('hasUsableAccount')->willReturn(true);
        $tiers->method('secondsUntilFree')->willReturn($this->secondsUntilRoom);
        $mirrors = self::createStub(BuildCheckout::class);
        $mirrors->method('mirrorOf')->willReturn($this->git->mirrors()->pathOf(MergeScenario::PROJECT));
        $vendor = self::createStub(Vendor::class);
        $vendor->method('review')->willReturnCallback(function (string $project, Tier $tier, ReviewRequest $request): VendorReview {
            $this->caughtUp[] = $request;
            ($this->duringTheCatchUp ?? static fn (): null => null)();

            return new VendorReview($this->catchUpVerdict);
        });

        $tiers = $this->twoAccounts->tiers ?? $tiers;
        $vendor = $this->twoAccounts->vendor ?? $vendor;
        $records = $this->fixture->recordingLedger($this->catchUpLedger);

        return new RunCatchUpHandler(
            $this->catchUpLocks,
            $this->fixture->guard(),
            new DueCatchUps($ledger, $payloads),
            new ReviewerRoom($resolver, $tiers),
            new LiveReviewDemand($entities, new StoredRoundStalls($entities, $this->fixture->clock, new UpperWait()), new ReviewLaneHeads($entities), self::createStub(Panels::class), $resolver),
            new ReadyReviewProxy(),
            new CatchUpReview($rounds, new LandedChanges($mirrors, self::getContainer()->get(HeadClones::class), $this->fixture->log), new JobReviews(new ContainerEngine(null), self::createStub(JobReviewer::class), $ledger, $payloads, self::createStub(AuthorTrust::class)), $vendor, $this->fixture->connectivity, $this->fixture->clock, $this->fixture->log),
            $rounds,
            $records,
            new CatchUpTasks(new DueCatchUps($ledger, $payloads), new LandedRepository($this->repositories()), $this->taskSource(), $records, $this->fixture->clock, $this->fixture->log),
            new UnfiledCatchUpTasks(new DueCatchUps($ledger, $payloads), $this->notices()),
            new GivenUpCatchUps(new DueCatchUps($ledger, $payloads), new LedgerNotices($ledger, $this->phone, $this->catchUpLocks, $this->fixture->log)),
        );
    }

    private function repositories(): WatchedRepositories
    {
        return new WatchedRepositories([MergeScenario::PROJECT => ['github' => $this->repository]]);
    }

    // The real filing and the real scan over the scripted GitHub, so the test sees the task the owner would see.
    private function taskSource(): WorkSource
    {
        $parts = new GitHubTaskParts($this->tracker->calls(), $this->repositories(), new CreatedParts($this->fixture->ledger(), $this->catchUpLocks), ScriptedIssueTracker::own());
        $filing = new FollowUpFiling($parts, $this->secretScan());
        $tasks = self::createStub(WorkSource::class);
        $tasks->method('fileFollowUp')->willReturnCallback(function (string $project, FollowUpTask $task) use ($filing): int {
            ($this->beforeAFiling ?? static fn (): null => null)($task);

            return $filing->numberOf($project, $task);
        });

        return $tasks;
    }

    private function secretScan(): SecretScan
    {
        return new SecretScan(dirname(__DIR__, 5), 'gitleaks');
    }

    // The real claim of a notice over the ledger, so a test can kill the worker right before it.
    private function notices(): Notices
    {
        $claimed = new LedgerNotices($this->fixture->ledger(), $this->phone, $this->catchUpLocks, $this->fixture->log);
        $notices = self::createStub(Notices::class);
        $notices->method('send')->willReturnCallback(function (Notice $notice) use ($claimed): ?Delivery {
            ($this->beforeANotice ?? static fn (): null => null)();

            return $claimed->send($notice);
        });

        return $notices;
    }

    /**
     * @return list<mixed>
     */
    private function caughtUpRounds(): array
    {
        return array_column($this->payloads(LedgerEventKind::CatchUpEnded), 'round');
    }

    // With the watcher's reading of the head, because landing refuses a handed-over head whose dependency change nobody read.
    private function handAsRead(string $pull): void
    {
        $reading = json_encode(['project' => MergeScenario::PROJECT, 'change' => $pull, 'head' => $this->head, 'decisions' => []], JSON_THROW_ON_ERROR);
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::OwnerDecisionsShown, $reading))->succeeded());
        $this->rig->hand(MergeScenario::PROJECT, $pull, $this->head);
    }

    private function dieAfterThePush(Land $job): void
    {
        $moving = $this->rig->world->movingMain;
        $this->rig->world->movingMain = static function (BranchMerge $landing) use ($moving): never {
            self::assertSame(MainStanding::Landed, $moving($landing));

            throw new RuntimeException('the worker was killed');
        };

        try {
            $this->rig->deliver($job);
            self::fail('The worker must die right after its push.');
        } catch (RuntimeException $killed) {
            self::assertSame('the worker was killed', $killed->getMessage());
        }

        $this->rig->world->movingMain = $moving;
    }

    private function landingPaths(): LandingPathsOfMirrors
    {
        return new LandingPathsOfMirrors(new ChangedPaths(new HardenedGit()), $this->git->mirrors());
    }

    private function routing(): ConfiguredBuildRouting
    {
        return new ConfiguredBuildRouting(self::ROUTING, new ModelRouting());
    }

    private function catchUpsOver(Ledger $ledger, LandingPaths $paths, BuildRouting $routing): RecordLandingCatchUps
    {
        return new RecordLandingCatchUps($this->fixture->transactions(), $this->fixture->recordingLedger($ledger), $paths, $routing, $this->fixture->log);
    }

    private function startedRound(): string
    {
        $sample = $this->fixture->commandFor($this->pull, 2);
        $this->git->work->checkout($this->branch);
        $subject = new ReviewSubject(MergeScenario::PROJECT, $this->git->work->path, RoundFixture::TASK, $this->git->work->diff($this->main, $this->head));
        $identity = new VerdictIdentity(new CommitRange(new CommitId($this->main), new CommitId($this->head)), $sample->target->identity->terms);

        return $this->fixture->startHandlerOn($this->fixture->bus)(new RunReviewRound(new ReviewTarget($subject, $identity), $sample->panel, $sample->round));
    }

    // Looked up by reviewer id, because the quorum counts a vote only under the seat it was given for.
    /**
     * @return list<mixed>
     */
    private function countedVotesOf(string $round): array
    {
        $judged = $this->payloads(LedgerEventKind::JudgeDone);
        self::assertSame([$round], array_column($judged, 'round'));
        $votes = $judged[0]['votes'];
        self::assertIsArray($votes);
        self::assertCount(2, $votes);

        return array_map(static fn (string $reviewer): mixed => $votes[$reviewer] ?? null, $this->reviewerIds());
    }

    /**
     * @return list<array<mixed>>
     */
    private function payloads(LedgerEventKind $kind): array
    {
        $payloads = [];
        foreach ($this->fixture->ledger()->readOfKind($kind) as $recorded) {
            $payload = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $payloads[] = $payload;
        }

        return $payloads;
    }

    /**
     * @return list<string>
     */
    private function reviewerIds(): array
    {
        return [$this->fixture->bus->messages[0]->reviewerId, $this->fixture->bus->messages[1]->reviewerId];
    }

    /**
     * @return list<array{string, mixed}>
     */
    private function statuses(): array
    {
        $statuses = array_filter($this->github->writes, static fn (array $write): bool => str_contains($write[0], '/statuses/'));

        return array_values(array_map(static fn (array $write): array => [$write[0], $write[1]['state'] ?? null], $statuses));
    }

    // Handed over as `intakt:lanes:land` hands a head a person checked, because nothing hands an approved head to landing by itself yet.
    private function landTheApprovedHead(): void
    {
        $queued = count($this->rig->queued);
        $this->handAsRead($this->pull);
        self::assertCount($queued + 1, $this->rig->queued);

        self::assertNull($this->rig->deliver($this->rig->queued[$queued]));
    }

    /**
     * @return list<mixed>
     */
    private function landedHeads(): array
    {
        return array_column($this->payloads(LedgerEventKind::HeadLanded), 'head');
    }

    private function assertOneCatchUpIsOwedFor(string $round): void
    {
        self::assertSame([[
            'round' => $round,
            'reviewer' => $this->reviewerIds()[0],
            'role' => 'role-1',
            'tier' => 'standard',
            'substitute' => 'openai',
            'model' => RoundFixture::SUBSTITUTE_MODEL,
        ]], $this->payloads(LedgerEventKind::CatchUpOwed));
    }

    private function rejection(): Verdict
    {
        return new Verdict(Decision::Changes, [$this->findingOf(Severity::P2)], [], []);
    }

    private function findingOf(Severity $severity): Finding
    {
        return new Finding('A', $severity, 'src/Thing.php', 3, null, 'Fix the guard.', FixableBy::Developer, false, 'The task asks for the guard.', null);
    }

    /**
     * @return array<string, bool|string>
     */
    private function dueCatchUp(string $round, string $role, string $reviewer): array
    {
        return [
            'round' => $round,
            'reviewer' => $reviewer,
            'role' => $role,
            'tier' => 'standard',
            'project' => MergeScenario::PROJECT,
            'change' => self::PULL,
            'reviewed_head' => $this->head,
            'main' => $this->main,
            'landed' => $this->head,
            'landed_at' => '2026-12-19T10:00:00+00:00',
            'sensitive' => false,
        ];
    }

    // In append order, so a test sees that nothing is due before its landing is recorded.
    /**
     * @return list<string>
     */
    private function catchUpHistory(): array
    {
        $kinds = $this->fixture->ledger()->readOfKinds(LedgerEventKind::CatchUpOwed, LedgerEventKind::HeadLanded, LedgerEventKind::CatchUpDue, LedgerEventKind::CatchUpEnded, LedgerEventKind::CatchUpRunRequested, LedgerEventKind::CatchUpTaskSettled);

        return array_values(array_map(static fn (RecordedEvent $recorded): string => $recorded->event->kind->value, iterator_to_array($kinds)));
    }

    // The rows a build of this install and the watcher leave behind, because the publication asks them whose pull request it is.
    private function recordTheOpenedPullRequest(): void
    {
        $rows = [
            [LedgerEventKind::ChangeOpened, ['project' => MergeScenario::PROJECT, 'branch' => self::BRANCH, 'head' => $this->head, 'change' => self::PULL, 'opening' => Opening::Created->value]],
            [LedgerEventKind::ChangeHandedToIntakt, ['project' => MergeScenario::PROJECT, 'change' => self::PULL, 'head' => $this->head]],
        ];

        foreach ($rows as [$kind, $payload]) {
            self::assertTrue($this->fixture->ledger()->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
        }
    }
}
