<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Budget\Contract\OwnerNotices;
use Intakt\Core\Budget\Contract\OwnerNoticesOfTheDay;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\MeanwhileLine;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\WaitingPage;
use Intakt\Core\Dashboard\Infrastructure\BoardCardRows;
use Intakt\Core\Dashboard\Infrastructure\LedgerHandedOverTasks;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\Infrastructure\ReplayMarks;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Dashboard\Infrastructure\WaitingPageReading;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Maintainer\Contract\AdvisoryAlerts;
use Intakt\Core\Maintainer\Contract\StalledBlockers;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\RoundEnding;
use Intakt\Core\Review\Contract\RoundEndingLookup;
use Intakt\Core\Review\Contract\RoundEndings;
use Intakt\Core\Review\Contract\RoundEnds;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Support\ReplayMarkBus;
use Intakt\Tests\Support\StoredSerializerFactory;
use Intakt\Tests\Support\UnpricedRoundCosts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(WaitingPageReading::class)]
#[CoversClass(LedgerReviewPages::class)]
#[UsesClass(BoardCardRows::class)]
#[UsesClass(LedgerRounds::class)]
#[UsesClass(Board::class)]
#[UsesClass(Review::class)]
#[UsesClass(MeanwhileLine::class)]
#[UsesClass(WaitingPage::class)]
final class WaitingPageReadingTest extends TestCase
{
    private const string PULL_REQUEST = 'https://github.com/acme/shop/pull/7';

    private DashboardLedger $ledger;

    private CountedLatestStatus $statuses;

    private ReplayMarkBus $marks;

    public function testTheMeanwhileLinesAskForNoStatusAndNoReplayMarkWhileTheBoardOnTheSamePagesStillAsksForBoth(): void
    {
        $this->ledger->startRoundOf('feat/a', 'round-a', 1);
        $this->ledger->startRoundOf('feat/b', 'round-b', 1);
        $this->ledger->judgeRound('round-b');
        $pages = $this->pages();

        $lines = $this->readingOf($pages)->read()->meanwhile;

        self::assertSame([['feat/a of alpha is in review, round 1', 'round-a']], $this->textsAndLinksOf($lines));
        self::assertSame([[], []], [$this->statuses->takeAsked(), $this->marks->roundsAsked()]);

        $read = $pages->cardRead();
        $read->shownWith(array_merge([], ...array_map($read->board()->cardsIn(...), BoardColumn::cases())));

        self::assertSame([['round-a', 'round-b'], ['round-a', 'round-b']], [$this->statuses->takeAsked(), $this->marks->roundsAsked()]);
    }

    /**
     * @param Closure(DashboardLedger): void $record
     * @param list<array{string, string}>    $expected
     */
    #[DataProvider('recordedReviews')]
    public function testTheMeanwhileLinesAreThoseOfTheBoardsRunningReviews(Closure $record, array $expected): void
    {
        $record($this->ledger);
        $pages = $this->pages();

        $lines = $this->readingOf($pages)->read()->meanwhile;

        self::assertSame($expected, $this->textsAndLinksOf($lines));
        self::assertEquals(array_map(MeanwhileLine::ofReview(...), $pages->statusBoardOf($this->ledger->readInOrder())->runningReviews()), $lines);
    }

    /**
     * @return iterable<string, array{Closure(DashboardLedger): void, list<array{string, string}>}>
     */
    public static function recordedReviews(): iterable
    {
        yield 'an empty list' => [static function (DashboardLedger $ledger): void {
        }, []];

        yield 'a running review of a closed pull request' => [static function (DashboardLedger $ledger): void {
            $ledger->startRoundOf(self::PULL_REQUEST, 'round-1', 1);
            $ledger->forgetHead('alpha', self::PULL_REQUEST, 'a');
        }, [[self::PULL_REQUEST.' of alpha is in review, round 1', 'round-1']]];

        yield 'a running review of a reopened pull request' => [static function (DashboardLedger $ledger): void {
            $ledger->startRoundOf(self::PULL_REQUEST, 'round-1', 1);
            $ledger->forgetHead('alpha', self::PULL_REQUEST, 'a');
            $ledger->append(new LedgerEvent(LedgerEventKind::HeadReopened, json_encode(['project' => 'alpha', 'change' => self::PULL_REQUEST, 'head' => 'a'], JSON_THROW_ON_ERROR)));
        }, [[self::PULL_REQUEST.' of alpha is in review, round 1', 'round-1']]];

        yield 'two spellings of one pull request in one numbering' => [static function (DashboardLedger $ledger): void {
            $ledger->startRoundOf('https://GitHub.com/Acme/Shop/pull/7', 'round-1', 1);
            $ledger->judgeRound('round-1');
            $ledger->startRoundOf(self::PULL_REQUEST, 'round-2', 2);
        }, [['https://GitHub.com/Acme/Shop/pull/7 of alpha is in review, round 2', 'round-2']]];

        yield 'two spellings of one pull request numbered apart' => [static function (DashboardLedger $ledger): void {
            $ledger->startRoundOf('https://GitHub.com/Acme/Shop/pull/7', 'round-apart', 1);
            $ledger->startRoundOf(self::PULL_REQUEST, 'round-1', 1);
        }, [[self::PULL_REQUEST.' of alpha is in review, round 1', 'round-1'], ['https://GitHub.com/Acme/Shop/pull/7 of alpha is in review, round 1', 'round-apart']]];

        yield 'several projects, the longest running first' => [static function (DashboardLedger $ledger): void {
            $ledger->startRoundOfProjectAt('feat/a', 'alpha', new DateTimeImmutable('2026-10-28T10:30:00+00:00'));
            $ledger->startRoundOfProjectAt('feat/a', 'beta', new DateTimeImmutable('2026-10-28T10:00:00+00:00'));
            $ledger->startRoundOfProjectAt('feat/c', 'gamma', new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        }, [['feat/a of beta is in review, round 1', 'round-beta-feat/a'], ['feat/a of alpha is in review, round 1', 'round-alpha-feat/a'], ['feat/c of gamma is in review, round 1', 'round-gamma-feat/c']]];

        yield 'an old round without a number' => [static function (DashboardLedger $ledger): void {
            $ledger->startRound('round-old', 'alpha');
        }, [['A change of alpha is in review, round 1', 'round-old']]];

        yield 'equal start times' => [static function (DashboardLedger $ledger): void {
            $ledger->startRoundOf('feat/a', 'round-a', 1);
            $ledger->startRoundOf('feat/b', 'round-b', 1);
            $ledger->startRoundOf('feat/c', 'round-c', 1);
        }, [['feat/c of alpha is in review, round 1', 'round-c'], ['feat/b of alpha is in review, round 1', 'round-b'], ['feat/a of alpha is in review, round 1', 'round-a']]];

        yield 'a queued round and a task being built' => [static function (DashboardLedger $ledger): void {
            $ledger->startRoundOf('feat/a', 'round-a', 1);
            $ledger->queueRoundOf('alpha', 'feat/b', 'b');
            $ledger->passBuildStep('alpha', '12', 'task');
        }, [['feat/a of alpha is in review, round 1', 'round-a']]];

        yield 'rounds that ended without a judge\'s call' => [static function (DashboardLedger $ledger): void {
            $ledger->startRoundOf('feat/a', 'round-timed-out', 1);
            $ledger->startRoundOf('feat/b', 'round-judging-failed', 1);
            $ledger->startRoundOf('feat/c', 'round-c', 1);
        }, [['feat/c of alpha is in review, round 1', 'round-c']]];

        yield 'a judged latest round after an unjudged one' => [static function (DashboardLedger $ledger): void {
            $ledger->startRoundOf('feat/a', 'round-1', 1);
            $ledger->startRoundOf('feat/a', 'round-2', 2);
            $ledger->judgeRound('round-2');
        }, []];

        yield 'a running latest round after a judged one' => [static function (DashboardLedger $ledger): void {
            $ledger->startRoundOf('feat/a', 'round-1', 1);
            $ledger->judgeRound('round-1');
            $ledger->startRoundOf('feat/a', 'round-2', 2);
        }, [['feat/a of alpha is in review, round 2', 'round-2']]];

        yield 'a replayed demo, worded like a live review' => [static function (DashboardLedger $ledger): void {
            $ledger->startReplayedRoundOf('feat/demo', 'round-replayed', 4.0);
        }, [['feat/demo of alpha is in review, round 1', 'round-replayed']]];
    }

    protected function setUp(): void
    {
        $this->ledger = new DashboardLedger();
        $this->statuses = new CountedLatestStatus(ReviewStatus::WaitingOnYou);
        $this->marks = new ReplayMarkBus(stored: ['round-replayed' => ReplayMark::Replay]);
    }

    private function pages(): LedgerReviewPages
    {
        return new LedgerReviewPages(new MockClock('2026-10-28 12:30:00 UTC'), $this->ledger, new RoundPayloads(new LedgerPayloads(StoredSerializerFactory::create())), new UnpricedRoundCosts(), new ChangeDecision(), new FailureInWords(), $this->endings(), new ReplayMarks($this->marks), statuses: $this->statuses);
    }

    private function readingOf(LedgerReviewPages $pages): WaitingPageReading
    {
        $notices = self::createStub(OwnerNotices::class);
        $notices->method('waitingAndEndedOnTheDayOf')->willReturn(new OwnerNoticesOfTheDay([], []));

        return new WaitingPageReading($notices, new LedgerHandedOverTasks($this->ledger), $pages, new MockClock('2026-10-28 12:30:00 UTC'), [], self::createStub(StalledBlockers::class), self::createStub(AdvisoryAlerts::class));
    }

    /**
     * @param list<MeanwhileLine> $lines
     *
     * @return list<array{string, string}>
     */
    private function textsAndLinksOf(array $lines): array
    {
        return array_map(static fn (MeanwhileLine $line): array => [$line->text, $line->round], $lines);
    }

    private function endings(): RoundEndings
    {
        $lookup = self::createStub(RoundEndingLookup::class);
        $lookup->method('ofUnjudged')->willReturnCallback(static fn (string $round): ?RoundEnding => match ($round) {
            'round-timed-out' => new RoundEnding(RoundEnds::NoOutcomeInTime, 'No outcome in time.'),
            'round-judging-failed' => new RoundEnding(RoundEnds::JudgingFailed, 'The judging failed.'),
            default => null,
        });
        $endings = self::createStub(RoundEndings::class);
        $endings->method('lookup')->willReturn($lookup);

        return $endings;
    }
}
