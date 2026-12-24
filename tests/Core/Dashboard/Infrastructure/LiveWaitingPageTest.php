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
use Intakt\Core\Dashboard\Infrastructure\LedgerHandedOverTasks;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\Infrastructure\LiveWaitingPage;
use Intakt\Core\Dashboard\Infrastructure\ReplayMarks;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Dashboard\Infrastructure\WaitingPageReading;
use Intakt\Core\Dashboard\UseCase\PublishWaitingPage\PublishWaitingPage;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Maintainer\Contract\AdvisoryAlerts;
use Intakt\Core\Maintainer\Contract\StalledBlockers;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Support\FixedRoundEndings;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\ReplayMarkBus;
use Intakt\Tests\Support\StoredSerializerFactory;
use Intakt\Tests\Support\UnpricedRoundCosts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Twig\Environment;

#[CoversClass(LiveWaitingPage::class)]
#[CoversClass(PublishWaitingPage::class)]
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

    private DashboardLedger $ledger;

    /** @var list<object> */
    private array $handedOn = [];

    private bool $queueTakesMessages = true;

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

        $this->assertOnlyLogged('The Waiting on you page was not published.');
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
        $failed = false;
        $failingOnce = self::createStub(LiveUpdates::class);
        $failingOnce->method('publish')->willReturnCallback(function (LiveEvent $event) use (&$failed, $secondWorker): bool {
            if ($failed) {
                return $this->live->publish($event);
            }

            $failed = true;
            $this->waiting = [$this->noticeOf('main')];
            $secondWorker->publishTheWaitingPage();

            throw new RuntimeException('The first render failed.');
        });

        $this->pageOn($failingOnce)->publishTheWaitingPage();

        self::assertSame([1], $this->waitingItemsOfEachPush());
        $this->assertOnlyLogged('The Waiting on you page was not published.');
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

        self::assertSame([0, 1], $this->waitingItemsOfEachPush());
    }

    // Both rows come after the holder's read took its rows, so only the read after the mark can show them.
    public function testARoundThatStartsAndAJudgesCallThatArrivesDuringTheReadAreBothInTheLastPagePublished(): void
    {
        $this->ledger->startRoundOf('feat/a', 'round-a', 1);
        $secondWorker = $this->pageOn($this->live);
        $this->ledger->afterTheNextReadOfKinds(static function (DashboardLedger $ledger) use ($secondWorker): void {
            $ledger->startRoundOf('feat/b', 'round-b', 1);
            $secondWorker->publishTheWaitingPage();
            $ledger->judgeRound('round-a');
            $secondWorker->publishTheWaitingPage();
        });

        $this->pageOn($this->live)->publishTheWaitingPage();

        self::assertSame([['feat/a of alpha is in review, round 1'], ['feat/b of alpha is in review, round 1']], $this->meanwhileLinesOfEachPush());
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
        $this->assertOnlyLogged('The mark of an out-of-date Waiting on you page could not be deleted.');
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
        $clock = $this->clockPausing(static function () use (&$pauses, $holder): void {
            if (1 === ++$pauses) {
                $holder->resume();
            }
        });

        $this->pageOn($this->live, $clock)->publishTheWaitingPage();

        self::assertTrue($holder->isTerminated());
        self::assertSame(1, $pauses);
        self::assertSame([0, 1], $this->waitingItemsOfEachPush());
        $this->assertOnlyLogged('The mark of an out-of-date Waiting on you page could not be saved.');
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
        $this->assertOnlyLogged('The mark of an out-of-date Waiting on you page could not be saved.');
    }

    public function testAHolderThatLetsGoDuringTheLastPauseHandsItsLockOn(): void
    {
        $this->marks->saves = false;
        $held = $this->locks->createLock('dashboard-waiting-page');
        self::assertTrue($held->acquire(false));
        $pauses = 0;
        $clock = $this->clockPausing(static function () use (&$pauses, $held): void {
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
        $this->assertOnlyLogged('The mark of an out-of-date Waiting on you page could not be saved.');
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
        $this->assertOnlyLogged('The mark of an out-of-date Waiting on you page could not be saved.');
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
        $this->assertOnlyLogged('The mark of an out-of-date Waiting on you page could not be saved.');
    }

    public function testACallerWhosePageKeepsChangingHandsTheRestOnAfterThreePushes(): void
    {
        $this->pageOn($this->changingDuringPushes(70))->publishTheWaitingPage();

        self::assertCount(3, $this->live->events);
        self::assertEquals([new PublishWaitingPage()], $this->handedOn);
        self::assertTrue($this->marks->hasItem('waiting-page-out-of-date'));
        self::assertSame([], $this->logged());
    }

    public function testTheHandOffsTurnPublishesTheLastChange(): void
    {
        $page = $this->pageOn($this->changingDuringPushes(3));
        $page->publishTheWaitingPage();
        $page->publishTheWaitingPage();

        self::assertSame([0, 1, 2, 3], $this->waitingItemsOfEachPush());
        self::assertCount(1, $this->handedOn);
    }

    public function testAHandOffTheQueueDoesNotTakeIsLoggedOnceAndEndsThePublishing(): void
    {
        $this->queueTakesMessages = false;

        $this->pageOn($this->changingDuringPushes(70))->publishTheWaitingPage();

        self::assertCount(3, $this->live->events);
        $this->assertOnlyLogged('The Waiting on you page was not published.');
    }

    protected function setUp(): void
    {
        $this->live = new PublishedLiveEvents();
        $this->log = new BufferingLogger();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->marks = new SteppedMarks();
        $this->ledger = new DashboardLedger();
    }

    private function changingDuringPushes(int $changes): LiveUpdates
    {
        $secondWorker = $this->pageOn($this->live);
        $changing = self::createStub(LiveUpdates::class);
        $changing->method('publish')->willReturnCallback(function (LiveEvent $event) use (&$changes, $secondWorker): bool {
            $delivered = $this->live->publish($event);
            if (0 < $changes--) {
                $this->waiting[] = $this->noticeOf('account-'.$changes);
                $secondWorker->publishTheWaitingPage();
            }

            return $delivered;
        });

        return $changing;
    }

    private function noticeOf(string $account): OutageNotice
    {
        return new OutageNotice(new Account(Provider::ClaudeCode, $account), new DateTimeImmutable('2026-11-02T08:00:00+00:00'), new DateTimeImmutable('2026-11-02T11:00:00+00:00'));
    }

    /** @param Closure(): void $onPause */
    private function clockPausing(Closure $onPause): ClockInterface
    {
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-11-02T12:00:00+00:00'));
        $clock->method('sleep')->willReturnCallback($onPause);

        return $clock;
    }

    private function assertOnlyLogged(string $warning): void
    {
        self::assertSame([['warning', $warning]], $this->logged());
    }

    /** @return list<int> */
    private function waitingItemsOfEachPush(): array
    {
        return array_map(static fn (LiveEvent $event): int => new Crawler($event->turboStream)->filter('.wait-item')->count(), $this->live->events);
    }

    /** @return list<list<string>> */
    private function meanwhileLinesOfEachPush(): array
    {
        return array_map(static fn (LiveEvent $event): array => new Crawler($event->turboStream)->filter('turbo-stream[target="waiting-side"] template li a')->each(static fn (Crawler $line): string => $line->text()), $this->live->events);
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
        $commands = self::createStub(MessageBusInterface::class);
        $commands->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->handedOn[] = $message;

            return $this->queueTakesMessages ? new Envelope($message) : throw new RuntimeException('The queue is down.');
        });
        $pages = new LedgerReviewPages($clock, $this->ledger, new RoundPayloads(new LedgerPayloads(StoredSerializerFactory::create())), new UnpricedRoundCosts(), new ChangeDecision(), new FailureInWords(), new FixedRoundEndings(), new ReplayMarks(new ReplayMarkBus()));

        return new LiveWaitingPage(new WaitingPageReading($notices, new LedgerHandedOverTasks($this->ledger), $pages, $clock, [], self::createStub(StalledBlockers::class), self::createStub(AdvisoryAlerts::class)), $twig, $live, $this->locks, $clock, $this->log, $this->marks, $commands);
    }
}
