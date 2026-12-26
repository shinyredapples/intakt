<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Infrastructure\BoardWatcherUpdates;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\Infrastructure\LiveBoardHeadline;
use Intakt\Core\Dashboard\Infrastructure\ReplayMarks;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Dashboard\Infrastructure\WatcherLines;
use Intakt\Core\Lanes\Contract\ClosedChangeCleanup;
use Intakt\Core\Lanes\Infrastructure\ClosedChangeHeads;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\ForgetClosedHeads\ForgetClosedHeads;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\QueuePushedHead;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Watcher\Contract\ListedHeadsChanged;
use Intakt\Core\Watcher\Contract\WatcherLineRecorded;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\RecordedListing;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ChangedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ChangesHandedToIntakt;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Core\Merge\NothingLands;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Core\Watcher\Infrastructure\StalledRounds;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordingCommandBus;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\FixedRoundCosts;
use Intakt\Tests\Support\FixedRoundEndings;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\ReplayMarkBus;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Twig\Environment;

// The status fixture reads what is committed (the listed head and the owner's approval line), standing in for the shared owner-wait status, so only when the board is pushed is under test here: after the worker is done, and only for what the database kept.
#[CoversClass(BoardWatcherUpdates::class)]
#[CoversClass(ChangedHeads::class)]
#[UsesClass(LiveBoardHeadline::class)]
#[UsesClass(LedgerReviewPages::class)]
#[UsesClass(LedgerRounds::class)]
#[UsesClass(Board::class)]
#[UsesClass(LiveEvent::class)]
#[UsesClass(ListedHeadsChanged::class)]
#[UsesClass(WatcherLineRecorded::class)]
#[UsesClass(FindChangedPullRequests::class)]
#[UsesClass(RecordedListing::class)]
#[UsesClass(SeenListings::class)]
#[UsesClass(SeenChange::class)]
#[UsesClass(PendingHeads::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(ChangesHandedToIntakt::class)]
#[UsesClass(QueuePushedHead::class)]
#[UsesClass(ForgetClosedHeads::class)]
final class BoardWatcherUpdatesOnSqliteTest extends KernelTestCase
{
    private const string ROUND = '0199a5b4-0000-7000-8000-000000000001';
    private const string PROJECT = 'alpha';

    private EntityManagerInterface $entities;

    private RecordedForge $forge;

    private InMemoryLedger $ledger;

    private EventDispatcher $events;

    private PublishedLiveEvents $live;

    private int $seeded = 0;

    private int $listings = 0;

    private BoardWatcherUpdates $updates;

    public function testACommittedListingOfAGreenReplacementHeadPushesTheBoardOnceTheWorkerIsDone(): void
    {
        $this->forge->opens(self::PROJECT, RecordedForge::change('7', 'b', '2026-11-02T10:00:00Z'));

        $this->changedHeads()->enqueue(self::PROJECT);
        $pushedBefore = count($this->pushed());
        $this->updates->published();

        self::assertSame([0, 1, [], 1], [$pushedBefore, count($this->pushed()), $this->stateLines(), $this->listings]);
        self::assertSame(['Waiting on you 0 tasks', 'Done 1 task'], [$this->switchIn('waiting-on-you'), $this->switchIn('done')]);
    }

    #[TestWith([OwnerDecisionKind::Approval])]
    #[TestWith([OwnerDecisionKind::Changes])]
    public function testAnOwnerDecisionAtAnUnchangedHeadPushesTheBoardOnceTheWorkerIsDone(OwnerDecisionKind $kind): void
    {
        $this->watcherLedger()->ownerDecided(self::PROJECT, RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'), new OwnerHeadDecision($kind, new DateTimeImmutable('2026-11-02T09:30:00+00:00')));
        $pushedBefore = count($this->pushed());
        $this->updates->published();

        self::assertSame([0, 1, str_repeat('a', 40)], [$pushedBefore, count($this->pushed()), $this->listedHead()]);
        self::assertSame(['Waiting on you 0 tasks', 'Done 1 task'], [$this->switchIn('waiting-on-you'), $this->switchIn('done')]);
    }

    public function testAnApprovalTheForgeVoidedPushesTheBoardBackToWaitingOnYou(): void
    {
        $change = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $approved = new DateTimeImmutable('2026-11-02T09:30:00+00:00');
        $this->watcherLedger()->ownerDecided(self::PROJECT, $change, new OwnerHeadDecision(OwnerDecisionKind::Approval, $approved));
        $this->updates->published();

        $this->watcherLedger()->ownerApprovalsVoided(self::PROJECT, $change, $approved);
        $this->updates->published();

        self::assertSame([2, 'Waiting on you 1 task'], [count($this->pushed()), $this->switchIn('waiting-on-you')]);
    }

    public function testAListingThatFailsBeforeItsCommitKeepsTheOldHeadAndPushesNothing(): void
    {
        $this->forge->opens(self::PROJECT, RecordedForge::change('7', 'b', '2026-11-02T10:00:00Z'));
        $cleanup = self::createStub(ClosedChangeCleanup::class);
        $cleanup->method('forgetClosed')->willThrowException(new RuntimeException('The closed heads could not be forgotten.'));

        try {
            $this->changedHeads($cleanup)->enqueue(self::PROJECT);
            self::fail('The listing should have failed.');
        } catch (RuntimeException) {
            $this->updates->published();
        }

        self::assertSame([[], str_repeat('a', 40), 0], [$this->pushed(), $this->listedHead(), $this->listings]);
    }

    public function testAListingThatOnlyMovesTheTimestampLeavesTheBoardAlone(): void
    {
        $this->forge->opens(self::PROJECT, RecordedForge::change('7', 'a', '2026-11-02T10:00:00Z'));

        $this->changedHeads()->enqueue(self::PROJECT);
        $this->updates->published();

        self::assertSame([[], 0], [$this->pushed(), $this->listings]);
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->forge = new RecordedForge();
        $this->ledger = new InMemoryLedger();
        $this->events = new EventDispatcher();
        $this->live = new PublishedLiveEvents();
        $headline = $this->headline();
        $this->theOwnerWaitsOnTheFirstHead($headline);
        $this->updates = new BoardWatcherUpdates($headline);
        $this->events->addListener(WatcherLineRecorded::class, $this->updates->noted(...));
        $this->events->addListener(ListedHeadsChanged::class, $this->updates->listed(...));
        // Counted apart from the pushes, because the headline skips a board equal to the last one pushed and would hide an announcement that should not have been made.
        $this->events->addListener(ListedHeadsChanged::class, function (): void {
            ++$this->listings;
        });
    }

    private function changedHeads(?ClosedChangeCleanup $cleanup = null): ChangedHeads
    {
        $clock = new MockClock('2026-11-02T10:00:00+00:00');
        $logger = new RecordingLogger();
        $find = new FindChangedPullRequests($this->forge, new SeenListings($this->entities, new LockFactory(new InMemoryStore())), $logger);
        $handedToIntakt = new ChangesHandedToIntakt(new InMemoryLedger(), $this->watcherLedger(), self::createStub(ChangeAuthorship::class), $logger, new RecordingCommandBus());

        return new ChangedHeads(
            $find,
            new PendingHeads($this->entities, $clock),
            $this->watcherLedger(),
            $this->entities->getConnection(),
            $handedToIntakt,
            new QueuePushedHead(new ReviewLaneHeads($this->entities), $clock, $logger, new NothingLands()),
            $cleanup ?? new ForgetClosedHeads(new ClosedChangeHeads($this->entities), $logger),
            new ReviewSlots($this->entities, new LockFactory(new InMemoryStore()), 10, new StalledRounds(), new DeployAdmission()),
            new StartedRounds($this->entities, new PendingHeads($this->entities, $clock), new DiscardedRounds(new RecordingCommandBus(), $logger)),
            $clock,
            $logger,
            $this->events,
        );
    }

    private function watcherLedger(): WatcherLedger
    {
        return new WatcherLedger($this->ledger, events: $this->events);
    }

    /**
     * @return list<LiveEvent>
     */
    private function pushed(): array
    {
        return array_slice($this->live->events, $this->seeded);
    }

    /**
     * @return list<LedgerEventKind>
     */
    private function stateLines(): array
    {
        return array_values(array_filter($this->ledger->kinds(), static fn (LedgerEventKind $kind): bool => in_array($kind, WatcherLines::ALL, true)));
    }

    // In the latest push, because each test reads the board one push left behind.
    private function switchIn(string $column): string
    {
        $latest = array_last($this->live->events);
        self::assertInstanceOf(LiveEvent::class, $latest);
        $pushed = new Crawler($latest->turboStream)->filter(sprintf('turbo-stream[target="switch-%s"] template', $column));

        return trim((string) preg_replace('/\s+/', ' ', strip_tags($pushed->html())));
    }

    private function listedHead(): mixed
    {
        return $this->entities->getConnection()->fetchOne('SELECT head FROM watcher_seen_change WHERE project = ? AND change_ref = ?', [self::PROJECT, '7']);
    }

    private function headline(): LiveBoardHeadline
    {
        $rounds = new DashboardLedger();
        $rounds->startRoundOf('feat/a', self::ROUND, 1);
        $rounds->judgeRound(self::ROUND);
        $statuses = self::createStub(LatestRoundStatus::class);
        $statuses->method('ofRound')->willReturnCallback(fn (): ReviewStatus => $this->ownerStillWaits() ? ReviewStatus::WaitingOnYou : ReviewStatus::Approved);
        $pages = new LedgerReviewPages(new MockClock(), $rounds, new RoundPayloads(new LedgerPayloads(StoredSerializerFactory::create())), new FixedRoundCosts(Cost::inUsd(0.5)), new ChangeDecision(), new FailureInWords(), new FixedRoundEndings(), new ReplayMarks(new ReplayMarkBus()), statuses: $statuses);
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);

        return new LiveBoardHeadline($pages, $twig, $this->live, new LockFactory(new InMemoryStore()), new ArrayAdapter(), new BufferingLogger());
    }

    private function ownerStillWaits(): bool
    {
        $newest = array_find(array_reverse($this->ledger->kinds()), static fn (LedgerEventKind $kind): bool => in_array($kind, [LedgerEventKind::OwnerApprovedHead, LedgerEventKind::OwnerSentBackHead, LedgerEventKind::OwnerApprovalsVoided], true));

        return str_repeat('a', 40) === $this->listedHead() && (null === $newest || LedgerEventKind::OwnerApprovalsVoided === $newest);
    }

    // The board starts as an open one shows it: the pull request listed at its first head, its card waiting on the owner and already pushed once, so a later push is only sent for a board that differs.
    private function theOwnerWaitsOnTheFirstHead(LiveBoardHeadline $headline): void
    {
        $this->forge->opens(self::PROJECT, RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z'));
        $this->changedHeads()->enqueue(self::PROJECT);
        $headline->publishTheBoard();
        self::assertSame(['Waiting on you 1 task'], [$this->switchIn('waiting-on-you')]);
        $this->seeded = count($this->live->events);
    }
}
