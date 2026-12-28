<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Budget\Domain\BudgetGuard;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\DoctrineInstallWideFailures;
use Intakt\Core\Build\Contract\ReworkHolds;
use Intakt\Core\Job\Contract\JobImages;
use Intakt\Core\Lanes\Contract\ClosedChangeCleanup;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Maintainer\Contract\MainAudits;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Outage\Infrastructure\ProbedOutageStatus;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\BootHandOverRecovery;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\EarlyOwnerAskRecovery;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewCycleRecovery;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\ReviewRoundRecovery;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\ReviewTerms;
use Intakt\Core\Review\Contract\SizeHandOverRecovery;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Contract\VerdictPublicationRecovery;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\InterruptedReviewers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\StartGateWait;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\AdmissionDecision;
use Intakt\Core\Watcher\Infrastructure\HeadCiObservations;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Core\Watcher\UseCase\AdmitHeads\AdmitHeads;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedStepsHandler;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootGate;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootResults;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootRetries;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\CancelledHeadStatus;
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
use Intakt\Core\Watcher\UseCase\WatchPullRequests\MainChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerDecisionReads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ProbeCanaries;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PullRequestChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\RoundStarts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SettleHead;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SettleHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckDetails;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckIssue;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowMainChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowPullRequestChecks;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StaleVerdicts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StatusMirrors;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProjects;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequestsHandler;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeLabels;
use Intakt\Plugin\Forge\Contract\CheckTestReports;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\ClosedPullRequestStop;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\MainCheckAlerts;
use Intakt\Plugin\Forge\Contract\MainCheckDurations;
use Intakt\Plugin\Forge\Contract\OpenFindingsWrites;
use Intakt\Plugin\Forge\Contract\PullRequestStates;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Tests\Core\Job\ReadyReviewProxy;
use Intakt\Tests\Core\Lanes\WithinTheSizeLimit;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\EndsMidStep;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Core\Watcher\Infrastructure\StalledRounds;
use Intakt\Tests\Core\Watcher\RecordedTitle;
use Intakt\Tests\Core\Watcher\TrustedAuthors;
use Intakt\Tests\Core\Watcher\UseCase\AdmitHeads\RecordedChecks;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\LaneReadsOfRecordedChecks;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\PassingCanaryBus;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordedOwnerApprovals;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordedStatusLabels;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordingCommandBus;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\ReviewLaneOverRecordedCi;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\StandingQueryBus;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\ScriptedConnectivity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// The production start gate over the check the resume poll asks, with the clock never advanced, because a start that reopened on a timer instead of on the passing check would then stay refused.
#[Group('persistence')]
#[CoversClass(ProbedOutageStatus::class)]
#[CoversClass(ResumeInterruptedStepsHandler::class)]
#[CoversClass(BudgetGuard::class)]
#[CoversClass(RoundStarts::class)]
#[CoversClass(WatchPullRequestsHandler::class)]
#[CoversClass(StartGateWait::class)]
#[UsesClass(ReviewWithReviewerHandler::class)]
#[UsesClass(InterruptedReviewers::class)]
#[UsesClass(StartedRounds::class)]
final class PassingCheckReopensStartsTest extends KernelTestCase
{
    private RoundFixture $fixture;
    private RecordingCommandBus $watcherStarts;
    private RecordedForge $listing;
    private RecordedChecks $checks;
    private WatchPullRequestsHandler $watcher;
    private DateTimeImmutable $frozen;

    public function testTheFirstPassingCheckLetsANewReviewerStartWithoutAClockAdvance(): void
    {
        $this->fixture->start(2);
        $waiting = $this->fixture->bus->messages[1];
        $vendor = new VerdictPerRole();
        $this->interruptTheFirstReviewer();
        $this->fixture->deliver($waiting, $vendor);
        $this->poll();
        self::assertSame(0, $vendor->calls);

        $this->theCheckPasses();
        $this->fixture->deliver($waiting, $vendor);

        self::assertSame(1, $vendor->calls);
        self::assertSame(ReviewerState::Verdict, $this->fixture->reviewer($waiting->reviewerId)->state());
        self::assertEquals($this->frozen, $this->fixture->clock->now());
    }

    public function testTheFirstPassingCheckLetsTheWatcherLookAtAHeadAgainWithoutAClockAdvance(): void
    {
        $this->listing->opens('alpha', RecordedForge::change('7', 'b', '2026-10-30T11:00:00Z'));
        $this->fixture->start(1);
        $this->interruptTheFirstReviewer();
        $this->tick();
        $this->poll();
        self::assertSame([], $this->checks->asked);
        self::assertSame([], $this->watcherStarts->started);

        $this->theCheckPasses();
        $this->tick();

        self::assertSame([str_repeat('b', 40)], $this->checks->asked);
        self::assertCount(1, $this->watcherStarts->started);
        self::assertEquals($this->frozen, $this->fixture->clock->now());
    }

    protected function setUp(): void
    {
        $connectivity = new ScriptedConnectivity();
        $this->fixture = new RoundFixture(
            self::getContainer(),
            connectivity: $connectivity,
            startGate: new ProbedOutageStatus($connectivity),
        );
        $this->frozen = $this->fixture->clock->now();
        $this->watcherStarts = new RecordingCommandBus();
        $this->listing = new RecordedForge();
        $this->checks = new RecordedChecks([str_repeat('b', 40) => 'green']);
        $this->watcher = $this->watcherOver($connectivity);
    }

    // The whole watcher tick over the same check, so it is the tick and not a start handed an admitted head that must look again.
    private function watcherOver(ScriptedConnectivity $connectivity): WatchPullRequestsHandler
    {
        $clock = $this->fixture->clock;
        $entities = $this->fixture->entities;
        $locks = new LockFactory(new InMemoryStore());
        $ledgerStore = new InMemoryLedger();
        $ledger = new WatcherLedger($ledgerStore);
        $logger = new RecordingLogger();
        $pending = new PendingHeads($entities, $clock);
        $rounds = new StartedRounds($entities, $pending, new DiscardedRounds($this->watcherStarts, $logger));
        $find = new FindChangedPullRequests($this->listing, new SeenListings($entities, $locks), $logger);
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnArgument(0);
        $installWide = new DoctrineInstallWideFailures($entities, $doctrine, new DoctrineHolds($entities, $clock), $clock, $logger);
        $slots = new ReviewSlots($entities, new LockFactory(new InMemoryStore()), 10, new StalledRounds(), new DeployAdmission());
        $backOff = new HeadBackOff(new FailedHeads($pending, $ledger, $clock, $redactor, $entities->getConnection(), $installWide, $logger, $doctrine, $slots), $pending, $doctrine, $logger, $connectivity);
        $decisions = new HeadDecisions(new AdmitHeads($this->checks, $this->listing, new AdmissionDecision(), $clock, $logger), new AdmissionDecision(), $backOff, new HeadCiObservations($entities, $clock));
        $labels = self::createStub(ChangeLabels::class);
        $labels->method('steeringOf')->willReturn(new Labels());
        $lane = new ReviewLaneOverRecordedCi(new LaneReadsOfRecordedChecks($this->checks), $entities, $clock, $logger, self::getContainer()->get(PublicationHolds::class), new LockFactory(new InMemoryStore()), self::createStub(CiStartNudges::class), self::createStub(ChangeRequests::class), $this->listing);
        $admission = $lane->admission();
        $queue = $lane->queue();
        $starts = new RoundStarts($this->watcherStarts, $rounds, $ledger, $labels, $this->fixture->guard(), $admission, $queue, new ClosedPullRequestStop(self::createStub(PullRequestStates::class), $logger), $slots, new ReadyReviewProxy());
        $recorded = new VerdictIdentity(new CommitRange(new CommitId(str_repeat('f', 40)), new CommitId(str_repeat('b', 40))), ReviewTerms::of('Review it.', 'bin/check', new Panel([new PanelReviewer(new ReviewerRole('core', 'Review the change.'), new ReviewerModel(Tier::Strong, Provider::Anthropic), 10)], QuorumPolicy::All)));
        $queries = new StandingQueryBus($recorded, $entities);
        $authors = self::createStub(AuthorTrust::class);
        $authors->method('isAuthorTrusted')->willReturn(true);
        $gate = new BootGate($queries, $authors, new BootResults($queries, $entities, $clock, new WatcherLedger(new InMemoryLedger()), $redactor, $logger, $doctrine, new LockFactory(new InMemoryStore())), $ledger, $logger, self::createStub(JobImages::class), new ProbeCanaries(new PassingCanaryBus(), $ledger, $redactor, $logger, new MainCanaryClaims($entities, $clock)), new BootRetries($ledgerStore), $clock);
        $settle = new SettleHeads(new SettleHead($gate, new StaleVerdicts($queries, $this->watcherStarts, $rounds, $ledger, self::createStub(OpenFindingsWrites::class)), new HeadsWithoutRound($ledger, $pending, $queue), $starts, new CancelledHeadStatus(new PublishedReviews(new ConfiguredProjectModes([]), new HandedOverChanges(new InMemoryLedger())), $ledger, self::createStub(ForgeWrites::class), $rounds, $entities, $logger), new BootRetries($ledgerStore)), $starts, $backOff, $decisions);
        $recognition = new ChangesHandedToIntakt(new InMemoryLedger(), new WatcherLedger(new InMemoryLedger()), self::createStub(ChangeAuthorship::class), $logger, $this->watcherStarts);
        $latest = self::createStub(LatestRoundStatus::class);
        $latest->method('of')->willReturn(ReviewStatus::InReview);
        $statuses = new StatusMirrors($find, $rounds, new RoundStatusMirror($latest, new LockFactory(new InMemoryStore()), $logger, new RecordedStatusLabels()), new OwnerApprovedHeads(new WatchedHeads(new InMemoryLedger()), new RecordedOwnerApprovals(), self::createStub(PublicationHolds::class), $ledger, $redactor, new OwnerDecisionReads(new ArrayAdapter(), $clock)), self::createStub(EarlyOwnerAskRecovery::class), self::createStub(ReviewCycleRecovery::class), self::createStub(SizeHandOverRecovery::class), self::createStub(BootHandOverRecovery::class), self::createStub(VerdictPublicationRecovery::class), self::createStub(ReviewRoundRecovery::class), $logger);

        $slowChecks = new SlowCheckLedger($ledgerStore);
        $slowCheckIssue = new SlowCheckIssue(self::createStub(MainCheckAlerts::class), $slowChecks, new LockFactory(new InMemoryStore()), $logger);
        $slowCheckDetails = new SlowCheckDetails(self::createStub(CheckTestReports::class), $logger);

        return new WatchPullRequestsHandler(new WatchedProjects(['alpha' => ['repository' => 'repo', 'base' => 'main', 'task' => 'Review it.']], new RecordedTitle(), new TrustedAuthors()), new ChangedHeads($find, $pending, $ledger, $entities->getConnection(), $recognition, $queue, self::createStub(ClosedChangeCleanup::class), $slots, $rounds, $clock, $logger), new LookAtHeads(new HeadLocks($pending, $locks, $installWide, $logger), $decisions, $admission, $settle, $logger, $slots, new WithinTheSizeLimit(), $backOff), $statuses, $connectivity, new MainChecks(self::createStub(MainCheckDurations::class), $ledger, new LockFactory(new InMemoryStore()), $logger, new SlowMainChecks($slowCheckIssue, $slowCheckDetails, $slowChecks, $logger)), new PullRequestChecks(self::createStub(MainCheckDurations::class), $find, $ledger, new LockFactory(new InMemoryStore()), new ArrayAdapter(), $clock, $logger, new SlowPullRequestChecks($slowCheckIssue, $slowCheckDetails, $slowChecks, $logger)), self::createStub(ReworkHolds::class), self::createStub(MainAudits::class));
    }

    private function tick(): void
    {
        ($this->watcher)(new WatchPullRequests('alpha'));
    }

    // The network goes while the agent runs, so the step is interrupted and the outage is open on the ledger before any start is asked.
    private function interruptTheFirstReviewer(): void
    {
        $this->fixture->deliver($this->fixture->bus->messages[0], new EndsMidStep(function (): void {
            $this->fixture->connectivity->answer = Reachability::Offline;
        }));
        self::assertContains(LedgerEventKind::OutageBegan, $this->fixture->ledgerKinds());
    }

    private function poll(): void
    {
        $container = self::getContainer();
        $handler = new ResumeInterruptedStepsHandler(
            new WatcherLedger($container->get(Ledger::class)),
            new InterruptedReviewers($this->fixture->entities, $this->fixture->bus),
            $this->fixture->connectivity,
            new LockFactory(new InMemoryStore()),
            $container->get(Connection::class),
            $this->fixture->clock,
        );

        $handler();
    }

    // Polled on the first answer online, because the poll and never a timer ends the outage, so a start that waited for anything more would still be refused here.
    private function theCheckPasses(): void
    {
        $this->fixture->connectivity->answer = Reachability::Online;
        $this->poll();
        self::assertContains(LedgerEventKind::OutageEnded, $this->fixture->ledgerKinds());
    }
}
