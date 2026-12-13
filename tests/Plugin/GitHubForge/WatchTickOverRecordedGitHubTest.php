<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\DoctrineInstallWideFailures;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Infrastructure\BoardWatcherUpdates;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LiveBoardHeadline;
use Intakt\Core\Git\Contract\BranchPushRequest;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\Git\UseCase\PushBranch\PushRecords;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\Job\Contract\JobImages;
use Intakt\Core\Lanes\Contract\ClosedChangeCleanup;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\BootHarnessAtMain;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\ChangeReviews;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\ReviewTerms;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdictHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\MirrorOpenedRoundStatusHandler;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHeadsMoved;
use Intakt\Core\Watcher\Domain\AdmissionDecision;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\UseCase\AdmitHeads\AdmitHeads;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootGate;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootResults;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ChangedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ChangesHandedToIntakt;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\FailedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadBackOff;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadDecisions;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadLocks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadsWithoutRound;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\LookAtHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\MainCanaryClaims;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ProbeCanaries;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\RoundStarts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SettleHead;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SettleHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StaleVerdicts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StatusMirrors;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProjects;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequestsHandler;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeLabels;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenedChange;
use Intakt\Plugin\Forge\Contract\Opening;
use Intakt\Plugin\Forge\Contract\ProposedChange;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Domain\PushApproval;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubAuthorTrust;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubChangeLabels;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubChangeReads;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueComments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubLabelWrites;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubOwnerApprovals;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubStatusLabels;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubStatusReads;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubWatchReads;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\OutvotedLabels;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestReads;
use Intakt\Plugin\GitHubForge\Infrastructure\TrustAnswers;
use Intakt\Plugin\GitHubForge\Infrastructure\TrustedPullRequestLabels;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\LocalChangeReview;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\StartReviewAtHeadHandler;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Budget\GuardOverTheNetwork;
use Intakt\Tests\Core\Dashboard\Infrastructure\PublishedLiveEvents;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\PassingCanaryBus;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordingCommandBus;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\ReviewLaneOverRecordedCi;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\StandingQueryBus;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\FlippableOutageStatus;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\ScriptedConnectivity;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Twig\Environment;

// One tick over recorded GitHub answers for two pull requests, because the ledger of a real tick is the evidence: #7 with CI still running, #8 with CI finished and green.
#[CoversNothing]
#[Group('persistence')]
final class WatchTickOverRecordedGitHubTest extends KernelTestCase
{
    private const string GREEN = '2222222222222222222222222222222222222222';

    private const string GREEN_PULL = 'https://github.com/acme/widgets/pull/8';

    private const string OWNER = 'acme-owner';

    private EntityManagerInterface $entities;

    private string $firstHeadRuns = 'runs_in_progress.json';

    private string $listing = 'pulls_open.json';

    private ?ChangeLabels $steering = null;

    private ?ChangeAuthorship $authorship = null;

    private RecordedStatusOfPullRequest $status;

    private ReviewStatus $roundStatus = ReviewStatus::InReview;

    private ?LatestRoundStatus $latest = null;

    private bool $appAuthored = false;

    private string $repository = 'repo';

    private StandingQueryBus $queries;

    private EventDispatcher $events;

    // Evidence E1 of #3878 over a recorded tick, because a build has no forge access, so this stands in for the live pull request the owner checks after merge.
    public function testAPullRequestsTrustedSteeringLabelsReachTheQueuedRoundWithTheValueAppliedLast(): void
    {
        $pull = new RecordedPullRequestLabels('/repos/acme/widgets/issues/8', RecordedTrust::OWN_IDENTITY);
        $pull->applied('review:full', RecordedTrust::WRITER);
        $pull->applied('model:light', RecordedTrust::WRITER);
        $pull->applied('model:strong', RecordedTrust::WRITER);
        $pull->applied('model:standard', RecordedTrust::TRIAGE);
        $this->steering = $this->changeLabelsOver($pull);
        $commands = new RecordingCommandBus();

        $this->handler($commands)(new WatchPullRequests('alpha'));

        $stored = $this->entities->getRepository(StartedRound::class)->findOneBy(['change' => self::GREEN_PULL]);
        self::assertInstanceOf(StartedRound::class, $stored);
        self::assertSame(
            [['review:full', 'model:strong'], ['review:full', 'model:strong'], ['review:full', 'model:strong', 'model:standard'], ['Two values of one label family were set on this change. Only the one applied last counts, so Intakt removed: `model:light`. If you applied one of them again just now, apply it once more: the value applied last counts.']],
            [[...$commands->started[0]->start->labels], [...$stored->labels()], $pull->labels, $pull->comments],
        );
    }

    // Evidence E1 of #3944 over the real status adapter, because a build has no forge access and the owner checks the live pull request after merge.
    public function testThePullRequestWhoseRoundATickQueuesCarriesTheInReviewLabelBesideItsOtherLabelsAfterThatTick(): void
    {
        $this->status->applied('review:full', RecordedTrust::WRITER);
        $before = $this->status->labels;

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        self::assertSame([['review:full'], ['review:full', 'status:in-review'], []], [$before, $this->status->labels, $this->status->comments]);
    }

    public function testAPersonsStatusLabelOnAnUnchangedPullRequestWhoseReconcileFailedIsRestoredOnTheNextPassWithOneComment(): void
    {
        $this->status->applied('status:waiting-on-you', RecordedTrust::WRITER);
        $this->status->eventReadsToFail = 1;
        $commands = new RecordingCommandBus();
        try {
            $this->handler($commands)(new WatchPullRequests('alpha'));
            self::fail('The failed events read was swallowed.');
        } catch (ForgeReadFailed) {
            $afterTheFailure = [$this->status->labels, $this->status->comments];
        }

        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame([[['status:waiting-on-you'], []], ['status:in-review'], 1, 1], [$afterTheFailure, $this->status->labels, count($this->status->comments), count($commands->started)]);
    }

    public function testAStoredRoundThatMovesOnReplacesTheInReviewLabelOnTheNextPassOverAnUnchangedListingWithoutAComment(): void
    {
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $inReview = $this->status->labels;
        $this->roundStatus = ReviewStatus::WaitingOnYou;

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame([['status:in-review'], ['status:waiting-on-you'], [], 1], [$inReview, $this->status->labels, $this->status->comments, count($commands->started)]);
    }

    // Over the real stored round state, because only the recorded publication may move the label on.
    public function testAJudgedRoundWhosePublicationHasNotRunKeepsTheInReviewLabelUntilTheNextPassAfterItsPublication(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->latest = $fixture->latestStatus();
        $roundId = $this->judgedRound($fixture);
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $judged = $this->status->labels;
        $rounds = $fixture->transactions();
        // Pending, the owner ask on an approved protected head, because only a publication that waits on the owner moves the label.
        $rounds->recordPublication($rounds->stored($roundId), HeadStatus::Pending, OwnerFindings::None);

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame([['status:in-review'], ['status:waiting-on-you'], [], 1], [$judged, $this->status->labels, $this->status->comments, count($commands->started)]);
    }

    // Evidence E1 of #3945: the queued RoundOpened and the real publication handler over a scripted GitHub reconcile the label themselves, with no watcher pass at all, so the owner's live check after merge has a recorded counterpart; a published approval waits for CI or the merge, so it stays in review (#4932).
    public function testAPullRequestsLabelsBeforeARoundAfterQueueingAndAfterThePublicationHandlerPublishedTheStoredRoundFollowTheRound(): void
    {
        $this->status->applied('review:full', RecordedTrust::WRITER);
        $fixture = new RoundFixture(self::getContainer());
        $before = $this->status->labels;
        $roundId = $fixture->startFor(self::GREEN_PULL, $fixture->bus, 2);
        $opened = new MirrorOpenedRoundStatusHandler($fixture->transactions(), $this->recordedMirror($fixture));
        foreach ($fixture->bus->announced as $announced) {
            $opened($announced);
        }
        $queued = $this->status->labels;
        $this->judge($fixture);

        $this->publicationHandler($fixture)(new PublishVerdict($roundId));

        self::assertSame([['review:full'], ['review:full', 'status:in-review'], ['review:full', 'status:in-review'], []], [$before, $queued, $this->status->labels, $this->status->comments]);
    }

    // Evidence E1 of #4920 over the real publication, a scripted GitHub and the SQLite board, because a build has no forge access and the label and the card must be shown to agree.
    public function testAnOpenOwnerFindingOnTheListedHeadPutsThePullRequestInWaitingOnYouOnTheLabelAndTheBoard(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->latest = $fixture->latestStatus();
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->publishedOwnerFinding($fixture, self::GREEN);

        $this->handler($commands)(new WatchPullRequests('alpha'));

        $cards = $this->pages()->cardBoard();
        self::assertSame([['status:waiting-on-you'], 1, 0, 1], [$this->status->labels, $cards->countOf(BoardColumn::WaitingOnYou), $cards->countOf(BoardColumn::InReview), $this->status->commentReads]);
        self::assertStringNotContainsString('owner_approved_head', $this->recordedEvents());
    }

    // Evidence E1 of #4920 with the approval exposed only after the open finding was reconciled, because decision 5 needs the status to move on over an unchanged listing, without a new head or round.
    public function testTheOwnersApprovalOfTheListedHeadMovesTheLabelAndTheCardOnAtTheNextPassWithoutANewRound(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->latest = $fixture->latestStatus();
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $roundId = $this->publishedOwnerFinding($fixture, self::GREEN);
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $waiting = [$this->status->labels, $this->pages()->cardBoard()->countOf(BoardColumn::WaitingOnYou)];
        $this->status->commented(self::OWNER, 'approve '.self::GREEN);

        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->handler($commands)(new WatchPullRequests('alpha'));

        $cards = $this->pages()->cardBoard();
        $latest = $fixture->transactions()->latestPublicationOf('alpha', self::GREEN_PULL);
        self::assertSame([[['status:waiting-on-you'], 1], ['status:in-review'], 0, 1], [$waiting, $this->status->labels, $cards->countOf(BoardColumn::WaitingOnYou), $cards->countOf(BoardColumn::InReview)]);
        self::assertNotNull($latest);
        self::assertSame([2, 1, $roundId, self::GREEN], [$this->status->commentReads, count($commands->started), $latest['id']->toRfc4122(), $latest['head']]);
        self::assertSame(1, preg_match_all('/ owner_approved_head \{[^}]*pull\\\\\/8[^}]*"head":"'.self::GREEN.'"/', $this->recordedEvents()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function approvalsThatDoNotSettle(): iterable
    {
        yield 'another account' => ['someone-else', 'approve '.self::GREEN];
        yield 'a short commit id' => [self::OWNER, 'approve 2222222'];
        yield 'another head' => [self::OWNER, 'approve '.str_repeat('3', 40)];
        yield 'other words around it' => [self::OWNER, 'I approve '.self::GREEN];
    }

    #[DataProvider('approvalsThatDoNotSettle')]
    public function testAnApprovalThatIsNotTheOwnersOwnForTheListedHeadLeavesTheOwnerFindingWaitingOnYou(string $author, string $body): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->latest = $fixture->latestStatus();
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->publishedOwnerFinding($fixture, self::GREEN);
        $this->status->commented($author, $body);

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame([['status:waiting-on-you'], 1], [$this->status->labels, $this->pages()->cardBoard()->countOf(BoardColumn::WaitingOnYou)]);
        self::assertStringNotContainsString('owner_approved_head', $this->recordedEvents());
    }

    // Given before the round's verdict comment, so the owner approved a head without having seen the findings this round asks about.
    public function testAnApprovalTheOwnerGaveBeforeTheRoundsVerdictLeavesTheOwnerFindingWaitingOnYou(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->latest = $fixture->latestStatus();
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->status->commented(self::OWNER, 'approve '.self::GREEN);
        $this->publishedOwnerFinding($fixture, self::GREEN);

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame([['status:waiting-on-you'], 1], [$this->status->labels, $this->pages()->cardBoard()->countOf(BoardColumn::WaitingOnYou)]);
        self::assertStringNotContainsString('owner_approved_head', $this->recordedEvents());
    }

    public function testAFailedReadOfTheOwnersApprovalLeavesTheOwnerFindingWaitingOnYouUntilTheNextPassReadsIt(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->latest = $fixture->latestStatus();
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->publishedOwnerFinding($fixture, self::GREEN);
        $this->status->commented(self::OWNER, 'approve '.self::GREEN);
        $this->status->commentReadsToFail = 1;
        try {
            $this->handler($commands)(new WatchPullRequests('alpha'));
            self::fail('The failed read of the comments was swallowed.');
        } catch (ForgeReadFailed) {
            $afterTheFailure = $this->status->labels;
        }

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame([['status:waiting-on-you'], ['status:in-review']], [$afterTheFailure, $this->status->labels]);
    }

    // The round reviewed a head the pull request has since moved past, so its owner finding asks nothing of the head that is there now.
    public function testAnOwnerFindingOfAHeadThePullRequestMovedPastLeavesTheListedHeadOutOfWaitingOnYou(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->latest = $fixture->latestStatus();
        $commands = new RecordingCommandBus();
        $this->publishedOwnerFinding($fixture, str_repeat('a', 40));

        $this->handler($commands)(new WatchPullRequests('alpha'));

        $cards = $this->pages()->cardBoard();
        self::assertSame([['status:in-review'], 0, 1, 0], [$this->status->labels, $cards->countOf(BoardColumn::WaitingOnYou), $cards->countOf(BoardColumn::InReview), $this->status->commentReads]);
    }

    // Evidence E1 of #4920 for decision 4: only the listing's event reaches the board here, no watcher line, so the push after the tick comes from the listing that moved #8 to its green replacement head alone.
    public function testAListingOfAGreenReplacementHeadMovesTheOpenBoardOutOfWaitingOnYouWithTheLabel(): void
    {
        $owned = str_repeat('a', 40);
        $fixture = new RoundFixture(self::getContainer());
        $this->latest = $fixture->latestStatus();
        $commands = new RecordingCommandBus();
        $this->listing = 'pulls_open_8_at_owner_head.json';
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->publishedOwnerFinding($fixture, $owned);
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $waiting = [$this->status->labels, $this->pages()->cardBoard()->countOf(BoardColumn::WaitingOnYou)];
        $live = new PublishedLiveEvents();
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);
        $updates = new BoardWatcherUpdates(new LiveBoardHeadline($this->pages(), $twig, $live, new LockFactory(new InMemoryStore()), new ArrayAdapter(), new NullLogger()));
        $this->events = new EventDispatcher();
        $this->events->addListener(ListedHeadsMoved::class, $updates->listed(...));
        $this->listing = 'pulls_open.json';

        $this->handler($commands)(new WatchPullRequests('alpha'));
        $updates->published();

        self::assertSame([[['status:waiting-on-you'], 1], ['status:in-review'], 1], [$waiting, $this->status->labels, count($live->events)]);
        $pushed = new Crawler($live->events[0]->turboStream)->filter('turbo-stream[target="switch-waiting-on-you"] template');
        self::assertSame('Waiting on you 0 tasks', trim((string) preg_replace('/\s+/', ' ', strip_tags($pushed->html()))));
    }

    // The close comes from the watcher's own listing, because the round started (so #8 has no pending head any more) before the pull request was closed or merged (#4932).
    /**
     * @param array<string, Verdict> $verdicts
     */
    #[DataProvider('publishedWaits')]
    public function testAJudgedReviewWhosePullRequestTheNextListingNoLongerNamesIsDoneOnTheBoardAndInWaitingForOwner(array $verdicts, ?HeadStatus $status, BoardColumn $waiting): void
    {
        // Built first, because the fixture empties the database.
        $fixture = new RoundFixture(self::getContainer());
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->publishedRound($fixture, $verdicts, $status);
        $before = $this->pages()->cardBoard()->countOf($waiting);
        $this->listing = 'pulls_open_without_8.json';

        $this->handler($commands)(new WatchPullRequests('alpha'));

        $cards = $this->pages()->cardBoard();
        self::assertSame([1, 0, 1], [$before, $cards->countOf($waiting), $cards->countOf(BoardColumn::Done)]);
        self::assertSame([], $this->pages()->board()->cardsIn(BoardColumn::WaitingOnYou));
        self::assertSame(1, preg_match_all('/ head_forgotten \{[^}]*pull\\\\\/8/', $this->recordedEvents()));
    }

    // Reopened at the head it was closed at, because the watcher starts no new round for a head it already reviewed, so only the reopening line undoes the close (#4932).
    /**
     * @param array<string, Verdict> $verdicts
     */
    #[DataProvider('publishedWaits')]
    public function testAJudgedReviewWhosePullRequestIsReopenedAtTheSameHeadLeavesDone(array $verdicts, ?HeadStatus $status, BoardColumn $waiting): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->publishedRound($fixture, $verdicts, $status);
        $this->listing = 'pulls_open_without_8.json';
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->listing = 'pulls_open.json';

        $this->handler($commands)(new WatchPullRequests('alpha'));

        $cards = $this->pages()->cardBoard();
        self::assertSame([1, 0], [$cards->countOf($waiting), $cards->countOf(BoardColumn::Done)]);
        self::assertSame(1, preg_match_all('/ head_reopened \{[^}]*pull\\\\\/8/', $this->recordedEvents()));
    }

    // Seen again by the release before (after a rollback), which records the seen row without the reopening line, so the next tick of this release finds the pull request already seen (#4932).
    /**
     * @param array<string, Verdict> $verdicts
     */
    #[DataProvider('publishedWaits')]
    public function testAJudgedReviewWhoseReopeningTheReleaseBeforeListedLeavesDoneOnTheNextTick(array $verdicts, ?HeadStatus $status, BoardColumn $waiting): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->publishedRound($fixture, $verdicts, $status);
        $this->listing = 'pulls_open_without_8.json';
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->listing = 'pulls_open.json';
        $find = new FindChangedPullRequests($this->reads(new MockClock('2026-11-02T10:00:00+00:00')), new SeenListings($this->entities, new LockFactory(new InMemoryStore())), new RecordingLogger());
        $find->recordListing('alpha', $find->fetchListing('alpha'));

        $this->handler($commands)(new WatchPullRequests('alpha'));

        $cards = $this->pages()->cardBoard();
        self::assertSame([1, 0], [$cards->countOf($waiting), $cards->countOf(BoardColumn::Done)]);
        self::assertSame(1, preg_match_all('/ head_reopened \{[^}]*pull\\\\\/8/', $this->recordedEvents()));
    }

    public function testAPullRequestReopenedOnceGetsNoSecondReopeningLineOnTheNextTick(): void
    {
        $commands = new RecordingCommandBus();
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->listing = 'pulls_open_without_8.json';
        $this->handler($commands)(new WatchPullRequests('alpha'));
        $this->listing = 'pulls_open.json';
        $this->handler($commands)(new WatchPullRequests('alpha'));

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame(1, preg_match_all('/ head_reopened \{[^}]*pull\\\\\/8/', $this->recordedEvents()));
    }

    public function testAPullRequestListedForTheFirstTimeGetsNoReopeningLine(): void
    {
        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        self::assertStringNotContainsString('head_reopened', $this->recordedEvents());
    }

    /**
     * @return iterable<string, array{array<string, Verdict>, ?HeadStatus, BoardColumn}>
     */
    public static function publishedWaits(): iterable
    {
        yield 'request for changes, then closed' => [['Look at part 1.' => new Verdict(Decision::Changes, [new Finding('F1', Severity::P1, 'src/Thing.php', 3, null, 'The thing breaks on an empty list.', FixableBy::Builder, false, null, null)], [], [])], null, BoardColumn::InReview];
        // Pending, because only an owner ask on an approved protected head publishes it.
        yield 'owner ask, then merged' => [[], HeadStatus::Pending, BoardColumn::WaitingOnYou];
    }

    public function testATickOverTwoRecordedPullRequestsRecordsOnePendingHeadAndQueuesOneRound(): void
    {
        $commands = new RecordingCommandBus();

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertCount(1, $commands->started);
        self::assertSame(self::GREEN, $commands->started[0]->head->hash);
        $events = $this->recordedEvents();
        self::assertSame(1, preg_match_all('/ head_pending \{[^}]*pull\\\\\/7/', $events));
        self::assertSame(1, preg_match_all('/ round_queued \{[^}]*pull\\\\\/8/', $events));
        self::assertSame(2, preg_match_all('/ change_not_handed_to_intakt /', $events));
        self::assertStringContainsString('4 events', $events);
    }

    public function testATickQueuesTheRoundWithTheTitleGitHubReturnedForThePullRequestFollowedByTheConfiguredInstruction(): void
    {
        $commands = new RecordingCommandBus();

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertSame(["fix: keep the watched title in the task\n\nReview it."], array_map(static fn (StartReviewAtHead $start): string => $start->start->task, $commands->started));
    }

    // Evidence of #4967 over the real author check: GitHub names an App with write access as #8's author, so the boot gate lets its head boot and the stored round's task holds its title and description.
    public function testATickStoresTheRoundOfATrustedAppsPullRequestWithItsTitleAndDescriptionAfterBootingItsHead(): void
    {
        $this->appAuthored = true;
        $checkout = new TemporaryRepository();
        $checkout->commitFile('README.md', "base\n");
        $checkout->checkoutNewBranch('feature');
        $head = $checkout->commitFile('src/Part.php', "<?php\n");
        $checkout->checkout('main');
        $this->repository = $checkout->path;
        $commands = new RecordingCommandBus();

        try {
            $this->handler($commands)(new WatchPullRequests('alpha'));
            $booted = array_map(static fn (BootHarnessAtMain $boot): array => [$boot->head->change?->value, $boot->head->commit->hash], $this->queries->bootedHeads);
            $queuedHeads = array_map(static fn (StartReviewAtHead $start): string => $start->head->hash, $commands->started);
            $queued = $this->startRoundOf($commands->started, $head);
            $tasks = $this->entities->getConnection()->fetchFirstColumn('SELECT task FROM review_round');
            new LocalGitForge(LocalRepository::existingAt($checkout->path, 'main'), new NameStatusParser())->removeSnapshot($queued->checkoutRoot);
        } finally {
            $checkout->remove();
        }

        self::assertSame([[self::GREEN_PULL, self::GREEN]], $booted);
        self::assertSame([self::GREEN], $queuedHeads);
        self::assertSame(["fix: part 1 of the split\n\nPart 1 of 2 of the split change.\n\nReview it."], $tasks);
        self::assertSame(0, preg_match_all('/ head_boot_skipped /', $this->recordedEvents()));
    }

    public function testATickQueuesTheRoundOfAHeadWhoseQueuedRunANewerGreenRunOfTheSameOriginReplaced(): void
    {
        $this->firstHeadRuns = 'runs_queued_and_newer_green.json';
        $commands = new RecordingCommandBus();

        $this->handler($commands)(new WatchPullRequests('alpha'));

        self::assertCount(2, $commands->started);
        $events = $this->recordedEvents();
        self::assertSame(0, preg_match_all('/ head_pending /', $events));
        self::assertSame(1, preg_match_all('/ round_queued \{[^}]*pull\\\\\/7/', $events));
    }

    // The repository is configured in another case than GitHub lists it, because the push builds its address from the configuration and the listing takes GitHub's.
    public function testATickRecordsThePullRequestIntaktCreatedAsHandedToIntaktAndNotTheOneItOnlyUpdated(): void
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $records = new PushRecords($ledger);
        $github = new ScriptedGitHub();
        $github->createdNumber = 7;
        $opener = $github->opener('alpha', 'Acme/Widgets');
        $records->open($this->pushOf('feature/7', '1'), $this->pushedOnMain(str_repeat('1', 40)), $opener->openOrUpdate(new ProposedChange('alpha', 'feature/7', 'main', new ChangeText('Seven', 'E1'))));
        // Seeded as an older line, because the opener now refuses the loop's #8 instead of updating it, and the ledger still holds such lines from before.
        $records->open($this->pushOf('feature/8', '2'), $this->pushedOnMain(self::GREEN), new OpenedChange(new ChangeId('https://github.com/Acme/Widgets/pull/8'), Opening::Updated));

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        $events = $this->recordedEvents();
        self::assertSame(['POST'], array_map(static fn (array $write): string => explode(' ', $write[0])[0], $github->writes));
        self::assertSame(1, preg_match_all('/ change_handed_to_intakt /', $events));
        self::assertSame(1, preg_match_all('/ change_handed_to_intakt \{[^}]*pull\\\\\/7/', $events));
    }

    // No record of Intakt for #8, because the loop's own pull requests have none and only the author GitHub sets can tell them apart.
    public function testATickRecordsThePullRequestTheAppOpenedAsHandedToIntaktAndTheLoopsOwnAsNotHandedToIntakt(): void
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $github = new ScriptedGitHub();
        $github->createdNumber = 7;
        new PushRecords($ledger)->open($this->pushOf('feature/7', '1'), $this->pushedOnMain(str_repeat('1', 40)), $github->opener('alpha', 'acme/widgets')->openOrUpdate(new ProposedChange('alpha', 'feature/7', 'main', new ChangeText('Seven', 'E1'))));

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        $events = $this->recordedEvents();
        self::assertSame(1, preg_match_all('/ change_handed_to_intakt \{[^}]*pull\\\\\/7/', $events));
        self::assertSame(0, preg_match_all('/ change_handed_to_intakt \{[^}]*pull\\\\\/8/', $events));
        self::assertSame(1, preg_match_all('/ change_not_handed_to_intakt \{[^}]*pull\\\\\/8/', $events));
        self::assertSame(0, preg_match_all('/ change_not_handed_to_intakt \{[^}]*pull\\\\\/7/', $events));
    }

    // The first push stops after GitHub created #7 and before `change_opened`, so only the retry writes the record; it says `updated_own`, which leaves the hand-over to the author the forge names.
    public function testATickRecordsAPullRequestTheAppCreatedBeforeAnInterruptedPushAsHandedToIntakt(): void
    {
        $authorship = self::createStub(ChangeAuthorship::class);
        $authorship->method('isCreatedByIntakt')->willReturnCallback(static fn (ChangeId $change): bool => str_ends_with($change->value, '/pull/7'));
        $this->authorship = $authorship;
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $records = new PushRecords($ledger);
        $github = new ScriptedGitHub();
        $github->createdNumber = 7;
        $opener = $github->opener('alpha', 'acme/widgets');
        $proposal = new ProposedChange('alpha', 'feature/7', 'main', new ChangeText('Seven', 'E1'));
        $push = $this->pushOf('feature/7', '1');
        $records->intendChange($push, str_repeat('1', 40));
        $opener->openOrUpdate($proposal);
        $github->openPulls = [['number' => 7, 'head' => ['ref' => 'feature/7'], 'base' => ['ref' => 'main'], 'user' => ['login' => 'intakt[bot]', 'type' => 'Bot']]];
        $records->intendChange($push, str_repeat('1', 40));
        $records->open($push, $this->pushedOnMain(str_repeat('1', 40)), $opener->openOrUpdate($proposal));

        $this->handler(new RecordingCommandBus())(new WatchPullRequests('alpha'));

        $events = $this->recordedEvents();
        self::assertSame(['POST', 'PATCH'], array_map(static fn (array $write): string => explode(' ', $write[0])[0], $github->writes));
        self::assertSame(1, preg_match_all('/ change_opened \{[^}]*"opening":"updated_own"/', $events));
        self::assertSame(1, preg_match_all('/ change_handed_to_intakt \{[^}]*pull\\\\\/7/', $events));
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        $this->events = new EventDispatcher();
        EmptyDatabase::rowsIn(self::getContainer());
        $this->status = new RecordedStatusOfPullRequest('/repos/acme/widgets/issues/8', RecordedTrust::OWN_IDENTITY);
    }

    // The real read of the labels over the recorded pull request, so the permission answer and the family rule decide what reaches the round; the permissions are the ones recorded for `acme/widget`, because the listing's fixtures name `acme/widgets`.
    private function changeLabelsOver(RecordedPullRequestLabels $pull): GitHubChangeLabels
    {
        $identity = new RecordedTrust(TrustChecks::clock())->client();
        $http = new MockHttpClient(static fn (string $method, string $url, array $options): ResponseInterface => $pull->answers((string) parse_url($url, PHP_URL_PATH))
            ? $pull->answer($method, (string) parse_url($url, PHP_URL_PATH), is_string($options['body'] ?? null) ? $options['body'] : '')
            : $identity->request($method, str_replace('/repos/acme/widgets/', '/repos/acme/widget/', $url), $options), 'https://api.github.com');
        $wiring = TrustChecks::wiring($http);
        $repositories = new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]);
        $outvoted = new OutvotedLabels(new GitHubLabelWrites($wiring->calls, $wiring->tokens), new GitHubIssueComments($wiring->calls, $wiring->tokens, $repositories, '12345'), new NullLogger());

        return new GitHubChangeLabels(new TrustedPullRequestLabels($pull, $wiring->check, $repositories), $outvoted, new NullLogger());
    }

    private function pushOf(string $branch, string $head): BranchPushRequest
    {
        return new BranchPushRequest('alpha', 'repo', 'origin', $branch, new AcceptedHandBack(null, str_repeat($head, 40), 0), new ChangeText('Title', 'E1'));
    }

    private function pushedOnMain(string $head): PushedBranch
    {
        return new PushedBranch($head, 'refs/heads/main', 0);
    }

    private function handler(RecordingCommandBus $commands): WatchPullRequestsHandler
    {
        $clock = new MockClock('2026-11-02T10:00:00+00:00');
        $locks = new LockFactory(new InMemoryStore());
        $logger = new RecordingLogger();
        $ledgerStore = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledgerStore);
        $ledger = new WatcherLedger($ledgerStore);
        $pending = new PendingHeads($this->entities, $clock);
        $rounds = new StartedRounds($this->entities, $pending, new DiscardedRounds($commands, $logger));
        $reads = $this->reads($clock);
        $find = new FindChangedPullRequests($reads, new SeenListings($this->entities, $locks), $logger, $this->events);
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnArgument(0);
        $installWide = new DoctrineInstallWideFailures($this->entities, $doctrine, new DoctrineHolds($this->entities, $clock), $clock, $logger);
        $online = new ScriptedConnectivity();
        $backOff = new HeadBackOff(new FailedHeads($pending, $ledger, $clock, $redactor, $this->entities->getConnection(), $installWide, $logger, $doctrine), $pending, $doctrine, $logger, $online);
        $decisions = new HeadDecisions(new AdmitHeads($reads, new AdmissionDecision(), $clock, $logger), new AdmissionDecision(), $backOff);
        $steering = $this->steering;
        if (!$steering instanceof ChangeLabels) {
            $steering = self::createStub(ChangeLabels::class);
            $steering->method('steeringOf')->willReturn(new Labels());
        }
        $lane = new ReviewLaneOverRecordedCi($reads, $this->entities, $clock, $logger, self::getContainer()->get(PublicationHolds::class), new LockFactory(new InMemoryStore()), self::createStub(CiStartNudges::class), self::createStub(ChangeRequests::class));
        $admission = $lane->admission();
        $queue = $lane->queue();
        $starts = new RoundStarts($commands, $rounds, $ledger, $steering, GuardOverTheNetwork::of(new FlippableOutageStatus(), $clock), $admission, $queue);
        $recorded = new VerdictIdentity(new CommitRange(new CommitId(str_repeat('f', 40)), new CommitId(self::GREEN)), ReviewTerms::of('Review it.', 'bin/check', $this->panel()));
        $queries = new StandingQueryBus($recorded, $this->entities);
        $this->queries = $queries;
        // Main's boot and canary lines go to ledgers of their own, because the test counts only the lines of the two heads.
        $authors = $this->authors();
        $gate = new BootGate($queries, $authors, new BootResults($queries, $this->entities, $clock, new WatcherLedger(new InMemoryLedger()), $redactor, $logger, $doctrine, new LockFactory(new InMemoryStore())), $ledger, $logger, self::createStub(JobImages::class), new ProbeCanaries(new PassingCanaryBus(), new WatcherLedger(new InMemoryLedger()), $redactor, $logger, new MainCanaryClaims($this->entities, $clock)));
        $settle = new SettleHeads(new SettleHead($gate, new StaleVerdicts($queries, $commands, $rounds, $ledger), new HeadsWithoutRound($ledger, $pending, $queue), $starts), $starts, $backOff);
        $projects = new WatchedProjects(['alpha' => ['repository' => $this->repository, 'base' => 'main', 'task' => 'Review it.', 'github' => 'acme/widgets']], $this->changeReads($clock), $authors);

        $latest = $this->latest;
        if (!$latest instanceof LatestRoundStatus) {
            $latest = self::createStub(LatestRoundStatus::class);
            $latest->method('of')->willReturnCallback(fn (): ReviewStatus => $this->roundStatus);
        }
        $statuses = new StatusMirrors($find, $rounds, new RoundStatusMirror($latest, $locks, $logger, $this->statusLabels()), $logger, new OwnerApprovedHeads($latest, $ledger, $locks, $this->ownerApprovals()));

        return new WatchPullRequestsHandler($projects, new ChangedHeads($find, $pending, $ledger, $this->entities->getConnection(), new ChangesHandedToIntakt($ledgerStore, $ledger, $this->authorship ?? self::createStub(ChangeAuthorship::class), $logger, $commands), $queue, self::createStub(ClosedChangeCleanup::class)), new LookAtHeads(new HeadLocks($pending, $locks, $installWide, $logger), $decisions, $admission, $settle, $logger), $statuses, $online);
    }

    // Through the real publication handler, so the stored round keeps the owner findings its request for changes leaves open as a publication does.
    private function publishedOwnerFinding(RoundFixture $fixture, string $head): string
    {
        $verdict = new Verdict(Decision::Changes, [new Finding('F1', Severity::P1, null, null, null, 'The dependency policy needs the owner to accept the new package.', FixableBy::Owner, false, null, null)], [], []);
        $vendor = new VerdictPerRole(['Look at part 1.' => $verdict]);
        $roundId = $fixture->startAtHead(self::GREEN_PULL, $head);
        foreach ($fixture->bus->messages as $message) {
            $fixture->deliver($message, $vendor);
        }
        foreach ($fixture->judgings() as $judging) {
            $fixture->judge($vendor)($judging);
        }

        $this->publicationHandler($fixture)(new PublishVerdict($roundId));
        // Also on the recorded pull request, because the publication here goes to a scripted forge, and only an approval after the round's verdict comment counts.
        $this->status->postedByTheApp(sprintf(GitHubForge::VERDICT_MARKER, $roundId));

        return $roundId;
    }

    // Recorded with the status the publication would send, or the one given, because an owner ask sends pending.
    /**
     * @param array<string, Verdict> $verdicts
     */
    private function publishedRound(RoundFixture $fixture, array $verdicts, ?HeadStatus $status): void
    {
        $vendor = new VerdictPerRole($verdicts);
        $roundId = $fixture->startFor(self::GREEN_PULL, $fixture->bus, 2);
        foreach ($fixture->bus->messages as $message) {
            $fixture->deliver($message, $vendor);
        }
        foreach ($fixture->judgings() as $judging) {
            $fixture->judge($vendor)($judging);
        }
        $rounds = $fixture->transactions();
        $round = $rounds->stored($roundId);
        $verdictsForTheLoop = new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $fixture->findingStore(), new RoundLedgerReading($fixture->ledger(), $fixture->ledgerPayloads(), new ConfiguredPrices([])), new ChangeDecision());
        $published = $status ?? $verdictsForTheLoop->of($round)->status;
        $rounds->recordPublication($round, $published, $verdictsForTheLoop->ownerFindingsOfPublished($round, $published));
    }

    private function pages(): LedgerReviewPages
    {
        $pages = self::getContainer()->get(LedgerReviewPages::class);
        self::assertInstanceOf(LedgerReviewPages::class, $pages);

        return $pages;
    }

    private function recordedEvents(): string
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('intakt:ledger:events'));
        $tester->execute([]);

        return $tester->getDisplay();
    }

    private function reads(MockClock $clock): GitHubWatchReads
    {
        $http = new MockHttpClient(fn (string $method, string $url): ResponseInterface => $this->answer($url), 'https://api.github.com');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());

        return new GitHubWatchReads(new GitHubCalls($http, $readings, $tokens), new CheckedInstallationTokens($readBack, $tokens), new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]), new GitHubCiRuns(new GitHubMoments(), $clock), new GitHubMoments(), FreshReadings::reserveOf($readings, $tokens, $clock));
    }

    private function answer(string $url): MockResponse
    {
        return match (true) {
            1 === preg_match('~/pulls/[78]$~', $url) => new MockResponse($this->fixture($this->appAuthored ? 'pull_titled_by_app_writer.json' : 'pull_titled.json')),
            str_contains($url, '/pulls') => new MockResponse($this->fixture($this->listing), ['response_headers' => ['ETag' => 'W/"recorded"']]),
            str_contains($url, 'head_sha='.self::GREEN) => new MockResponse($this->fixture('runs_green_head_2.json')),
            str_contains($url, '/actions/runs') => new MockResponse($this->fixture($this->firstHeadRuns)),
            default => new MockResponse($this->fixture('suites_none.json')),
        };
    }

    private function panel(): Panel
    {
        return new Panel([new PanelReviewer(new ReviewerRole('core', 'Review the change.'), new ReviewerModel(Tier::Strong, Provider::Anthropic), 10)], QuorumPolicy::All);
    }

    // The real author check over the App-authored answer, with the permission answers recorded for `acme/widget`, because the listing's fixtures name `acme/widgets`.
    private function authors(): AuthorTrust
    {
        if (!$this->appAuthored) {
            $authors = self::createStub(AuthorTrust::class);
            $authors->method('isAuthorTrusted')->willReturn(true);

            return $authors;
        }

        $identity = new RecordedTrust(TrustChecks::clock())->client();
        $http = new MockHttpClient(fn (string $method, string $url, array $options): ResponseInterface => 1 === preg_match('~/pulls/[78]$~', $url)
            ? $this->answer($url)
            : $identity->request($method, str_replace('/repos/acme/widgets/', '/repos/acme/widget/', $url), $options), 'https://api.github.com');
        $wiring = TrustChecks::wiring($http);

        return new GitHubAuthorTrust(new TrustAnswers($wiring->calls), $wiring->tokens, $wiring->check, new NullLogger());
    }

    // The real title read over the same recorded answers, so the queued task holds the title GitHub returned for the watcher's project and change.
    private function changeReads(MockClock $clock): GitHubChangeReads
    {
        $http = new MockHttpClient(fn (string $method, string $url): ResponseInterface => $this->answer($url), 'https://api.github.com');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $trust = TrustChecks::wiring(new RecordedTrust(TrustChecks::clock())->client())->check;

        return new GitHubChangeReads(new PullRequestReads(new GitHubCalls($http, $readings, $tokens), new CheckedInstallationTokens($readBack, $tokens), new NextLinks()), $trust, new NullLogger());
    }

    private function statusLabels(): GitHubStatusLabels
    {
        $wiring = $this->pullRequestWiring();
        $repositories = new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]);

        return new GitHubStatusLabels(new GitHubStatusReads($wiring->calls, $wiring->tokens), $repositories, $wiring->identities, new GitHubIssueComments($wiring->calls, $wiring->tokens, $repositories, '12345'), new GitHubLabelWrites($wiring->calls, $wiring->tokens));
    }

    // The real reader of the owner's approval over the same recorded pull request, so a person's comment there decides as it would on GitHub.
    private function ownerApprovals(): GitHubOwnerApprovals
    {
        $wiring = $this->pullRequestWiring();
        $repositories = new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]);

        return new GitHubOwnerApprovals(new GitHubIssueComments($wiring->calls, $wiring->tokens, $repositories, '12345'), $repositories, new PushApproval(), self::OWNER);
    }

    // Both #7 and #8 are recorded, because a tick that queues #7's round reconciles its labels too; Intakt's own identity comes from the answers recorded for `acme/widget`, because the listing's fixtures name `acme/widgets`.
    private function pullRequestWiring(): TrustWiring
    {
        $identity = new RecordedTrust(TrustChecks::clock())->client();
        $pulls = [$this->status, new RecordedStatusOfPullRequest('/repos/acme/widgets/issues/7', RecordedTrust::OWN_IDENTITY)];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($pulls, $identity): ResponseInterface {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $pull = array_find($pulls, static fn (RecordedStatusOfPullRequest $pull): bool => $pull->answers($path));

            return $pull instanceof RecordedStatusOfPullRequest
                ? $pull->answer($method, $path, is_string($options['body'] ?? null) ? $options['body'] : '')
                : $identity->request($method, str_replace('/repos/acme/widgets/', '/repos/acme/widget/', $url), $options);
        }, 'https://api.github.com');

        return TrustChecks::wiring($http);
    }

    private function recordedMirror(RoundFixture $fixture): RoundStatusMirror
    {
        return new RoundStatusMirror($fixture->latestStatus(), new LockFactory(new InMemoryStore()), new NullLogger(), $this->statusLabels());
    }

    private function judgedRound(RoundFixture $fixture): string
    {
        $roundId = $fixture->startFor(self::GREEN_PULL, $fixture->bus, 2);
        $this->judge($fixture);

        return $roundId;
    }

    private function judge(RoundFixture $fixture): void
    {
        $vendor = new VerdictPerRole([]);
        foreach ($fixture->bus->messages as $message) {
            $fixture->deliver($message, $vendor);
        }
        foreach ($fixture->judgings() as $judging) {
            $fixture->judge($vendor)($judging);
        }
    }

    private function publicationHandler(RoundFixture $fixture): PublishVerdictHandler
    {
        $handed = new HandedOverChanges($fixture->ledger());
        $protected = self::createStub(ProtectedHeads::class);
        $protected->method('of')->willReturn(ProtectedChanges::touching(new Paths()));
        $locks = new LockFactory(new InMemoryStore());
        $mirror = $this->recordedMirror($fixture);
        $verdicts = new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $fixture->findingStore(), new RoundLedgerReading($fixture->ledger(), $fixture->ledgerPayloads(), new ConfiguredPrices([])), new ChangeDecision());

        return new PublishVerdictHandler($fixture->transactions(), new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']), $handed, $verdicts, new OwnerAsks($handed, $protected, $fixture->ledger()), new ScriptedGitHub()->forge(), new ChangePublications($locks), $mirror, new NullLogger(), new EventDispatcher());
    }

    // The tick's one queued start through the real round-start handler and the configured review, at a head of the checkout, because the recorded head is no commit of any repository; the task travels unchanged.
    /**
     * @param list<StartReviewAtHead> $started
     */
    private function startRoundOf(array $started, string $head): QueuedRound
    {
        self::assertCount(1, $started);
        $reviews = self::getContainer()->get(ChangeReviews::class);
        self::assertInstanceOf(ChangeReviews::class, $reviews);
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willReturn($this->panel());

        return new StartReviewAtHeadHandler(new LocalChangeReview($panels, $reviews))(new StartReviewAtHead($started[0]->start, new CommitId($head)));
    }

    private function fixture(string $name): string
    {
        $content = file_get_contents(__DIR__.'/Fixtures/'.$name);

        return false === $content ? throw new LogicException('Missing fixture '.$name) : $content;
    }
}
