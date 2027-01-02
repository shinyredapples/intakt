<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Contract\LiveUpdates;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewTrends;
use Intakt\Core\Dashboard\Domain\TrendsReading;
use Intakt\Core\Dashboard\Domain\UpNext;
use Intakt\Core\Dashboard\Infrastructure\LedgerQueuedRounds;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\Infrastructure\LedgerTrends;
use Intakt\Core\Dashboard\Infrastructure\LiveTrends;
use Intakt\Core\Dashboard\Infrastructure\PublishedBench;
use Intakt\Core\Dashboard\Infrastructure\ReplayMarks;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Support\FixedRoundEndings;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\ReplayMarkBus;
use Intakt\Tests\Support\StoredSerializerFactory;
use Intakt\Tests\Support\UnpricedRoundCosts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

#[CoversClass(LiveTrends::class)]
#[CoversClass(LedgerTrends::class)]
#[CoversClass(TrendsReading::class)]
#[UsesClass(LedgerReviewPages::class)]
#[UsesClass(LedgerRounds::class)]
#[UsesClass(LedgerQueuedRounds::class)]
#[UsesClass(RoundPayloads::class)]
#[UsesClass(ReplayMarks::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(PublishedBench::class)]
#[UsesClass(ReviewTrends::class)]
#[UsesClass(Board::class)]
#[UsesClass(UpNext::class)]
#[UsesClass(LiveEvent::class)]
final class LiveTrendsTest extends KernelTestCase
{
    private BufferingLogger $log;

    private InMemoryStore $locks;

    public function testTheTrendsArePushedOnTheShellTopicWithBothWaysOfCountingTheDemoAndUpNext(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRound('r-1', 'alpha');
        $live = new PublishedLiveEvents();

        $this->trendsOn($ledger, $live)->publishTheTrends();

        self::assertCount(1, $live->events);
        self::assertSame(DashboardTopics::SHELL, $live->events[0]->topic);
        self::assertSame(['trends-with-demo', 'trends-without-demo', 'up-next'], $this->targetsOf($live->events[0]));
    }

    public function testEveryPushedTargetIsMorphedSoAFocusedLinkKeepsItsNode(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRound('r-1', 'alpha');
        $live = new PublishedLiveEvents();

        $this->trendsOn($ledger, $live)->publishTheTrends();

        self::assertCount(0, new Crawler($live->events[0]->turboStream)->filter('turbo-stream:not([action="replace"][method="morph"])'));
    }

    // The empty state's form carries a token, which a worker without a session cannot make, so a push links to the setup step instead.
    public function testBeforeAnyReviewTheEmptyStateIsPushedWithTheSetupLinkAndNoFormToken(): void
    {
        $live = new PublishedLiveEvents();

        $this->trendsOn(new DashboardLedger(), $live)->publishLatest(Uuid::v7());

        self::assertSame(['trends-with-demo', 'trends-without-demo', 'up-next'], $this->targetsOf($live->events[0]));
        self::assertStringNotContainsString('_token', $live->events[0]->turboStream);
        self::assertCount(2, new Crawler($live->events[0]->turboStream)->filter('.empty a.btn.primary[href*="step=5"]'));
    }

    public function testAJudgedRoundPushesItsPassInTheTiles(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRound('r-1', 'alpha');
        $ledger->startRound('r-2', 'alpha');
        $ledger->judgeRound('r-1');
        $live = new PublishedLiveEvents();

        $this->trendsOn($ledger, $live)->publishLatest(Uuid::v7());

        self::assertSame('2', new Crawler($live->events[0]->turboStream)->filter('#trends-with-demo .tile[data-tile="passes"] dd')->first()->text());
    }

    public function testFiguresReadBeforeAnotherRoundStartedAreNeverTheLastPushed(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRound('r-1', 'alpha');
        $live = new PublishedLiveEvents();
        $meanwhile = new PublishingMeanwhile($live, static function () use ($ledger): void {
            $ledger->startRound('r-2', 'beta');
        });

        $this->trendsOn($ledger, $meanwhile)->publishLatest(Uuid::v7());

        self::assertCount(2, $live->events);
        self::assertSame('2', new Crawler($live->events[1]->turboStream)->filter('#trends-with-demo .tile[data-tile="passes"] dd')->first()->text());
    }

    public function testAnUnchangedLedgerIsPushedOnceForOneTrigger(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRound('r-1', 'alpha');
        $live = new PublishedLiveEvents();

        $this->trendsOn($ledger, $live)->publishLatest(Uuid::v7());

        self::assertCount(1, $live->events);
    }

    public function testAWorkerThatFindsTheLockTakenPushesNothingAndLeavesTheNewerFiguresToTheHolder(): void
    {
        $held = new LockFactory($this->locks)->createLock('dashboard-trends');
        self::assertTrue($held->acquire());
        $live = new PublishedLiveEvents();

        $this->trendsOn(new DashboardLedger(), $live)->publishTheTrends();

        self::assertSame([], $live->events);
        $held->release();
    }

    // Forced in this order, because repeated runs cannot show that a trigger arriving during the holder's failing read is published by the holder's second read.
    public function testATriggerDuringAFailedReadIsPublishedByTheHoldersSecondRead(): void
    {
        $inner = new DashboardLedger();
        $inner->startRound('r-1', 'alpha');
        $live = new PublishedLiveEvents();
        $second = null;
        $ledger = new LedgerFailingOnce($inner, static function () use ($inner, &$second): void {
            $inner->startRound('r-2', 'beta');
            self::assertInstanceOf(LiveTrends::class, $second);
            $second->publishLatest(Uuid::v7());
        });
        $second = $this->trendsOn($inner, $live);

        $this->trendsOn($ledger, $live)->publishLatest(Uuid::v7());

        self::assertCount(1, $live->events);
        self::assertSame('2', new Crawler($live->events[0]->turboStream)->filter('#trends-with-demo .tile[data-tile="passes"] dd')->first()->text());
        $logs = $this->logged();
        self::assertCount(1, $logs);
        self::assertSame(['warning', 'The trends were not published.'], [$logs[0][0], $logs[0][1]]);
    }

    public function testALedgerThatStaysUnreadableIsReadTwiceAndTheFirstFailureIsLogged(): void
    {
        $reads = 0;
        $failing = static function () use (&$reads): never {
            ++$reads;

            throw new RuntimeException('Failed read '.$reads.'.');
        };
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKinds')->willReturnCallback($failing);
        $ledger->method('readOfKind')->willReturnCallback($failing);

        $this->trendsOn($ledger, new PublishedLiveEvents())->publishTheTrends();

        self::assertSame(2, $reads);
        $logs = $this->logged();
        self::assertCount(1, $logs);
        $logged = $logs[0][2]['exception'] ?? null;
        self::assertInstanceOf(RuntimeException::class, $logged);
        self::assertSame('Failed read 1.', $logged->getMessage());
    }

    public function testALedgerThatCannotBeReadIsLoggedWithTheRoundAndNotThrown(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKinds')->willThrowException(new RuntimeException('The ledger is gone.'));
        $round = Uuid::v7();

        $this->trendsOn($ledger, new PublishedLiveEvents())->publishLatest($round);

        $logs = $this->logged();
        self::assertCount(1, $logs);
        self::assertSame(['warning', 'The trends were not published.', $round->toRfc4122()], [$logs[0][0], $logs[0][1], $logs[0][2]['round'] ?? null]);
    }

    public function testALedgerThatCannotBeReadDuringAReplayIsLoggedWithoutARoundAndNotThrown(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKinds')->willThrowException(new RuntimeException('The ledger is gone.'));

        $this->trendsOn($ledger, new PublishedLiveEvents())->publishTheTrends();

        $logs = $this->logged();
        self::assertCount(1, $logs);
        self::assertSame(['warning', 'The trends were not published.', false], [$logs[0][0], $logs[0][1], array_key_exists('round', $logs[0][2])]);
    }

    // On one service instance, because the board must still place its cards by the status after Trends was read without it.
    public function testTheTrendsAskForNoStatusAndTheBoardOnTheSamePagesStillDoes(): void
    {
        $ledger = $this->ledgerWithEveryStageOfAReview();
        $statuses = new CountedLatestStatus(ReviewStatus::WithBuilder);
        $pages = $this->pagesOn($ledger, $statuses);
        $before = $pages->statusBoardOf($ledger->readInOrder());
        $askedByTheBoard = $statuses->takeAsked();

        $this->trendsOf($ledger, $pages, new PublishedLiveEvents())->publishTheTrends();

        self::assertSame([], $statuses->takeAsked());
        self::assertSame([], $this->logged());
        self::assertEqualsCanonicalizing(['judged', 'demo', 'starting', 'active'], $askedByTheBoard);
        self::assertEquals($before->cardsIn(BoardColumn::InReview), $pages->statusBoardOf($ledger->readInOrder())->cardsIn(BoardColumn::InReview));
        self::assertSame($askedByTheBoard, $statuses->takeAsked());
        self::assertNotNull($pages->reviewOf('judged'));
        self::assertSame(['judged'], $statuses->takeAsked());
    }

    public function testTheTrendsReadTheSameFiguresAndUpNextAsFromReviewsWithTheirStatus(): void
    {
        $ledger = $this->ledgerWithEveryStageOfAReview();
        $pages = $this->pagesOn($ledger, new CountedLatestStatus(ReviewStatus::WithBuilder));
        $reviews = [];
        foreach (['judged', 'demo', 'starting', 'active'] as $round) {
            $review = $pages->reviewOf($round);
            self::assertNotNull($review);
            $reviews[] = $review;
        }

        $withStatus = new TrendsReading(
            array_merge([], ...array_map(static fn (Review $review): array => $review->rounds, $reviews)),
            new Board(new MockClock('2026-12-22 12:00:00')->now(), $reviews)->upNext($this->queuedRounds()->in($ledger->readInOrder())),
            null,
        );

        $read = $this->trendsReadBy($ledger, $pages);

        self::assertCount(4, $read->rounds);
        self::assertEquals($withStatus, $read);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new BufferingLogger();
        $this->locks = new InMemoryStore();
    }

    private function trendsOn(Ledger $ledger, LiveUpdates $live): LiveTrends
    {
        return $this->trendsOf($ledger, $this->pagesOn($ledger, new CountedLatestStatus(ReviewStatus::InReview)), $live);
    }

    /**
     * @return list<string>
     */
    private function targetsOf(LiveEvent $event): array
    {
        return new Crawler($event->turboStream)->filter('turbo-stream')->each(static fn (Crawler $stream): string => (string) $stream->attr('target'));
    }

    /**
     * @return list<array{0: mixed, 1: mixed, 2: array<array-key, mixed>}>
     */
    private function logged(): array
    {
        return array_values(array_map(static fn (mixed $record): array => is_array($record) ? [$record[0] ?? null, $record[1] ?? null, is_array($record[2] ?? null) ? $record[2] : []] : [null, null, []], $this->log->cleanLogs()));
    }

    // Every stage at once, because each reaches Trends or Up next another way: judged, replayed, only started, with a reviewer at work, and queued by the watcher.
    private function ledgerWithEveryStageOfAReview(): DashboardLedger
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('1', 'judged', 1);
        $ledger->judgeRound('judged');
        $ledger->startRoundOf('2', 'demo', 1);
        $ledger->judgeRound('demo');
        $ledger->startRoundOf('3', 'starting', 1);
        $ledger->startRoundOf('4', 'active', 1);
        $ledger->startReviewer('active', 'correctness');
        $ledger->queueRoundOf('alpha', '5', 'a');

        return $ledger;
    }

    private function pagesOn(Ledger $ledger, LatestRoundStatus $statuses): LedgerReviewPages
    {
        $marks = new ReplayMarkBus();
        $marks->store('demo', ReplayMark::Replay);

        return new LedgerReviewPages(new MockClock('2026-12-22 12:00:00'), $ledger, $this->payloads(), new UnpricedRoundCosts(), new ChangeDecision(), new FailureInWords(), new FixedRoundEndings(), new ReplayMarks($marks), statuses: $statuses);
    }

    private function trendsOf(Ledger $ledger, LedgerReviewPages $pages, LiveUpdates $live): LiveTrends
    {
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);

        return new LiveTrends($this->readerOf($ledger, $pages), $twig, $live, new LockFactory($this->locks), $this->log);
    }

    private function queuedRounds(): LedgerQueuedRounds
    {
        return new LedgerQueuedRounds($this->payloads());
    }

    private function trendsReadBy(Ledger $ledger, LedgerReviewPages $pages): TrendsReading
    {
        return $this->readerOf($ledger, $pages)->read();
    }

    private function payloads(): RoundPayloads
    {
        return new RoundPayloads(new LedgerPayloads(StoredSerializerFactory::create()));
    }

    private function readerOf(Ledger $ledger, LedgerReviewPages $pages): LedgerTrends
    {
        return new LedgerTrends($ledger, $pages, $this->queuedRounds(), new PublishedBench(''), new MockClock('2026-12-22 12:00:00'));
    }
}
