<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Infrastructure\BoardWatcherUpdates;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\Infrastructure\LiveBoardHeadline;
use Intakt\Core\Dashboard\Infrastructure\ReplayMarks;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Watcher\Contract\ListedHeadsMoved;
use Intakt\Core\Watcher\Contract\WatcherLineRecorded;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Support\FixedRoundCosts;
use Intakt\Tests\Support\FixedRoundEndings;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\ReplayMarkBus;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Twig\Environment;

// The status is the one the stored rounds and the watcher's CI lines derive (StoredLatestRoundStatusTest, BoardCardsOnSqliteTest); here it is set by hand, so only the push after the tick is under test.
#[CoversClass(BoardWatcherUpdates::class)]
#[UsesClass(LiveBoardHeadline::class)]
#[UsesClass(LedgerReviewPages::class)]
#[UsesClass(LedgerRounds::class)]
#[UsesClass(Board::class)]
#[UsesClass(LiveEvent::class)]
#[UsesClass(ListedHeadsMoved::class)]
final class BoardWatcherUpdatesTest extends KernelTestCase
{
    private const string ROUND = '0199a5b4-0000-7000-8000-000000000001';

    private PublishedLiveEvents $live;

    private ReviewStatus $status = ReviewStatus::Approved;

    private BoardWatcherUpdates $updates;

    public function testAWatchTickThatRecordedRedCiPushesTheBoardOnlyOnceTheWorkerIsDone(): void
    {
        $this->status = ReviewStatus::WithBuilder;

        $this->updates->noted(new WatcherLineRecorded(LedgerEventKind::HeadRed));
        $pushedBefore = count($this->live->events);
        $this->updates->published();

        self::assertSame([0, 1], [$pushedBefore, count($this->live->events)]);
        self::assertSame(['In review 1 task', 'Done 0 tasks'], [$this->switchIn(0, 'in-review'), $this->switchIn(0, 'done')]);
    }

    public function testAWatchTickThatRecordedTheOwnersApprovalPushesTheBoardOnlyOnceTheWorkerIsDone(): void
    {
        $this->status = ReviewStatus::WithBuilder;

        $this->updates->noted(new WatcherLineRecorded(LedgerEventKind::OwnerApprovedHead));
        $pushedBefore = count($this->live->events);
        $this->updates->published();

        self::assertSame([0, 1], [$pushedBefore, count($this->live->events)]);
        self::assertSame(['In review 1 task', 'Done 0 tasks'], [$this->switchIn(0, 'in-review'), $this->switchIn(0, 'done')]);
    }

    // No state line at all, because a listing that moved a head away from the one the owner's findings wait on ends the wait by itself.
    public function testAListingThatMovedAHeadPushesTheBoardOnlyOnceTheWorkerIsDone(): void
    {
        $this->status = ReviewStatus::WithBuilder;

        $this->updates->listed(new ListedHeadsMoved('alpha'));
        $pushedBefore = count($this->live->events);
        $this->updates->published();

        self::assertSame([0, 1], [$pushedBefore, count($this->live->events)]);
        self::assertSame('In review 1 task', $this->switchIn(0, 'in-review'));
    }

    public function testTheNextTickWithoutAStateLinePushesNothingAgain(): void
    {
        $this->updates->noted(new WatcherLineRecorded(LedgerEventKind::HeadPending));
        $this->updates->published();
        $this->status = ReviewStatus::WithBuilder;

        $this->updates->published();

        self::assertCount(1, $this->live->events);
    }

    public function testATickThatRecordedOnlyABootResultPushesNothing(): void
    {
        $this->updates->noted(new WatcherLineRecorded(LedgerEventKind::BootResultComputed));

        $this->updates->published();

        self::assertSame([], $this->live->events);
    }

    public function testALineNotedBeforeTheResetIsNotPushedByTheNextMessage(): void
    {
        $this->updates->noted(new WatcherLineRecorded(LedgerEventKind::HeadRed));
        $this->updates->reset();

        $this->updates->published();

        self::assertSame([], $this->live->events);
    }

    protected function setUp(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', self::ROUND, 1);
        $ledger->judgeRound(self::ROUND);
        $statuses = self::createStub(LatestRoundStatus::class);
        $statuses->method('ofRound')->willReturnCallback(fn (): ReviewStatus => $this->status);
        $pages = new LedgerReviewPages(new MockClock(), $ledger, new RoundPayloads(new LedgerPayloads(StoredSerializerFactory::create())), new FixedRoundCosts(Cost::inUsd(0.5)), new ChangeDecision(), new FailureInWords(), new FixedRoundEndings(), new ReplayMarks(new ReplayMarkBus()), statuses: $statuses);
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);
        $this->live = new PublishedLiveEvents();

        $this->updates = new BoardWatcherUpdates(new LiveBoardHeadline($pages, $twig, $this->live, new LockFactory(new InMemoryStore()), new ArrayAdapter(), new BufferingLogger()));
    }

    private function switchIn(int $event, string $column): string
    {
        $pushed = new Crawler($this->live->events[$event]->turboStream)->filter(sprintf('turbo-stream[target="switch-%s"] template', $column));

        return trim((string) preg_replace('/\s+/', ' ', strip_tags($pushed->html())));
    }
}
