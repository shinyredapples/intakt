<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\BlockerMerges;
use Intakt\Core\Build\UseCase\ReworkPullRequest\BlockerMergeRequests;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRuns;
use Intakt\Core\Build\UseCase\ReworkPullRequest\TaskOfChange;
use Intakt\Core\Lanes\Contract\MarkedBlocker;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\LedgerMarkedBlockers;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\AdmitToReviewLane;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\FindUntouchedGateFailures;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\GateFailureOnMain;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\HoldForOpenBlocker;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MarkConfirmedBlocker;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MergeMainAfterBlocker;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\QueuePushedHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Maintainer\Contract\StalledBlocker;
use Intakt\Core\Maintainer\Contract\StalledBlockers;
use Intakt\Core\Maintainer\Infrastructure\LedgerStalledBlockers;
use Intakt\Core\Maintainer\UseCase\CheckBlockerStalls\BlockerStallReading;
use Intakt\Core\Maintainer\UseCase\CheckBlockerStalls\CheckBlockerStallsHandler;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\ReviewTarget;
use Intakt\Core\Review\Infrastructure\StoredHoldingFindings;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRound;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\UseCase\AdmitHeads\AdmitHeads;
use Intakt\Plugin\Forge\Contract\AdvisoryBlocker;
use Intakt\Plugin\Forge\Contract\AdvisoryBlockers;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\ComparedFilesList;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubBlockerMarks;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiGateEvidence;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiStartNudges;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForgeBranches;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubOpenBlockers;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubProjectBranches;
use Intakt\Plugin\GitHubForge\Infrastructure\RunBaseOfPullRequest;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Lanes\WithinTheSizeLimit;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Core\Watcher\RecordedPullRequests;
use Intakt\Tests\Plugin\GitHubForge\AppKey;
use Intakt\Tests\Plugin\GitHubForge\RecordedTrust;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// The lane's look as the SQLite test install wires it, with GitHub scripted in the shape of the advisory case (#4870 the issue, #4871 its fix, #4872 and #4873 other pull requests), so detection from main's own CI or from other heads that leave the audit's inputs untouched, and the marks it writes, are proven through the container.
#[CoversClass(MarkConfirmedBlocker::class)]
#[CoversClass(FindUntouchedGateFailures::class)]
#[CoversClass(GateFailureOnMain::class)]
#[UsesClass(GitHubForge::class)]
#[CoversClass(ComparedFilesList::class)]
#[UsesClass(RunBaseOfPullRequest::class)]
#[CoversClass(LookAtQueuedHead::class)]
#[CoversClass(HoldForOpenBlocker::class)]
#[CoversClass(MergeMainAfterBlocker::class)]
#[CoversClass(BlockerMergeRequests::class)]
#[CoversClass(AdmitHeads::class)]
#[UsesClass(QueuePushedHead::class)]
#[UsesClass(GitHubCiStartNudges::class)]
#[UsesClass(AdmitToReviewLane::class)]
#[UsesClass(GitHubOpenBlockers::class)]
#[CoversClass(TaskOfChange::class)]
#[UsesClass(GitHubCiGateEvidence::class)]
#[UsesClass(GitHubBlockerMarks::class)]
#[UsesClass(GitHubProjectBranches::class)]
#[UsesClass(GitHubForgeBranches::class)]
#[UsesClass(GitHubJobLogs::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[CoversClass(CheckBlockerStallsHandler::class)]
#[CoversClass(BlockerStallReading::class)]
#[UsesClass(LedgerStalledBlockers::class)]
#[UsesClass(LedgerMarkedBlockers::class)]
#[UsesClass(StoredHoldingFindings::class)]
final class BlockerMarkingOnSqliteTest extends KernelTestCase
{
    private const array SETTINGS = [
        'GITHUB_APP_ID' => '12345',
        'GITHUB_APP_INSTALLATION_ID' => '678',
        'GITHUB_APP_PERMISSIONS' => 'contents:write,issues:write,pull_requests:write,workflows:write',
        'GITHUB_APP_REPOSITORIES' => 'acme/widget,acme/gadget',
    ];

    private const string PRIVATE_KEY = 'GITHUB_APP_PRIVATE_KEY';
    private const string MAIN_HEAD = '4870aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string FIX_HEAD = '4871cccccccccccccccccccccccccccccccccccc';
    private const string BOARD_HEAD = '4872dddddddddddddddddddddddddddddddddddd';
    private const string GUIDE_HEAD = '4873eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const string OLDER_MAIN = '4869bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const array MAIN_BASE = ['ref' => 'main', 'sha' => self::MAIN_HEAD];
    private const string AMONG_OTHERS = 'fix-green-among-others.json';
    private const string PULL_4871 = 'https://github.com/acme/widget/pull/4871';
    private const string PULL_4872 = 'https://github.com/acme/widget/pull/4872';
    private const string PULL_4873 = 'https://github.com/acme/widget/pull/4873';
    private const string PULL_4874 = 'https://github.com/acme/widget/pull/4874';
    private const string CLI_HEAD = '4874ffffffffffffffffffffffffffffffffffff';
    private const string RED_OTHERS = 'others-red-on-the-audit.json';
    private const string PULL_4875 = 'https://github.com/acme/widget/pull/4875';
    private const string UNRELATED_HEAD = '4875aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ADVISORY_CASE = 'advisory-case.json';
    private const array HEADS_OF_THE_CASE = [self::PULL_4875 => self::UNRELATED_HEAD, self::PULL_4871 => self::FIX_HEAD, self::PULL_4872 => self::BOARD_HEAD, self::PULL_4873 => self::GUIDE_HEAD, self::PULL_4874 => self::CLI_HEAD];
    private const string LOGS = 'https://logs.example.test/job/';
    private const string FIXTURES = __DIR__.'/../../../../Plugin/GitHubForge/Fixtures/';
    // Named apart, because a fix's pass counts only when its gate step started in a later second than main's audit step (BEFORE_MAIN_FAILED to MAIN_FAILED) completed.
    private const string BEFORE_MAIN_FAILED = '2026-12-11T08:59:00Z';
    private const string MAIN_FAILED = '2026-12-11T09:09:00Z';
    private const string AFTER_MAIN_FAILED = '2026-12-11T09:09:01Z';
    private const string UNREADABLE_MAIN = 'GitHub answered without a list of "workflow_runs".';
    private const string REJECTED_WRITE = 'GitHub answered 403 to a write.';
    private const array WRITES = ['POST /repos/acme/widget/issues/4870/labels {"labels":["blocker"]}', 'POST /repos/acme/widget/issues/4871/labels {"labels":["blocker"]}'];
    // As GitHub names it on the merged blocker, because the merge of main must bring this commit.
    private const string MERGE_COMMIT = '4871999999999999999999999999999999999999';
    private const string MERGED_BOARD_HEAD = '4872111111111111111111111111111111111111';
    private const string MERGED_GUIDE_HEAD = '4873111111111111111111111111111111111111';

    /** @var array<string, string> */
    private array $answers = [];

    /** @var array<int, list<string>> */
    private array $labels = [];

    /** @var list<int> */
    private array $markedByHand = [];

    /** @var list<string> */
    private array $writes = [];

    /** @var list<string> */
    private array $reads = [];

    /** @var list<string> */
    private array $comparisons = [];

    private string $recording = 'fix-green.json';

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedEnv = [];

    private ?RecordedTrust $trust = null;

    // Refused by number, because an installation without issues:write fails the issue's write before the pull request's.
    private ?int $rejected = null;

    // Keyed by number with true for a pull request, because GitHub lists issues and pull requests together; null answers a listing that is no list.
    /** @var ?array<int, bool> */
    private ?array $openMarked = [];

    // Apart from the labels, because the lane reads the blocker itself only once no label is open.
    /** @var array{state: string, merged: bool, merge_commit_sha: string} */
    private array $blockerState = ['state' => 'closed', 'merged' => true, 'merge_commit_sha' => self::MERGE_COMMIT];

    // Each comment this App posted, as the request and its text, so a test can count the notices.
    /** @var list<string> */
    private array $posted = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $comments = [];

    /** @var list<string> */
    private array $watcherReads = [];

    // A copy of the recording the forge's CI reads, so a tick can change what CI reports without touching the committed file.
    private string $liveRecording = '';

    public function testAnAdvisoryFixWhoseAuditFailsOnMainsOwnHeadIsMarkedWithItsIssueAtItsFirstGreenLook(): void
    {
        $this->answers = [...$this->mainFailingTheAudit(), ...$this->fixPassingTheGates('success')];

        $looked = $this->look()->lookedAt($this->queuedFix());

        self::assertSame(HeadLook::Finished, $looked->look);
        self::assertSame(self::WRITES, $this->writes);
        self::assertSame([4870 => ['intakt', 'priority:high', 'blocker'], 4871 => ['intakt', 'blocker'], 4872 => ['intakt'], 4873 => ['intakt']], $this->labels);
        self::assertSame([true, true], [$looked->blocker, $this->queuedFix()->blocker]);
    }

    public function testAConfirmedBlockerKeepsItsIssueAndGreenTimeInTheLedger(): void
    {
        $this->answers = [...$this->mainFailingTheAudit(), ...$this->fixPassingTheGates('success')];

        $looked = $this->look()->lookedAt($this->queuedFix());

        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $marked = new LedgerMarkedBlockers($ledger, new NullLogger())->headsOfEachChange()[0]->marks;
        self::assertSame([[4870, self::PULL_4871, self::FIX_HEAD, $looked->firstGreenAt?->getTimestamp()]], array_map(static fn (MarkedBlocker $blocker): array => [$blocker->issue, $blocker->change, $blocker->head, $blocker->greenAt->getTimestamp()], $marked));
    }

    public function testALedgerThatRefusesTheMarkChangesNeitherTheLabelsNorTheReviewPriority(): void
    {
        $this->answers = [...$this->mainFailingTheAudit(), ...$this->fixPassingTheGates('success')];
        $look = $this->look();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->getConnection()->executeStatement("CREATE TEMP TRIGGER refuse_mark BEFORE INSERT ON ledger_event WHEN NEW.kind = 'blocker_marked' BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $looked = $look->lookedAt($this->queuedFix());

        self::assertSame(HeadLook::Finished, $looked->look);
        self::assertNotNull($looked->firstGreenAt);
        self::assertSame(self::WRITES, $this->writes);
        self::assertSame([true, true], [$looked->blocker, $this->queuedFix()->blocker]);
        self::assertLoggedError('error', 'Could not record a marked blocker, so its stall check does not see this head.');
        $admission = self::getContainer()->get(AdmitToReviewLane::class);
        self::assertInstanceOf(AdmitToReviewLane::class, $admission);
        self::assertSame([self::PULL_4871], array_map(static fn (AdmittedHead $admitted): string => $admitted->change()->value, $admission(3)));
    }

    public function testASecondGreenLookOfAMarkedHeadStillGoesFirstByTheRecordedMark(): void
    {
        $this->answers = [...$this->mainFailingTheAudit(), ...$this->fixPassingTheGates('success')];
        $look = $this->look();
        $look->lookedAt($this->queuedFix());

        self::assertTrue($look->lookedAt($this->queuedFix())->blocker);
    }

    public function testAnAuditFailingOnlyOnAPullRequestsHeadLeavesTheIssueAndThePullRequestUnmarked(): void
    {
        $this->answers = [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [
                $this->workflowRun(821, self::MAIN_HEAD, 'success'),
                [...$this->workflowRun(822, self::MAIN_HEAD, 'failure'), 'event' => 'pull_request', 'head_branch' => 'fix/other', 'pull_requests' => [['number' => 4872]]],
            ]),
            ...$this->fixChanging('composer.lock'),
            ...$this->fixPassingTheGates('success'),
        ];

        $looked = $this->look()->lookedAt($this->queuedFix());

        self::assertSame(HeadLook::Finished, $looked->look);
        self::assertSame(['runs@'.self::MAIN_HEAD], $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testAnotherGateFailingOnMainsOwnHeadMarksNoFix(): void
    {
        $this->answers = [
            ...$this->mainFailingTheAudit(),
            'log/9802' => "2026-12-11T08:59:00.0000000Z ##[group]Run set -eu\n"
                ."2026-12-11T08:59:00.0010000Z   \"\$CI_IMAGE\" sh /workspace/.github/ci/run-on-copy.sh bin/check \"\$@\"\n"
                ."2026-12-11T08:59:00.0020000Z ##[endgroup]\n"
                ."2026-12-11T09:00:00.0000000Z {\"result\":\"fail\",\"failed\":[\"tests\"]}\n"
                ."2026-12-11T09:09:00.0000000Z ##[error]Process completed with exit code 1.\n",
            ...$this->fixChanging('composer.lock'),
            ...$this->fixPassingTheGates('success'),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame(['runs@'.self::MAIN_HEAD, 'runs/802/jobs', 'jobs/9802/logs'], $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testASecondGreenLookOfTheSameHeadMarksNothingAgain(): void
    {
        $this->answers = [...$this->mainFailingTheAudit(), ...$this->fixPassingTheGates('success')];
        $look = $this->look();
        $look->lookedAt($this->queuedFix());

        $again = $look->lookedAt($this->queuedFix());

        self::assertNull($again->firstGreenAt);
        self::assertSame(self::WRITES, $this->writes);
    }

    public function testAFixWhoseOwnGateStepDidNotPassIsNotMarked(): void
    {
        $this->answers = [...$this->mainFailingTheAudit(), ...$this->fixPassingTheGates('skipped')];

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame(['runs@'.self::MAIN_HEAD, 'runs/802/jobs', 'jobs/9802/logs', 'runs@'.self::FIX_HEAD, 'runs/973/jobs'], $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testAFixWhoseAuditPassedBeforeMainFailedItIsNotMarked(): void
    {
        $this->answers = [...$this->mainFailingTheAudit(), ...$this->fixPassingTheGates('success', self::BEFORE_MAIN_FAILED)];

        $looked = $this->look()->lookedAt($this->queuedFix());

        self::assertSame(HeadLook::Finished, $looked->look);
        self::assertSame(['runs@'.self::MAIN_HEAD, 'runs/802/jobs', 'jobs/9802/logs', 'runs@'.self::FIX_HEAD, 'runs/973/jobs'], $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testAFixWhoseAuditPassStartedInTheSecondMainFailedIsNotMarked(): void
    {
        $this->answers = [...$this->mainFailingTheAudit(), ...$this->fixPassingTheGates('success', self::MAIN_FAILED)];

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame([], $this->writes);
    }

    public function testARejectedLabelWriteIsLoggedAndLeavesTheLookFinished(): void
    {
        $this->answers = [...$this->mainFailingTheAudit(), ...$this->fixPassingTheGates('success')];
        $this->rejected = 4870;

        $looked = $this->look()->lookedAt($this->queuedFix());

        self::assertSame(HeadLook::Finished, $looked->look);
        self::assertNotNull($looked->firstGreenAt);
        self::assertSame([self::WRITES[0]], $this->writes);
        self::assertSame([false, false], [$looked->blocker, $this->queuedFix()->blocker], 'A half-written mark gives no review priority.');
        self::assertLoggedError('warning', 'Could not decide or mark a blocker from main\'s own CI or other heads: '.self::REJECTED_WRITE);
    }

    public function testAFailedWriteOfTheRecordedMarkIsLoggedAndTheHeadGoesInOrdinaryOrder(): void
    {
        $this->answers = [...$this->mainFailingTheAudit(), ...$this->fixPassingTheGates('success')];
        $look = $this->look();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->getConnection()->executeStatement("CREATE TEMP TRIGGER refuse_blocker BEFORE UPDATE OF blocker ON review_lane_head BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $looked = $look->lookedAt($this->queuedFix());

        self::assertSame(HeadLook::Finished, $looked->look);
        self::assertNotNull($looked->firstGreenAt);
        self::assertSame(self::WRITES, $this->writes);
        self::assertSame([false, false], [$looked->blocker, $this->queuedFix()->blocker]);
        self::assertLoggedError('error', 'Could not record a confirmed blocker in the review lane, so it goes in ordinary order.');
    }

    public function testAPullRequestNoBuildOfThisInstallOpenedIsNotMarkedAndNothingIsRead(): void
    {
        $this->answers = [];

        $looked = $this->look(task: null)->lookedAt($this->queuedFix());

        self::assertSame(HeadLook::Finished, $looked->look);
        self::assertSame([], $this->reads);
        self::assertSame([], $this->writes);
    }

    // Filed by the maintainer's own write and on CI answers that mark a built fix, so only the missing build step can keep this one unmarked.
    public function testAPersonsFixWhoseTextClosesTheFiledAdvisoryBlockerIsNotMarked(): void
    {
        $this->answers = [...$this->mainFailingTheAudit(), ...$this->fixPassingTheGates('success')];
        $look = $this->look(task: null);
        $filed = self::getContainer()->get(AdvisoryBlockers::class)->fileOnce('widget', new AdvisoryBlocker('PKSA-aaaa', 'Update twig/twig', 'PKSA-aaaa'), null);
        new Filesystem()->dumpFile($this->liveRecording, str_replace('"title":', '"body":"Closes #'.$filed.'","title":', new Filesystem()->readFile($this->liveRecording)));

        $looked = $look->lookedAt($this->queuedFix());

        self::assertSame([4870, HeadLook::Finished], [$filed, $looked->look]);
        self::assertSame([[], []], [$this->reads, $this->writes]);
        self::assertSame([false, false], [$looked->blocker, $this->queuedFix()->blocker]);
    }

    public function testAnUnreadableMainLeavesTheLookFinishedAndNothingMarked(): void
    {
        $this->answers = ['runs/'.self::MAIN_HEAD => '{"total_count":1}'];

        $looked = $this->look()->lookedAt($this->queuedFix());

        self::assertSame(HeadLook::Finished, $looked->look);
        self::assertNotNull($looked->firstGreenAt);
        self::assertSame([], $this->writes);
        self::assertLoggedError('warning', 'Could not decide or mark a blocker from main\'s own CI or other heads: '.self::UNREADABLE_MAIN);
    }

    public function testAnAdvisoryFixIsMarkedWhenTheAuditFailsOnTwoOtherHeadsThatLeaveItsInputsUntouched(): void
    {
        $this->answers = [...$this->mainPassing(), ...$this->fixChanging('composer.lock'), ...$this->bothOthersFailingTheAuditUntouched(), ...$this->fixPassingTheGates('success')];

        $looked = $this->look()->lookedAt($this->queuedFix());

        self::assertSame(HeadLook::Finished, $looked->look);
        self::assertSame(['runs@'.self::MAIN_HEAD, 'runs@'.self::BOARD_HEAD, 'runs/872/jobs', 'jobs/9872/logs', 'runs@'.self::GUIDE_HEAD, 'runs/873/jobs', 'jobs/9873/logs', 'runs@'.self::FIX_HEAD, 'runs/973/jobs'], $this->reads);
        self::assertSame(self::WRITES, $this->writes);
        self::assertSame([4870 => ['intakt', 'priority:high', 'blocker'], 4871 => ['intakt', 'blocker'], 4872 => ['intakt'], 4873 => ['intakt']], $this->labels);
    }

    public function testAnAuditFailureOnAHeadThatChangesTheLockFileIsThatHeadsOwnAndMarksNothing(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->compared(self::MAIN_HEAD, self::BOARD_HEAD, $this->changed('composer.lock', 'src/Board.php')),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame(['runs@'.self::MAIN_HEAD, 'runs@'.self::GUIDE_HEAD, 'runs/873/jobs', 'jobs/9873/logs'], $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testAHeadThatRenamesTheLockFileAwayCountsAsChangingIt(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->compared(self::MAIN_HEAD, self::BOARD_HEAD, [['filename' => 'composer.lock.bak', 'previous_filename' => 'composer.lock', 'status' => 'renamed']]),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertNotContains('runs@'.self::BOARD_HEAD, $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testAHeadThatAddsAWorkflowOfItsOwnCountsAsChangingTheAuditsInputs(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->compared(self::MAIN_HEAD, self::BOARD_HEAD, $this->changed('.github/workflows/gates.yml')),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertNotContains('runs@'.self::BOARD_HEAD, $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testAComparisonCutOffAtThreeHundredFilesCannotShowAHeadUntouched(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->compared(self::MAIN_HEAD, self::BOARD_HEAD, $this->changed(...array_map(static fn (int $number): string => 'docs/F'.$number.'.md', range(1, 300)))),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertNotContains('runs@'.self::BOARD_HEAD, $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testAComparisonOfTwoHundredNinetyNineFilesCanShowAHeadUntouched(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->compared(self::MAIN_HEAD, self::BOARD_HEAD, $this->changed(...array_map(static fn (int $number): string => 'docs/F'.$number.'.md', range(1, 299)))),
            ...$this->fixPassingTheGates('success'),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame(self::WRITES, $this->writes);
    }

    public function testAHeadStandingOnAnOlderMainWhoseLockFileChangedSinceDoesNotCount(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->compared(self::BOARD_HEAD, self::MAIN_HEAD, $this->changed('composer.lock')),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertNotContains('runs@'.self::BOARD_HEAD, $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testTheAuditFailingOnOneUntouchedHeadAndAnotherGateOnTheSecondMarksNoFix(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            'log/9873' => (string) file_get_contents(self::FIXTURES.'gate_evidence/audit_failed.log') |> (static fn (string $log): string => str_replace('"failed":["audit"]', '"failed":["tests"]', $log)),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame(['runs@'.self::MAIN_HEAD, 'runs@'.self::BOARD_HEAD, 'runs/872/jobs', 'jobs/9872/logs', 'runs@'.self::GUIDE_HEAD, 'runs/873/jobs', 'jobs/9873/logs'], $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testAFixThatLeavesTheAuditsInputsAloneReadsNoOtherHead(): void
    {
        $this->answers = [...$this->mainPassing(), ...$this->fixChanging('src/Widget.php'), ...$this->bothOthersFailingTheAuditUntouched()];

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame(['runs@'.self::MAIN_HEAD], $this->reads);
        self::assertSame([self::MAIN_HEAD.'...'.self::FIX_HEAD], $this->comparisons);
        self::assertSame([], $this->writes);
    }

    public function testAFixWhosePassStartedInTheSecondTheOtherHeadsLastFailedIsNotMarked(): void
    {
        $this->answers = [...$this->mainPassing(), ...$this->fixChanging('composer.lock'), ...$this->bothOthersFailingTheAuditUntouched(), ...$this->fixPassingTheGates('success', self::MAIN_FAILED)];

        $this->look()->lookedAt($this->queuedFix());

        self::assertContains('runs@'.self::FIX_HEAD, $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testAuditFailuresOfRunsMergedIntoAnotherBranchMarkNothing(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->bothOtherRunsWith(base: ['ref' => 'maintenance', 'sha' => self::OLDER_MAIN]),
            ...$this->fixPassingTheGates('success'),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertNotContains(self::MAIN_HEAD.'...'.self::OLDER_MAIN, $this->comparisons);
        self::assertSame([], $this->writes);
    }

    public function testAuditFailuresOfRunsThatAlsoListAPullRequestIntoAnotherBranchMarkNothing(): void
    {
        $other = ['number' => 4880, 'base' => ['ref' => 'maintenance', 'sha' => self::OLDER_MAIN]];
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->otherRunAlsoListing(self::BOARD_HEAD, 4872, $other),
            ...$this->otherRunAlsoListing(self::GUIDE_HEAD, 4873, $other),
            ...$this->fixPassingTheGates('success'),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame([], $this->writes);
    }

    public function testTwoOpenPullRequestsFailingTheAuditOnOneSharedCommitMarkNothing(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->otherRunAlsoListing(self::BOARD_HEAD, 4872, ['number' => 4873, 'base' => self::MAIN_BASE]),
            ...$this->fixPassingTheGates('success'),
        ];
        $this->recording = 'fix-green-sharing-a-head.json';

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame(['runs@'.self::MAIN_HEAD, 'runs@'.self::BOARD_HEAD, 'runs/872/jobs', 'jobs/9872/logs', 'runs@'.self::BOARD_HEAD, 'runs/872/jobs', 'jobs/9872/logs'], $this->reads);
        self::assertSame([], $this->writes);
        self::assertSame([4870 => ['intakt', 'priority:high'], 4871 => ['intakt'], 4872 => ['intakt'], 4873 => ['intakt']], $this->labels);
    }

    public function testAuditFailuresOfRunsThatListNoBaseMarkNothing(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->bothOtherRunsWith(base: null),
            ...$this->fixPassingTheGates('success'),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame([], $this->writes);
    }

    public function testAuditFailuresFromAWorkflowOtherThanTheProjectsCiMarkNothingAndReadNoJobs(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->bothOtherRunsWith(['workflow_id' => 11, 'path' => '.github/workflows/experimental.yml']),
            ...$this->fixPassingTheGates('success'),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame(['runs@'.self::MAIN_HEAD, 'runs@'.self::BOARD_HEAD, 'runs@'.self::GUIDE_HEAD], $this->reads);
        self::assertSame([], $this->writes);
    }

    public function testAuditFailuresOfRunsMergedIntoAnOlderMainWhoseLockFileChangedSinceMarkNothing(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->bothOtherRunsWith(base: ['ref' => 'main', 'sha' => self::OLDER_MAIN]),
            ...$this->compared(self::MAIN_HEAD, self::OLDER_MAIN, []),
            ...$this->compared(self::OLDER_MAIN, self::MAIN_HEAD, $this->changed('composer.lock')),
            ...$this->fixPassingTheGates('success'),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame([], $this->writes);
    }

    public function testAuditFailuresOfRunsMergedIntoAnOlderMainThatHeldTheInputsMarkTheFix(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            ...$this->bothOtherRunsWith(base: ['ref' => 'main', 'sha' => self::OLDER_MAIN]),
            ...$this->compared(self::MAIN_HEAD, self::OLDER_MAIN, []),
            ...$this->compared(self::OLDER_MAIN, self::MAIN_HEAD, $this->changed('docs/guide.md')),
            ...$this->fixPassingTheGates('success'),
        ];

        $this->look()->lookedAt($this->queuedFix());

        $compared = array_count_values($this->comparisons);
        self::assertSame([1, 1], [$compared[self::MAIN_HEAD.'...'.self::OLDER_MAIN] ?? 0, $compared[self::OLDER_MAIN.'...'.self::MAIN_HEAD] ?? 0]);
        self::assertSame(self::WRITES, $this->writes);
    }

    public function testAComparisonListingItsFilesAsAnObjectShowsNoHeadUntouched(): void
    {
        $this->answers = [
            ...$this->mainPassing(),
            ...$this->fixChanging('composer.lock'),
            ...$this->bothOthersFailingTheAuditUntouched(),
            'compare/'.self::MAIN_HEAD.'...'.self::BOARD_HEAD => '{"status":"diverged","files":{}}',
            ...$this->fixPassingTheGates('success'),
        ];

        $this->look()->lookedAt($this->queuedFix());

        self::assertSame([], $this->writes);
        self::assertLoggedError('warning', 'Could not decide or mark a blocker from main\'s own CI or other heads: GitHub listed the compared files as something other than a list.');
    }

    public function testThreeUnrelatedHeadsFailingOnlyTheAuditStayQueuedWithoutReworkWhileTheMarkedFixIsOpen(): void
    {
        $this->answers = $this->threeHeadsFailingOnlyTheAudit();

        $admitted = $this->admission()(3);

        self::assertSame([], $admitted);
        self::assertSame([self::PULL_4872 => true, self::PULL_4873 => true, self::PULL_4874 => true], $this->stillQueued());
        self::assertSame([], $this->sentBack());
    }

    public function testAHeadFailingTheTestsBesideTheAuditIsSentBackWhileTheBlockerIsOpen(): void
    {
        $this->answers = [...$this->threeHeadsFailingOnlyTheAudit(), 'log/9873' => (string) file_get_contents(self::FIXTURES.'gate_evidence/audit_failed.log') |> (static fn (string $log): string => str_replace('"failed":["audit"]', '"failed":["audit","tests"]', $log))];

        self::assertSame([], $this->admission()(3), 'A red head takes no review slot.');

        self::assertSame([self::PULL_4872 => true, self::PULL_4873 => false, self::PULL_4874 => true], $this->stillQueued());
        self::assertSame([self::PULL_4873], $this->sentBack());
    }

    public function testAHeadWithASecondJobFailingOutsideTheGatesIsSentBackWhileTheBlockerIsOpen(): void
    {
        $outsideTheGates = [...$this->job(9875, 874, 'failure'), 'name' => 'image', 'steps' => [['name' => 'Build the image', 'number' => 3, 'status' => 'completed', 'conclusion' => 'failure'], [...$this->gateStep('skipped')]]];
        $this->answers = [...$this->threeHeadsFailingOnlyTheAudit(), 'jobs/874' => $this->listing('jobs', [$this->job(9874, 874, 'failure'), $outsideTheGates])];

        self::assertSame([], $this->admission()(3), 'A red head takes no review slot.');

        self::assertSame([self::PULL_4872 => true, self::PULL_4873 => true, self::PULL_4874 => false], $this->stillQueued());
        self::assertSame([self::PULL_4874], $this->sentBack());
    }

    public function testHeldHeadsThisInstallBuiltAreHandedToOneMergeOfMainAndAForeignHeadGetsOneNotice(): void
    {
        $this->answers = $this->threeHeadsFailingOnlyTheAudit();
        $admission = $this->admission();
        self::assertSame([], $admission(3), 'A red head takes no review slot.');
        self::assertSame([], $this->handOvers(), 'Nothing is handed on while the blocker is open.');

        $this->blockerMerged();
        self::assertSame([], $admission(4), 'A held head takes no review slot, however many are free.');

        self::assertSame([self::PULL_4872 => true, self::PULL_4873 => true, self::PULL_4874 => true], $this->stillQueued());
        self::assertSame([], $this->sentBack());
        self::assertSame([self::PULL_4872.' merge_main '.self::MERGE_COMMIT, self::PULL_4873.' merge_main '.self::MERGE_COMMIT, self::PULL_4874.' notice '.self::MERGE_COMMIT], $this->handOvers());
        self::assertSame([true, true, false], $this->outstanding(), 'Only a head this install built owes a merge of main.');
        self::assertCount(1, $this->posted);
        self::assertStringStartsWith('POST /repos/acme/widget/issues/4874/comments This pull request failed only the check that blocker #4871 fixes, and that fix merged into main as '.self::MERGE_COMMIT, $this->posted[0]);
        self::assertSame([], $this->writes, 'No pull request is closed, reopened or labelled.');
    }

    // Scripted ticks instead of a running watcher, so no timing can change their order.
    public function testRepeatedWatcherTicksHandNothingMoreOnAndNeverSendTheOldRedHeadsBack(): void
    {
        $admission = $this->allHandedOn();
        $handedOn = $this->handOvers();
        self::assertCount(3, $handedOn);

        foreach (['09:13', '09:30', '10:01'] as $at) {
            self::assertSame([], $this->tick($admission, $at), 'The old red result admits nothing.');
            self::assertSame(['red', 'red', 'red'], $this->watcherReads, 'The watcher still reads the old runs as they are.');
            // Unreadable after the first round, because a handed-on head must not go back when the listing of open blockers fails.
            $this->openMarked = null;
        }

        self::assertSame($handedOn, $this->handOvers(), 'No tick hands a head on a second time.');
        self::assertCount(1, $this->posted, 'No tick posts the notice again.');
        self::assertSame([], $this->sentBack(), 'No tick sends a head back for rework.');
        self::assertSame([self::PULL_4872 => true, self::PULL_4873 => true, self::PULL_4874 => true], $this->stillQueued());
    }

    // The new heads replace their entries and carry nothing of the hold over, so their own CI decides.
    public function testTheMergedHeadsAreJudgedByTheirOrdinaryCiWhileTheForeignHeadStaysHeld(): void
    {
        $admission = $this->allHandedOn();

        // Green runs of the merged heads in place of the old red ones, so nothing else differs.
        $merged = str_replace([self::BOARD_HEAD, self::GUIDE_HEAD], [self::MERGED_BOARD_HEAD, self::MERGED_GUIDE_HEAD], new Filesystem()->readFile($this->liveRecording));
        new Filesystem()->dumpFile($this->liveRecording, (string) preg_replace('/("head_sha":"487[23]1{36}","status":"completed","conclusion":")failure/', '$1success', $merged));
        // Main green and each merged head leaving the audit's inputs alone, because a green head this install built is asked whether it fixes a blocker.
        $this->answers = [...$this->answers, ...$this->mainPassing(), ...$this->compared(self::MAIN_HEAD, self::MERGED_BOARD_HEAD, $this->changed('src/Board.php')), ...$this->compared(self::MAIN_HEAD, self::MERGED_GUIDE_HEAD, $this->changed('docs/guide.md'))];
        $heads = self::getContainer()->get(ReviewLaneHeads::class);
        self::assertInstanceOf(ReviewLaneHeads::class, $heads);
        foreach ([self::PULL_4872 => self::MERGED_BOARD_HEAD, self::PULL_4873 => self::MERGED_GUIDE_HEAD] as $change => $head) {
            $heads->queue(new PushedHead('widget', new ChangeId($change), new CommitId($head)), new DateTimeImmutable('2026-12-11T10:00:00Z'));
            self::assertNull($heads->queued('widget', new ChangeId($change))?->heldBy, 'A replacing head starts with no hold.');
        }

        self::assertSame([self::PULL_4872, self::PULL_4873], $this->tick($admission, '10:30'), 'Green CI on the merged heads admits them.');
        self::assertSame([self::MERGED_BOARD_HEAD, self::MERGED_GUIDE_HEAD, self::CLI_HEAD], array_map(static fn (string $change): ?string => $heads->queued('widget', new ChangeId($change))?->head, [self::PULL_4872, self::PULL_4873, self::PULL_4874]), 'Admitted heads wait in the queue for their round.');
        self::assertSame([], $this->sentBack());
        self::assertCount(3, $this->handOvers());
    }

    // Only the accepted row and no lock, because a killed run leaves nothing else.
    public function testAMergeOfMainKilledAfterItWasAcceptedGoesToTheMaintainerOnceOnTheNextTicks(): void
    {
        $admission = $this->allHandedOn();
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $handOver = $ledger->newestOfKindAbout(LedgerEventKind::BlockerMergeHandedOver, ReworkRuns::subjectOfAddress(self::PULL_4872));
        self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::ReworkAccepted, json_encode(['release' => $handOver?->id->toRfc4122()], JSON_THROW_ON_ERROR), ReworkRuns::subjectOfAddress(self::PULL_4872)))->succeeded());

        $this->tick($admission, '09:13');
        $this->tick($admission, '09:14');

        $handedOver = array_map(static fn (RecordedEvent $row): array => [PayloadFields::of($row)->text('task'), PayloadFields::of($row)->text('cause')], [...$ledger->readOfKind(LedgerEventKind::TaskHandedOver)]);
        self::assertSame([['4872', 'blocker_merge']], $handedOver);
        self::assertCount(1, [...$ledger->readOfKind(LedgerEventKind::HandOverCompleted)]);
        self::assertSame([], $this->sentBack());
    }

    public function testHeldHeadsGoBackAsUsualOnceTheBlockerClosedWithoutMerging(): void
    {
        $this->answers = $this->threeHeadsFailingOnlyTheAudit();
        $admission = $this->admission();
        self::assertSame([], $admission(3), 'A red head takes no review slot.');

        $this->openMarked = [4870 => false];
        $this->blockerState = ['state' => 'closed', 'merged' => false, 'merge_commit_sha' => self::MERGE_COMMIT];
        self::assertSame([], $admission(4), 'A red head takes no review slot, however many are free.');

        self::assertSame([self::PULL_4872 => false, self::PULL_4873 => false, self::PULL_4874 => false], $this->stillQueued());
        self::assertSame([self::PULL_4872, self::PULL_4873, self::PULL_4874], $this->sentBack());
        self::assertSame([], $this->handOvers());
        self::assertSame([], $this->posted);
    }

    public function testAHeadWithASecondFailureIsSentBackWhenTheBlockerMergesAndIsNotHandedOn(): void
    {
        $this->answers = $this->threeHeadsFailingOnlyTheAudit();
        $admission = $this->admission();
        self::assertSame([], $admission(3), 'A red head takes no review slot.');

        $this->testsFailTooOn4873();
        $this->blockerMerged();
        self::assertSame([], $admission(4), 'A red head takes no review slot.');

        self::assertSame([self::PULL_4872 => true, self::PULL_4873 => false, self::PULL_4874 => true], $this->stillQueued());
        self::assertSame([self::PULL_4873], $this->sentBack());
        self::assertSame([self::PULL_4872.' merge_main '.self::MERGE_COMMIT, self::PULL_4874.' notice '.self::MERGE_COMMIT], $this->handOvers());
    }

    // Unread evidence of #4872 too, because a forge that does not answer must not undo a hand-over.
    public function testAHandedOnHeadThatFailsAnotherGateLaterGoesBackWhileTheOthersStayQueued(): void
    {
        $admission = $this->allHandedOn();

        $this->testsFailTooOn4873();
        $this->answers['jobs/872'] = '{}';
        $this->tick($admission, '09:13');

        self::assertSame([self::PULL_4872 => true, self::PULL_4873 => false, self::PULL_4874 => true], $this->stillQueued());
        self::assertSame([self::PULL_4873], $this->sentBack());
    }

    // Forced order, because the watcher reads the entry before another look holds it and the blocker merges.
    public function testALookAtAnEntryFetchedBeforeItsHoldWasRecordedHandsTheHeadOn(): void
    {
        $this->answers = $this->threeHeadsFailingOnlyTheAudit();
        $admission = $this->admission();
        $fetched = self::getContainer()->get(ReviewLaneHeads::class)->queued('widget', new ChangeId(self::PULL_4872));
        self::assertInstanceOf(ReviewLaneHead::class, $fetched);
        self::assertSame([], $admission(3));
        $this->blockerMerged();

        self::getContainer()->get(LookAtQueuedHead::class)->lookedAt($fetched);

        self::assertSame([[], [self::PULL_4872.' merge_main '.self::MERGE_COMMIT]], [$this->sentBack(), $this->handOvers()]);
    }

    public function testAHeadsOwnBlockerMarkHoldsNothingButItHoldsTheOthers(): void
    {
        $this->answers = $this->threeHeadsFailingOnlyTheAudit();
        $this->openMarked = [4870 => false, 4872 => true];

        self::assertSame([], $this->admission()(3), 'A red head takes no review slot.');

        self::assertSame([self::PULL_4872 => false, self::PULL_4873 => true, self::PULL_4874 => true], $this->stillQueued());
        self::assertSame([self::PULL_4872], $this->sentBack());
    }

    public function testAnUnreadableListOfOpenBlockersSendsTheRedHeadsBackAsUsual(): void
    {
        $this->answers = $this->threeHeadsFailingOnlyTheAudit();
        $this->openMarked = null;

        self::assertSame([], $this->admission()(3), 'A red head takes no review slot.');

        self::assertSame([self::PULL_4872, self::PULL_4873, self::PULL_4874], $this->sentBack());
        self::assertLoggedError('warning', 'Could not tell whether an open blocker holds a red head, so it goes back as usual: GitHub answered a listing of the open blocker marks that is not a list.');
    }

    public function testABlockerLabelAPersonAppliedHoldsNoRedHead(): void
    {
        $this->answers = $this->threeHeadsFailingOnlyTheAudit();
        $this->markedByHand = [4871];

        self::assertSame([], $this->admission()(3), 'A red head takes no review slot.');

        self::assertSame([self::PULL_4872, self::PULL_4873, self::PULL_4874], $this->sentBack());
    }

    public function testAnUnreadableEventHistoryOfTheBlockerSendsTheRedHeadsBackAsUsual(): void
    {
        $this->answers = $this->threeHeadsFailingOnlyTheAudit();
        $this->markedByHand = [-1];

        self::assertSame([], $this->admission()(3), 'A red head takes no review slot.');

        self::assertSame([self::PULL_4872, self::PULL_4873, self::PULL_4874], $this->sentBack());
        self::assertLoggedError('warning', 'Could not tell whether an open blocker holds a red head, so it goes back as usual: GitHub answered an event listing that is not a list.');
    }

    // The advisory case of 2026-12-11 from the audit failing on main to the owner action. The numbers are labels only, because the fixture data is shaped like the case and not taken from its records (#5475, decision 2).
    public function testTheAdvisoryBlockerGoesFirstHoldsTheRedHeadsAndReachesTheOwnerWithItsFindingAfter30Minutes(): void
    {
        $admission = $this->advisoryCase();
        $review = new RoundFixture(self::getContainer());
        $this->everyHeadOfTheCaseQueued();

        self::assertSame([self::PULL_4871], $this->takenIntoTheOneFreeSlot($admission), 'The blocker goes before the green head that waited longer.');
        self::assertSame(self::WRITES, $this->writes, 'The advisory issue and its fix are marked.');

        $this->publishedWithOneFinding($review);
        self::assertSame([self::PULL_4875], $this->tick($admission, '09:39'), 'Only the unrelated green head is admitted next.');
        self::assertSame([self::PULL_4872 => true, self::PULL_4873 => true, self::PULL_4874 => true], $this->stillQueued());
        self::assertSame([], $this->sentBack(), 'No red head goes back for rework.');
        self::assertSame([], array_filter($this->reads, static fn (string $call): bool => str_contains($call, 'rerun')), 'No red head gets its CI run again.');

        self::assertSame([], $this->ownerActionsAt('09:39:59'));
        self::assertSame([[self::PULL_4871, self::FIX_HEAD, 'P2: Lock the patched release of the advised package.', '09:10:00', '09:40:00']], $this->ownerActionsAt('09:40:00'));
    }

    protected function setUp(): void
    {
        $this->openMarked = [];
        $this->blockerState = ['state' => 'closed', 'merged' => true, 'merge_commit_sha' => self::MERGE_COMMIT];
        $this->posted = [];
        $this->comments = [];
        $this->watcherReads = [];
        $this->liveRecording = (string) tempnam(sys_get_temp_dir(), 'held-heads-');
        $this->markedByHand = [];
        $this->rejected = null;
        $this->recording = 'fix-green.json';
        $this->labels = [4870 => ['intakt', 'priority:high'], 4871 => ['intakt'], 4872 => ['intakt'], 4873 => ['intakt']];
        $this->writes = [];
        $this->reads = [];
        $this->comparisons = [];
        $this->savedServer = [];
        $this->savedEnv = [];
        foreach ([...self::SETTINGS, self::PRIVATE_KEY => AppKey::generate()->private] as $name => $value) {
            if (array_key_exists($name, $_SERVER)) {
                $this->savedServer[$name] = $_SERVER[$name];
            }
            if (array_key_exists($name, $_ENV)) {
                $this->savedEnv[$name] = $_ENV[$name];
            }
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach ([...array_keys(self::SETTINGS), self::PRIVATE_KEY] as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
        }
        $_SERVER = [...$_SERVER, ...$this->savedServer];
        $_ENV = [...$_ENV, ...$this->savedEnv];
        new Filesystem()->remove($this->liveRecording);
        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    private function mainFailingTheAudit(): array
    {
        return [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [[...$this->workflowRun(802, self::MAIN_HEAD, 'failure'), 'event' => 'schedule']]),
            'jobs/802' => $this->listing('jobs', [$this->job(9802, 802, 'failure')]),
            'log/9802' => (string) file_get_contents(self::FIXTURES.'gate_evidence/audit_failed.log'),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function fixPassingTheGates(string $gateStep, string $started = self::AFTER_MAIN_FAILED): array
    {
        return [
            'runs/'.self::FIX_HEAD => $this->listing('workflow_runs', [[...$this->workflowRun(973, self::FIX_HEAD, 'success'), 'event' => 'pull_request', 'head_branch' => 'fix/advisory', 'pull_requests' => [['number' => 4871]]]]),
            'jobs/973' => $this->listing('jobs', [[...$this->job(9973, 973, 'success'), 'steps' => [[...$this->gateStep('success'), 'conclusion' => $gateStep, 'started_at' => $started]]]]),
        ];
    }

    private function look(?string $task = '4870'): LookAtQueuedHead
    {
        $clock = $this->bootScripted();
        $this->openedByABuild($task);
        $this->queue($clock->now());
        $look = self::getContainer()->get(LookAtQueuedHead::class);
        self::assertInstanceOf(LookAtQueuedHead::class, $look);

        return $look;
    }

    private function bootScripted(): ClockInterface
    {
        self::bootKernel();
        $container = self::getContainer();
        // The fix's own CI recorded green, so the look reaches its first green; the evidence reads go to the scripted GitHub.
        $container->set(PushedHeadSizing::class, new WithinTheSizeLimit());
        new Filesystem()->copy(__DIR__.'/recorded/'.$this->recording, $this->liveRecording, true);
        $container->set(RecordedPullRequests::class, new RecordedPullRequests($this->liveRecording));
        EmptyDatabase::rowsIn($container);
        $clock = $container->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $this->trust = new RecordedTrust($clock);
        $github = new MockHttpClient($this->github(...), 'https://api.github.com');
        $container->set('http_client', $github);
        $container->set('github.client', $github);
        $container->set(WatchedRepositories::class, new WatchedRepositories(['widget' => ['github' => 'acme/widget']]));
        $calls = $container->get(GitHubCalls::class);
        $tokens = $container->get(CheckedInstallationTokens::class);
        self::assertInstanceOf(GitHubCalls::class, $calls);
        self::assertInstanceOf(CheckedInstallationTokens::class, $tokens);
        $container->set(GitHubJobLogs::class, new GitHubJobLogs($calls, $tokens, new MockHttpClient($this->download(...))));

        return $clock;
    }

    /**
     * @param array<mixed> $options
     */
    private function github(string $method, string $url, array $options): ResponseInterface
    {
        // Escaped here, because the HTTP client sends the brackets of `[bot]` as they are, which GitHub accepts and RFC 3986 does not.
        $address = new Uri(strtr($url, ['[' => '%5B', ']' => '%5D']));
        $path = $address->getPath();
        if (str_starts_with($path, '/repos/acme/widget/actions/')) {
            $this->reads[] = substr($path, strlen('/repos/acme/widget/actions/')).('/repos/acme/widget/actions/runs' === $path ? '@'.$this->headAsked((string) $address->getQuery()) : '');
        }

        return match (true) {
            str_starts_with($path, '/app/installations/') && !str_ends_with($path, '/access_tokens') => new MockResponse((string) file_get_contents(self::FIXTURES.'installation_issues_write.json')),
            '/repos/acme/widget' === $path => new MockResponse('{"default_branch":"main"}'),
            '/repos/acme/widget/branches' === $path => new MockResponse(json_encode([['name' => 'main', 'commit' => ['sha' => self::MAIN_HEAD], 'protected' => true]], JSON_THROW_ON_ERROR)),
            '/repos/acme/widget/actions/runs' === $path => $this->answered('runs/'.$this->headAsked((string) $address->getQuery())),
            1 === preg_match('#^/repos/acme/widget/compare/([0-9a-f]{40}\.\.\.[0-9a-f]{40})$#', $path, $range) => $this->comparedAt($range[1]),
            1 === preg_match('#^/repos/acme/widget/actions/runs/(\d+)/jobs$#', $path, $run) => $this->answered('jobs/'.$run[1]),
            // The recordings hold no check suite of another app, so every head's suites are only those of its workflow runs.
            1 === preg_match('#^/repos/acme/widget/commits/[0-9a-f]{40}/check-suites$#', $path) => new MockResponse('{"total_count":0,"check_suites":[]}'),
            1 === preg_match('#^/repos/acme/widget/actions/jobs/(\d+)/logs$#', $path, $job) => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => self::LOGS.$job[1]]]),
            // Before the open blockers' arm, because the filing's search and create share its path.
            'GET /repos/acme/widget/issues' === $method.' '.$path && str_contains((string) $address->getQuery(), 'creator=') => new MockResponse('[]'),
            'POST /repos/acme/widget/issues' === $method.' '.$path => $this->issueFiled($options),
            '/repos/acme/widget/issues' === $path => $this->openBlockers((string) $address->getQuery()),
            1 === preg_match('#^/repos/acme/widget/issues/(\d+)/events$#', $path, $marked) => $this->blockerEvents((int) $marked[1]),
            1 === preg_match('#^/repos/acme/widget/issues/(\d+)/comments$#', $path, $commented) => $this->commentsOf($method.' '.$path, (int) $commented[1], $this->bodyOf($options)),
            1 === preg_match('#^/repos/acme/widget/issues/(\d+)/labels$#', $path, $issue) => $this->labelsAdded($method.' '.$path, (int) $issue[1], $this->bodyOf($options)),
            // Only the blocker's read, because the conflict check's reads of the held heads go on to the recorded trust.
            'GET /repos/acme/widget/pulls/4871' === $method.' '.$path => new MockResponse(json_encode(['number' => 4871, ...$this->blockerState], JSON_THROW_ON_ERROR)),
            default => ($this->trust ?? throw new LogicException('No trust was scripted.'))->answer($url, $options),
        };
    }

    private function headAsked(string $query): string
    {
        parse_str($query, $parameters);

        return is_string($parameters['head_sha'] ?? null) ? $parameters['head_sha'] : '';
    }

    private function answered(string $key): MockResponse
    {
        return new MockResponse($this->answers[$key] ?? throw new LogicException('No scripted answer for '.$key));
    }

    private function comparedAt(string $range): MockResponse
    {
        $this->comparisons[] = $range;

        return $this->answered('compare/'.$range);
    }

    // Numbered 4870, because the CI answers are about that blocker.
    /**
     * @param array<mixed> $options
     */
    private function issueFiled(array $options): MockResponse
    {
        return new MockResponse(json_encode(['number' => 4870, 'state' => 'open', 'performed_via_github_app' => null, ...(array) json_decode($this->bodyOf($options), true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR), ['http_code' => 201]);
    }

    // Answered only to the query the read must send, so a listing without the label filter fails the test.
    private function openBlockers(string $query): MockResponse
    {
        parse_str($query, $asked);
        if (['state' => 'open', 'labels' => 'blocker', 'per_page' => '100'] !== $asked) {
            throw new LogicException('Open blockers asked as '.$query);
        }
        if (null === $this->openMarked) {
            return new MockResponse('{"message":"not a list"}');
        }

        $listed = array_map(
            static fn (int $number, bool $pullRequest): array => ['number' => $number, 'state' => 'open', 'labels' => [['name' => 'intakt'], ['name' => 'blocker']], ...($pullRequest ? ['pull_request' => ['url' => 'https://api.github.com/repos/acme/widget/pulls/'.$number]] : [])],
            array_keys($this->openMarked),
            $this->openMarked,
        );

        return new MockResponse(json_encode($listed, JSON_THROW_ON_ERROR));
    }

    // Intakt's own App applied every mark unless a test names a pull request a person marked by hand; -1 alone makes the history unreadable.
    private function blockerEvents(int $number): MockResponse
    {
        if ([-1] === $this->markedByHand) {
            return new MockResponse('{"message":"not a list"}');
        }
        $app = in_array($number, $this->markedByHand, true) ? null : ['id' => 12345, 'slug' => 'intakt'];

        return new MockResponse(json_encode([['event' => 'labeled', 'label' => ['name' => 'blocker'], 'performed_via_github_app' => $app]], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<mixed> $options
     */
    private function bodyOf(array $options): string
    {
        return is_string($options['body'] ?? null) ? $options['body'] : '';
    }

    // Stored and listed back, so a keyed notice that is already there is not posted again.
    private function commentsOf(string $request, int $number, string $body): MockResponse
    {
        if (str_starts_with($request, 'GET ')) {
            return new MockResponse(json_encode($this->comments[$number] ?? [], JSON_THROW_ON_ERROR));
        }

        $text = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $stored = ['user' => ['login' => 'intakt[bot]', 'type' => 'Bot'], 'body' => is_array($text) ? $text['body'] ?? '' : '', 'created_at' => '2026-12-11T09:12:00Z', 'updated_at' => '2026-12-11T09:12:00Z', 'performed_via_github_app' => ['id' => 12345, 'slug' => 'intakt']];
        $this->comments[$number][] = $stored;
        $this->posted[] = sprintf('%s %s', $request, is_string($stored['body']) ? $stored['body'] : '');

        return new MockResponse(json_encode($stored, JSON_THROW_ON_ERROR), ['http_code' => 201]);
    }

    private function labelsAdded(string $request, int $number, string $body): MockResponse
    {
        $this->writes[] = sprintf('%s %s', $request, $body);
        if ($number === $this->rejected) {
            return new MockResponse('{"message":"Resource not accessible by integration"}', ['http_code' => 403]);
        }
        $added = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $names = is_array($added) && is_array($added['labels'] ?? null) ? array_filter($added['labels'], is_string(...)) : [];
        // Listed as open from now on, because GitHub's listing follows the labels it accepted.
        if (null !== $this->openMarked && in_array('blocker', $names, true)) {
            $this->openMarked[$number] = 4870 !== $number;
        }
        $this->labels[$number] = array_values(array_unique([...($this->labels[$number] ?? throw new LogicException('No scripted issue #'.$number)), ...$names]));

        return new MockResponse(json_encode(array_map(static fn (string $name): array => ['name' => $name], $this->labels[$number]), JSON_THROW_ON_ERROR));
    }

    private function download(string $method, string $url): ResponseInterface
    {
        return $this->answered('log/'.substr($url, strlen(self::LOGS)));
    }

    // Shaped as BuildRun records the step that opened the pull request, because that row is the only trusted link from the pull request to its issue.
    private function openedByABuild(?string $task): void
    {
        if (null === $task) {
            return;
        }

        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $step = ['project' => 'widget', 'task' => $task, 'run' => 'run-1', 'step' => 'pull_request', 'outcome' => 'passed', 'change' => self::PULL_4871];
        self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, json_encode($step, JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function queue(DateTimeImmutable $now): void
    {
        $heads = self::getContainer()->get(ReviewLaneHeads::class);
        self::assertInstanceOf(ReviewLaneHeads::class, $heads);
        $heads->queue(new PushedHead('widget', new ChangeId(self::PULL_4871), new CommitId(self::FIX_HEAD)), $now);
    }

    // The queued entry as the lane holds it before its first look, read back so the look works on the stored row.
    private function queuedFix(): ReviewLaneHead
    {
        $heads = self::getContainer()->get(ReviewLaneHeads::class);
        self::assertInstanceOf(ReviewLaneHeads::class, $heads);

        return $heads->queued('widget', new ChangeId(self::PULL_4871)) ?? throw new LogicException('The fix was not queued.');
    }

    /**
     * @return array<string, mixed>
     */
    private function workflowRun(int $id, string $head, string $conclusion): array
    {
        return [
            'id' => $id,
            'workflow_id' => 10,
            'run_number' => $id - 800,
            'run_attempt' => 1,
            'event' => 'push',
            'head_branch' => 'main',
            'head_sha' => $head,
            'status' => 'completed',
            'conclusion' => $conclusion,
            'created_at' => '2026-12-11T09:00:00Z',
            'pull_requests' => [],
            'path' => '.github/workflows/ci.yml',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function job(int $id, int $run, string $conclusion): array
    {
        return ['id' => $id, 'run_id' => $run, 'run_attempt' => 1, 'name' => 'check', 'status' => 'completed', 'conclusion' => $conclusion, 'steps' => [$this->gateStep($conclusion)]];
    }

    /**
     * @return array<string, mixed>
     */
    private function gateStep(string $conclusion): array
    {
        return ['name' => 'Run the gates', 'number' => 12, 'status' => 'completed', 'conclusion' => $conclusion, 'started_at' => self::BEFORE_MAIN_FAILED, 'completed_at' => self::MAIN_FAILED];
    }

    /**
     * @param list<array<mixed>> $entries
     */
    private function listing(string $key, array $entries): string
    {
        return json_encode(['total_count' => count($entries), $key => $entries], JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, string>
     */
    private function fixChanging(string $path): array
    {
        return $this->compared(self::MAIN_HEAD, self::FIX_HEAD, $this->changed($path));
    }

    /**
     * @return list<array<string, string>>
     */
    private function changed(string ...$paths): array
    {
        return array_values(array_map(static fn (string $path): array => ['filename' => $path, 'status' => 'modified'], $paths));
    }

    /**
     * @param list<array<string, string>> $files
     *
     * @return array<string, string>
     */
    private function compared(string $base, string $head, array $files): array
    {
        return ['compare/'.$base.'...'.$head => json_encode(['status' => 'diverged', 'files' => $files], JSON_THROW_ON_ERROR)];
    }

    /**
     * @return array<string, string>
     */
    private function mainPassing(): array
    {
        return ['runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [[...$this->workflowRun(801, self::MAIN_HEAD, 'success'), 'event' => 'schedule']])];
    }

    // Lists #4872 and #4873 beside the fix, both changing only their own files on today's main and both failing the audit, so a test changes one of them by overriding its answer.
    /**
     * @return array<string, string>
     */
    private function bothOthersFailingTheAuditUntouched(): array
    {
        $this->recording = self::AMONG_OTHERS;
        $failed = (string) file_get_contents(self::FIXTURES.'gate_evidence/audit_failed.log');

        return [
            ...$this->compared(self::MAIN_HEAD, self::BOARD_HEAD, $this->changed('src/Board.php')),
            ...$this->compared(self::BOARD_HEAD, self::MAIN_HEAD, $this->changed('docs/guide.md')),
            ...$this->compared(self::MAIN_HEAD, self::GUIDE_HEAD, $this->changed('docs/guide/lanes.md')),
            ...$this->compared(self::GUIDE_HEAD, self::MAIN_HEAD, []),
            ...$this->otherFailing(self::BOARD_HEAD, 4872, $failed),
            ...$this->otherFailing(self::GUIDE_HEAD, 4873, $failed),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function otherFailing(string $head, int $number, string $log): array
    {
        $run = $number - 4000;

        return [
            'runs/'.$head => $this->listing('workflow_runs', [$this->otherRun($head, $number)]),
            'jobs/'.$run => $this->listing('jobs', [$this->job($run + 9000, $run, 'failure')]),
            'log/'.($run + 9000) => $log,
        ];
    }

    // Merged into main's pinned head by default, because GitHub lists the base a pull request's run tested against; a null base leaves it out, as an answer without one would.
    /**
     * @param ?array<string, string> $base
     *
     * @return array<string, mixed>
     */
    private function otherRun(string $head, int $number, ?array $base = self::MAIN_BASE): array
    {
        $entry = null === $base ? ['number' => $number] : ['number' => $number, 'base' => $base];

        return [...$this->workflowRun($number - 4000, $head, 'failure'), 'event' => 'pull_request', 'head_branch' => 'feat/'.$number, 'pull_requests' => [$entry]];
    }

    // GitHub lists every open pull request of the run's head branch on the run, so a second entry stands for another pull request from the same branch.
    /**
     * @param array<string, mixed> $alsoListed
     *
     * @return array<string, string>
     */
    private function otherRunAlsoListing(string $head, int $number, array $alsoListed): array
    {
        return ['runs/'.$head => $this->listing('workflow_runs', [[...$this->otherRun($head, $number), 'pull_requests' => [['number' => $number, 'base' => self::MAIN_BASE], $alsoListed]]])];
    }

    /**
     * @param array<string, mixed>   $override
     * @param ?array<string, string> $base
     *
     * @return array<string, string>
     */
    private function bothOtherRunsWith(array $override = [], ?array $base = self::MAIN_BASE): array
    {
        return [
            'runs/'.self::BOARD_HEAD => $this->listing('workflow_runs', [[...$this->otherRun(self::BOARD_HEAD, 4872, $base), ...$override]]),
            'runs/'.self::GUIDE_HEAD => $this->listing('workflow_runs', [[...$this->otherRun(self::GUIDE_HEAD, 4873, $base), ...$override]]),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function threeHeadsFailingOnlyTheAudit(): array
    {
        $this->recording = self::RED_OTHERS;
        $this->openMarked = [4870 => false, 4871 => true];
        $failed = (string) file_get_contents(self::FIXTURES.'gate_evidence/audit_failed.log');

        return [...$this->otherFailing(self::BOARD_HEAD, 4872, $failed), ...$this->otherFailing(self::GUIDE_HEAD, 4873, $failed), ...$this->otherFailing(self::CLI_HEAD, 4874, $failed)];
    }

    // The fix #4871 is not queued, because its round took its entry, so only the forge's mark can tell that the blocker is open. Pinned, so the ticks of a test read the queue at the times they name.
    private function admission(): AdmitToReviewLane
    {
        $clock = $this->bootScripted();
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt('2026-12-11T09:10:00Z');
        $heads = self::getContainer()->get(ReviewLaneHeads::class);
        self::assertInstanceOf(ReviewLaneHeads::class, $heads);
        foreach ([self::PULL_4872 => self::BOARD_HEAD, self::PULL_4873 => self::GUIDE_HEAD, self::PULL_4874 => self::CLI_HEAD] as $change => $head) {
            $heads->queue(new PushedHead('widget', new ChangeId($change), new CommitId($head)), $clock->now());
        }
        $this->builtHere();
        $admission = self::getContainer()->get(AdmitToReviewLane::class);
        self::assertInstanceOf(AdmitToReviewLane::class, $admission);

        return $admission;
    }

    private function testsFailTooOn4873(): void
    {
        $this->answers['log/9873'] = (string) file_get_contents(self::FIXTURES.'gate_evidence/audit_failed.log') |> (static fn (string $log): string => str_replace('"failed":["audit"]', '"failed":["audit","tests"]', $log));
    }

    // Every recorded hand-over, so a second one of the same head shows.
    /**
     * @return list<string>
     */
    private function handOvers(): array
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $handOvers = [];
        foreach ([self::PULL_4872, self::PULL_4873, self::PULL_4874] as $change) {
            foreach ($ledger->readOfKindAbout(LedgerEventKind::BlockerMergeHandedOver, ReworkRuns::subjectOfAddress($change)) as $recorded) {
                $fields = PayloadFields::of($recorded);
                $handOvers[] = sprintf('%s %s %s', $change, $fields->text('route') ?? '', $fields->text('merge_commit') ?? '');
            }
        }

        return $handOvers;
    }

    private function allHandedOn(): AdmitToReviewLane
    {
        $this->answers = $this->threeHeadsFailingOnlyTheAudit();
        $admission = $this->admission();
        self::assertSame([], $this->tick($admission, '09:11'));
        $this->blockerMerged();
        self::assertSame([], $this->tick($admission, '09:12'));

        return $admission;
    }

    // Both at once, because a merged pull request leaves the open listing the hold reads.
    private function blockerMerged(): void
    {
        $this->openMarked = [4870 => false];
        $this->blockerState = ['state' => 'closed', 'merged' => true, 'merge_commit_sha' => self::MERGE_COMMIT];
    }

    // As the rework reads it, so the test sees which merges of main a build still owes.
    /**
     * @return list<bool>
     */
    private function outstanding(): array
    {
        $merges = self::getContainer()->get(BlockerMerges::class);
        self::assertInstanceOf(BlockerMergeRequests::class, $merges);

        return array_map(
            static fn (string $change, string $head): bool => $merges->isOutstanding('widget', new OpenChange(new ChangeId($change), new CommitId($head), new DateTimeImmutable('2026-12-11T09:00:00Z'))),
            [self::PULL_4872, self::PULL_4873, self::PULL_4874],
            [self::BOARD_HEAD, self::GUIDE_HEAD, self::CLI_HEAD],
        );
    }

    // Not #4874, because someone else's head takes the notice route.
    private function builtHere(): void
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        foreach ([4872 => [self::PULL_4872, self::BOARD_HEAD], 4873 => [self::PULL_4873, self::GUIDE_HEAD]] as $task => [$change, $head]) {
            $step = ['project' => 'widget', 'task' => (string) $task, 'run' => 'run-'.$task, 'step' => 'pull_request', 'outcome' => 'passed', 'change' => $change];
            self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, json_encode($step, JSON_THROW_ON_ERROR)))->succeeded());
            $pushed = ['project' => 'widget', 'branch' => 'feat/'.$task, 'head' => $head];
            self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::ChangeOpened, json_encode([...$pushed, 'change' => $change, 'opening' => 'created'], JSON_THROW_ON_ERROR)))->succeeded());
            self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::BranchPushed, json_encode($pushed, JSON_THROW_ON_ERROR)))->succeeded());
        }
    }

    // The watcher's own reading of each head first, because its tick decides heads before the lane admits.
    /**
     * @return list<string>
     */
    private function tick(AdmitToReviewLane $admission, string $at): array
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt('2026-12-11T'.$at.':00Z');
        $watcher = self::getContainer()->get(AdmitHeads::class);
        self::assertInstanceOf(AdmitHeads::class, $watcher);
        $this->watcherReads = array_map(
            static fn (string $change, string $head): string => $watcher('widget', new OpenChange(new ChangeId($change), new CommitId($head), new DateTimeImmutable('2026-12-11T09:00:00Z')))->admission->value,
            [self::PULL_4872, self::PULL_4873, self::PULL_4874],
            [self::BOARD_HEAD, self::GUIDE_HEAD, self::CLI_HEAD],
        );

        return array_map(static fn (AdmittedHead $admitted): string => $admitted->head->change, $admission(3));
    }

    /**
     * @return array<string, bool>
     */
    private function stillQueued(): array
    {
        $heads = self::getContainer()->get(ReviewLaneHeads::class);
        self::assertInstanceOf(ReviewLaneHeads::class, $heads);

        return array_map(static fn (string $change): bool => $heads->queued('widget', new ChangeId($change)) instanceof ReviewLaneHead, [self::PULL_4872 => self::PULL_4872, self::PULL_4873 => self::PULL_4873, self::PULL_4874 => self::PULL_4874]);
    }

    /**
     * @return list<string>
     */
    private function sentBack(): array
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $changes = [];
        foreach ($ledger->readOfKindAbout(LedgerEventKind::RedCiSentBack, 'widget') as $recorded) {
            $payload = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
            $changes[] = is_array($payload) && is_string($payload['change'] ?? null) ? $payload['change'] : throw new LogicException('A send-back without its change.');
        }
        sort($changes);

        return $changes;
    }

    // No blocker is open at the start, because the replay's own label writes must be what holds the red heads.
    private function advisoryCase(): AdmitToReviewLane
    {
        $this->answers = [...$this->mainFailingTheAudit(), ...$this->fixPassingTheGates('success'), ...$this->threeHeadsFailingOnlyTheAudit()];
        $this->recording = self::ADVISORY_CASE;
        $this->openMarked = [];
        $clock = $this->bootScripted();
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt('2026-12-11T09:10:00Z');

        return self::getContainer()->get(AdmitToReviewLane::class);
    }

    // The unrelated green head first, because only a head that waited longer can show that the blocker goes before it; the fix before the red heads, because a red head looked at before any mark goes back as ordinary red CI.
    private function everyHeadOfTheCaseQueued(): void
    {
        $this->openedByABuild('4870');
        $this->builtHere();
        $heads = self::getContainer()->get(ReviewLaneHeads::class);
        $queued = new DateTimeImmutable('2026-12-11T09:00:00Z');
        foreach (self::HEADS_OF_THE_CASE as $change => $head) {
            $heads->queue(new PushedHead('widget', new ChangeId($change), new CommitId($head)), $queued);
            $queued = $queued->modify('+1 minute');
        }
    }

    // Taken out of the queue as a round start does, so the later turns see the fix under review and only its label on the forge.
    /**
     * @return list<string>
     */
    private function takenIntoTheOneFreeSlot(AdmitToReviewLane $admission): array
    {
        $changes = array_map(static fn (string $change): ChangeId => new ChangeId($change), array_keys(self::HEADS_OF_THE_CASE));
        $admitted = $admission->admit('widget', $changes, 1);
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        foreach ($admitted as $head) {
            self::assertTrue($connection->transactional(static fn (): bool => $admission->takeAdmitted($head)));
        }

        return array_map(static fn (AdmittedHead $head): string => $head->change()->value, $admitted);
    }

    // Five minutes after the green look and with the watcher's row of the open head, because the stall check counts from the green moment and asks only about a listed head.
    private function publishedWithOneFinding(RoundFixture $review): void
    {
        $review->clock->modify('2026-12-11 09:15:00');
        $review->entities->persist(new SeenChange('widget', self::PULL_4871, new OpenChange(new ChangeId(self::PULL_4871), new CommitId(self::FIX_HEAD), $review->clock->now())));
        $review->entities->flush();
        // With a requirement, because a finding without one can be lowered to a suggestion.
        $finding = new Finding('A', Severity::P2, 'composer.lock', 3, null, 'Lock the patched release of the advised package.', FixableBy::Developer, false, 'Main passes the audit.', null);
        $vendor = new VerdictPerRole([], null, new Verdict(Decision::Changes, [$finding], [], []));
        $sample = $review->commandFor(self::PULL_4871, 2);
        $target = new ReviewTarget(new ReviewSubject('widget', __DIR__, RoundFixture::TASK, RoundFixture::DIFF), $review->identityFor(RoundFixture::TASK, self::FIX_HEAD));

        $round = $review->startHandlerOn($review->bus)(new RunReviewRound($target, $sample->panel, $sample->round));
        foreach ($review->bus->messages as $message) {
            $review->deliver($message, $vendor);
        }
        foreach ($review->judgings() as $judging) {
            $review->judge($vendor)($judging);
        }
        $review->transactions()->recordPublication($review->round($round), HeadStatus::Failure, OwnerFindings::None);
    }

    // The install's own check and its own list of owner actions, so their wiring is replayed too.
    /**
     * @return list<array{string, string, ?string, string, string}>
     */
    private function ownerActionsAt(string $time): array
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt('2026-12-11T'.$time.'Z');
        self::getContainer()->get(CheckBlockerStallsHandler::class)();

        return array_map(
            static fn (StalledBlocker $stalled): array => [$stalled->change, $stalled->head, $stalled->hold->finding, $stalled->greenAt->format('H:i:s'), $stalled->since->format('H:i:s')],
            self::getContainer()->get(StalledBlockers::class)->standingOldestFirst(),
        );
    }
}
