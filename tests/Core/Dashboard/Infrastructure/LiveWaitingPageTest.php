<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Closure;
use DateTimeImmutable;
use Fiber;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\OutageNotice;
use Intakt\Core\Budget\Contract\OwnerNotices;
use Intakt\Core\Budget\Contract\OwnerNoticesOfTheDay;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Contract\LiveUpdates;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\Character;
use Intakt\Core\Dashboard\Domain\Elapsed;
use Intakt\Core\Dashboard\Domain\WaitingItem;
use Intakt\Core\Dashboard\Domain\WaitingPage;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\Infrastructure\LiveWaitingPage;
use Intakt\Core\Dashboard\Infrastructure\ReplayMarks;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Dashboard\Infrastructure\WaitingPageReading;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Support\FixedRoundEndings;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\ReplayMarkBus;
use Intakt\Tests\Support\StoredSerializerFactory;
use Intakt\Tests\Support\UnpricedRoundCosts;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Twig\Environment;

#[CoversClass(LiveWaitingPage::class)]
#[UsesClass(WaitingPageReading::class)]
#[UsesClass(WaitingPage::class)]
#[UsesClass(WaitingItem::class)]
#[UsesClass(Character::class)]
#[UsesClass(Elapsed::class)]
#[UsesClass(OutageNotice::class)]
#[UsesClass(OwnerNoticesOfTheDay::class)]
#[UsesClass(Account::class)]
#[UsesClass(LedgerReviewPages::class)]
#[UsesClass(LedgerRounds::class)]
#[UsesClass(RoundPayloads::class)]
#[UsesClass(ReplayMarks::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(Board::class)]
#[UsesClass(LiveEvent::class)]
final class LiveWaitingPageTest extends KernelTestCase
{
    /** @var list<OutageNotice> */
    private array $waiting = [];

    private PublishedLiveEvents $live;

    private BufferingLogger $log;

    private LockFactory $locks;

    private SteppedMarks $marks;

    public function testTheWaitingPageIsPublishedOnItsOwnTopic(): void
    {
        $this->waiting = [$this->noticeOf('main')];

        $this->pageOn($this->live)->publishTheWaitingPage();

        self::assertSame([DashboardTopics::WAITING], array_map(static fn (LiveEvent $event): string => $event->topic, $this->live->events));
    }

    public function testThePublishedPageReplacesTheHeadTheListAndThePanels(): void
    {
        $this->pageOn($this->live)->publishTheWaitingPage();

        $targets = new Crawler($this->live->events[0]->turboStream)->filter('turbo-stream[action="replace"][method="morph"]')
            ->each(static fn (Crawler $stream): string => (string) $stream->attr('target'));

        self::assertSame(['waiting-head', 'waiting-list', 'waiting-side'], $targets);
    }

    public function testThePublishedListCarriesEachWaitingNotice(): void
    {
        $this->waiting = [$this->noticeOf('main'), $this->noticeOf('team')];

        $this->pageOn($this->live)->publishTheWaitingPage();

        $stream = new Crawler($this->live->events[0]->turboStream);
        self::assertCount(2, $stream->filter('turbo-stream[target="waiting-list"] template #waiting-list .wait-item'));
        self::assertSame('2 things need you', $stream->filter('turbo-stream[target="waiting-head"] template #waiting-head h1')->text());
    }

    public function testAPageThatFailsToPublishIsLoggedAsAWarningAndNeverThrown(): void
    {
        $failing = self::createStub(LiveUpdates::class);
        $failing->method('publish')->willThrowException(new RuntimeException('hub down'));

        $this->pageOn($failing)->publishTheWaitingPage();

        self::assertSame([['warning', 'The Waiting on you page was not published.']], $this->logged());
    }

    public function testAWorkerThatFindsThePageLockTakenMarksThePageOutOfDateForItsHolder(): void
    {
        $held = $this->locks->createLock('dashboard-waiting-page');
        self::assertTrue($held->acquire(false));

        $this->pageOn($this->live)->publishTheWaitingPage();

        $held->release();
        self::assertSame([], $this->live->events);
        self::assertTrue($this->marks->hasItem('waiting-page-out-of-date'));
    }

    // The holder's render fails after another worker found the lock taken, so only the mark makes the holder publish the notice opened meanwhile.
    public function testANoticeOpenedWhileTheHoldersRenderFailsIsStillPublished(): void
    {
        $secondWorker = $this->pageOn($this->live);
        $failingOnce = new class($this->live, function () use ($secondWorker): void {
            $this->waiting = [$this->noticeOf('main')];
            $secondWorker->publishTheWaitingPage();
        }) implements LiveUpdates {
            /** @param (Closure(): void)|null $meanwhile */
            public function __construct(private readonly LiveUpdates $live, private ?Closure $meanwhile)
            {
            }

            #[Override]
            public function publish(LiveEvent $event): bool
            {
                $meanwhile = $this->meanwhile;
                if (!$meanwhile instanceof Closure) {
                    return $this->live->publish($event);
                }

                $this->meanwhile = null;
                $meanwhile();

                throw new RuntimeException('The first render failed.');
            }
        };

        $this->pageOn($failingOnce)->publishTheWaitingPage();

        self::assertCount(1, $this->live->events);
        self::assertCount(1, new Crawler($this->live->events[0]->turboStream)->filter('.wait-item'));
        self::assertSame([['warning', 'The Waiting on you page was not published.']], $this->logged());
    }

    // The second worker finds the lock taken and marks the page out of date, so the holder must read again after it lets go, or the notice opened meanwhile would never reach an open page.
    public function testANoticeOpenedWhileAnotherWorkerPublishesIsInTheLastPagePublished(): void
    {
        $secondWorker = $this->pageOn($this->live);
        $live = new PublishingMeanwhile($this->live, function () use ($secondWorker): void {
            $this->waiting = [$this->noticeOf('main')];
            $secondWorker->publishTheWaitingPage();
        });

        $this->pageOn($live)->publishTheWaitingPage();

        self::assertCount(2, $this->live->events);
        self::assertCount(0, new Crawler($this->live->events[0]->turboStream)->filter('.wait-item'));
        self::assertCount(1, new Crawler($this->live->events[1]->turboStream)->filter('.wait-item'));
    }

    // The other worker shows the notice while the lock is free, so the holder's own last push no longer says what the open pages show, and the page without the notice must be pushed again.
    public function testANoticeThatEndsAfterAnotherWorkerShowedItBetweenTwoPassesIsGoneFromTheLastPagePublished(): void
    {
        $secondWorker = $this->pageOn($this->live);
        $live = new PublishingMeanwhile($this->live, function () use ($secondWorker): void {
            $this->waiting = [$this->noticeOf('main')];
            $secondWorker->publishTheWaitingPage();
            $this->marks->afterNextLook = function () use ($secondWorker): void {
                $secondWorker->publishTheWaitingPage();
                $this->marks->beforeNextDelete = function () use ($secondWorker): void {
                    $this->waiting = [];
                    $secondWorker->publishTheWaitingPage();
                };
            };
        });

        $this->pageOn($live)->publishTheWaitingPage();

        self::assertSame([0, 1, 0], $this->waitingItemsOfEachPush());
    }

    public function testAPushTheHubRefusedIsTriedAgainWhenAnotherWorkerMarkedThePageMeanwhile(): void
    {
        $secondWorker = $this->pageOn($this->live);
        $attempts = 0;
        $refusingOnce = self::createStub(LiveUpdates::class);
        $refusingOnce->method('publish')->willReturnCallback(static function () use (&$attempts, $secondWorker): bool {
            if (1 < ++$attempts) {
                return true;
            }

            $secondWorker->publishTheWaitingPage();

            return false;
        });

        $this->pageOn($refusingOnce)->publishTheWaitingPage();

        self::assertSame(2, $attempts);
    }

    public function testAMarkTheCacheCannotDeleteIsLoggedAndEndsThePublishingAfterOnePass(): void
    {
        $this->marks->save($this->marks->getItem('waiting-page-out-of-date')->set(true));
        $this->marks->deletes = false;

        $this->pageOn($this->live)->publishTheWaitingPage();

        self::assertCount(1, $this->live->events);
        self::assertLessThan(2, $this->marks->looks);
        self::assertSame([['warning', 'The mark of an out-of-date Waiting on you page could not be deleted.']], $this->logged());
    }

    public function testAWorkerWhoseMarkCannotBeSavedWaitsForTheHolderAndPublishesAfterIt(): void
    {
        $this->marks->saves = false;
        $holder = new Fiber(function (): void {
            $this->pageOn(new PublishingMeanwhile($this->live, static function (): void {
                Fiber::suspend();
            }))->publishTheWaitingPage();
        });
        $holder->start();
        $this->waiting = [$this->noticeOf('main')];
        $pauses = 0;
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-11-02T12:00:00+00:00'));
        $clock->method('sleep')->willReturnCallback(static function () use (&$pauses, $holder): void {
            if (1 === ++$pauses) {
                $holder->resume();
            }
        });

        $this->pageOn($this->live, $clock)->publishTheWaitingPage();

        self::assertTrue($holder->isTerminated());
        self::assertSame(1, $pauses);
        self::assertSame([0, 1], $this->waitingItemsOfEachPush());
        self::assertSame([['warning', 'The mark of an out-of-date Waiting on you page could not be saved.']], $this->logged());
    }

    // The holder cannot go on before this worker does, as with a hub that hangs, so the wait ends and the page goes out all the same.
    public function testAWorkerWhoseMarkCannotBeSavedPublishesWhenTheHolderNeverLetsGo(): void
    {
        $this->marks->saves = false;
        $secondWorker = $this->pageOn($this->live);
        $live = new PublishingMeanwhile($this->live, function () use ($secondWorker): void {
            $this->waiting = [$this->noticeOf('main')];
            $secondWorker->publishTheWaitingPage();
        });

        $this->pageOn($live)->publishTheWaitingPage();

        self::assertSame([0, 1], $this->waitingItemsOfEachPush());
        self::assertSame([['warning', 'The mark of an out-of-date Waiting on you page could not be saved.']], $this->logged());
    }

    public function testAHolderThatLetsGoDuringTheLastPauseHandsItsLockOn(): void
    {
        $this->marks->saves = false;
        $held = $this->locks->createLock('dashboard-waiting-page');
        self::assertTrue($held->acquire(false));
        $pauses = 0;
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-11-02T12:00:00+00:00'));
        $clock->method('sleep')->willReturnCallback(static function () use (&$pauses, $held): void {
            if (50 === ++$pauses) {
                $held->release();
            }
        });
        $free = null;
        $live = new PublishingMeanwhile($this->live, function () use (&$free): void {
            $free = $this->locks->createLock('dashboard-waiting-page')->acquire(false);
        });

        $this->pageOn($live, $clock)->publishTheWaitingPage();

        self::assertCount(1, $this->live->events);
        self::assertFalse($free);
        self::assertSame([['warning', 'The mark of an out-of-date Waiting on you page could not be saved.']], $this->logged());
    }

    public function testAChangeDuringAPushWithoutTheLockIsPushedAfterIt(): void
    {
        $this->marks->saves = false;
        self::assertTrue($this->locks->createLock('dashboard-waiting-page', 300.0, false)->acquire(false));
        $live = new PublishingMeanwhile($this->live, function (): void {
            $this->waiting = [$this->noticeOf('main')];
        });

        $this->pageOn($live)->publishTheWaitingPage();

        self::assertSame([0, 1], $this->waitingItemsOfEachPush());
        self::assertSame([['warning', 'The mark of an out-of-date Waiting on you page could not be saved.']], $this->logged());
    }

    public function testAChangedPageTheHubRefusesWithoutTheLockIsPushedAgain(): void
    {
        $this->marks->saves = false;
        self::assertTrue($this->locks->createLock('dashboard-waiting-page', 300.0, false)->acquire(false));
        $attempts = 0;
        $refusingTheSecond = self::createStub(LiveUpdates::class);
        $refusingTheSecond->method('publish')->willReturnCallback(function (LiveEvent $event) use (&$attempts): bool {
            $this->waiting = [$this->noticeOf('main')];

            return 2 !== ++$attempts && $this->live->publish($event);
        });

        $this->pageOn($refusingTheSecond)->publishTheWaitingPage();

        self::assertSame([0, 1], $this->waitingItemsOfEachPush());
        self::assertSame([['warning', 'The mark of an out-of-date Waiting on you page could not be saved.']], $this->logged());
    }

    protected function setUp(): void
    {
        $this->live = new PublishedLiveEvents();
        $this->log = new BufferingLogger();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->marks = new SteppedMarks();
    }

    private function noticeOf(string $account): OutageNotice
    {
        return new OutageNotice(new Account(Provider::ClaudeCode, $account), new DateTimeImmutable('2026-11-02T08:00:00+00:00'), new DateTimeImmutable('2026-11-02T11:00:00+00:00'));
    }

    /** @return list<int> */
    private function waitingItemsOfEachPush(): array
    {
        return array_map(static fn (LiveEvent $event): int => new Crawler($event->turboStream)->filter('.wait-item')->count(), $this->live->events);
    }

    /** @return array<array{}|array{mixed, mixed}> */
    private function logged(): array
    {
        return array_map(static fn (mixed $record): array => is_array($record) ? [$record[0] ?? null, $record[1] ?? null] : [], $this->log->cleanLogs());
    }

    private function pageOn(LiveUpdates $live, ClockInterface $clock = new MockClock('2026-11-02 12:00:00 UTC')): LiveWaitingPage
    {
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);
        $notices = self::createStub(OwnerNotices::class);
        $notices->method('waitingAndEndedOnTheDayOf')->willReturnCallback(fn (): OwnerNoticesOfTheDay => new OwnerNoticesOfTheDay($this->waiting, []));
        $pages = new LedgerReviewPages($clock, new DashboardLedger(), new RoundPayloads(new LedgerPayloads(StoredSerializerFactory::create())), new UnpricedRoundCosts(), new ChangeDecision(), new FailureInWords(), new FixedRoundEndings(), new ReplayMarks(new ReplayMarkBus()));

        return new LiveWaitingPage(new WaitingPageReading($notices, $pages, $clock, []), $twig, $live, $this->locks, $clock, $this->log, $this->marks);
    }
}
