<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\BoardPages;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Clock\ClockInterface;

// On the stored rounds a real round opening writes, diff included, because only the database's own query log shows which columns a read selects.
#[Group('persistence')]
#[CoversClass(LedgerReviewPages::class)]
#[CoversClass(LedgerRounds::class)]
#[CoversClass(Board::class)]
#[CoversClass(BoardPages::class)]
final class BoardCardsOnSqliteTest extends KernelTestCase
{
    private const string LARGE_DIFF = "diff --git a/src/Thing.php b/src/Thing.php\n@@ -1 +1,1500 @@\n";

    // Two more than Done's first page holds, so its second page has cards; the first change gets a second round started last, and one change stays in review.
    private const int JUDGED = Board::PAGE_LIMIT + 2;

    public function testTheBoardCardsReadTheirStoredRoundsWithoutTheirDiffs(): void
    {
        $this->twoRoundsOfOneChange();
        $queries = $this->queries();
        $queries->reset();

        $board = $this->pages()->cardBoard();

        self::assertSame(1, $board->countOf(BoardColumn::InReview));
        $reads = $this->storedRoundReadsIn($queries);
        self::assertCount(2, $reads);
        $this->assertOnlyReplayMarksAreRead($reads);
    }

    public function testTheLatestRoundOfABoardCardOpensItsWholeReview(): void
    {
        $this->twoRoundsOfOneChange();
        $card = $this->pages()->cardBoard()->cardsIn(BoardColumn::InReview)[0];

        $review = $this->pages()->reviewOf($card->latest()->round);

        self::assertSame($this->roundsOf($card), $this->roundsOf($review));
    }

    public function testACrowdedBoardCountsEveryReviewWhileShowingOnlyEachColumnsFirstPage(): void
    {
        $this->aCrowdedBoard();

        $board = $this->pages()->cardBoard();

        self::assertSame([self::JUDGED, 1], [$board->countOf(BoardColumn::Done), $board->countOf(BoardColumn::InReview)]);
        self::assertSame([Board::PAGE_LIMIT, 1], [count($board->cardsIn(BoardColumn::Done)), count($board->cardsIn(BoardColumn::InReview))]);
    }

    public function testACrowdedColumnShowsTheNewestCardsByTheirLatestRoundAsTheWholeBoardOrdersThem(): void
    {
        $changes = $this->aCrowdedBoard();

        $shown = $this->latestRoundsIn($this->pages()->cardBoard(), BoardColumn::Done);

        self::assertSame(array_slice($this->latestRoundsIn($this->pages()->board(), BoardColumn::Done), 0, Board::PAGE_LIMIT), $shown);
        self::assertSame($changes['second'], $shown[0]);
    }

    public function testACrowdedBoardReadsTheReplayMarksOfItsShownCardsOnlyAndNoDiff(): void
    {
        $this->aCrowdedBoard();
        $queries = $this->queries();
        $queries->reset();

        $board = $this->pages()->cardBoard();

        $shownRounds = array_sum(array_map(static fn (Review $card): int => count($card->rounds), [...$board->cardsIn(BoardColumn::Done), ...$board->cardsIn(BoardColumn::InReview)]));
        // Fourteen of the sixteen rounds, because the two Done cards past the first page must stay unmarked.
        self::assertSame(Board::PAGE_LIMIT + 2, $shownRounds);
        $reads = $this->storedRoundReadsIn($queries);
        self::assertCount($shownRounds, $reads);
        $this->assertOnlyReplayMarksAreRead($reads);
    }

    public function testWorkingNowListsEveryReviewInProgressWhileOnlyTheShownCardsReadTheirReplayMarks(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        foreach (range(1, Board::PAGE_LIMIT + 1) as $change) {
            $this->startedLater($fixture, $change, '+a line of the change under review');
        }
        // The board reads at the fixture's time, so every round is still running.
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt($fixture->clock->now()->format('c'));
        $queries = $this->queries();
        $queries->reset();

        $board = $this->pages()->cardBoard();

        self::assertCount(Board::PAGE_LIMIT + 1, $board->workingNow());
        self::assertCount(Board::PAGE_LIMIT, $board->cardsIn(BoardColumn::InReview));
        $reads = $this->storedRoundReadsIn($queries);
        self::assertCount(Board::PAGE_LIMIT, $reads);
        $this->assertOnlyReplayMarksAreRead($reads);
    }

    public function testTheNextPageOfACrowdedColumnShowsItsOldestCardWhichOpensItsReview(): void
    {
        $changes = $this->aCrowdedBoard();
        $pages = $this->pages();

        $board = $pages->cardBoardOf(self::getContainer()->get(Ledger::class)->readInOrder(), new BoardPages(
            column: BoardColumn::Done,
            pages: 2,
        ));

        $done = $board->cardsIn(BoardColumn::Done);
        self::assertSame([self::JUDGED, self::JUDGED], [count($done), $board->countOf(BoardColumn::Done)]);
        $last = array_last($done);
        self::assertInstanceOf(Review::class, $last);
        $oldest = $last->latest()->round;
        self::assertSame($changes['oldest'], $oldest);
        self::assertSame([$oldest], $this->roundsOf($pages->reviewOf($oldest)));
    }

    public function testAPageDeepInACrowdedColumnMarksOnlyItsWindowOfCardsWhateverPageItAsksFor(): void
    {
        $this->aCrowdedBoard();
        $queries = $this->queries();
        $queries->reset();

        // Pages of one card, so the window of ten pages is smaller than the column; six digits ask for far more pages than it has.
        $board = $this->pages()->cardBoardOf(self::getContainer()->get(Ledger::class)->readInOrder(), new BoardPages(
            limit: 1,
            column: BoardColumn::Done,
            pages: 999999,
        ));

        $done = $board->cardsIn(BoardColumn::Done);
        // The project's own first page adds the newest card, because the filter shows it when the project is chosen.
        self::assertSame([BoardPages::WINDOW + 1, self::JUDGED, self::JUDGED - BoardPages::WINDOW, 0], [count($done), $board->countOf(BoardColumn::Done), $board->skippedIn(BoardColumn::Done, null), $board->leftIn(BoardColumn::Done, null)]);
        $shownRounds = array_sum(array_map(static fn (Review $card): int => count($card->rounds), [...$done, ...$board->cardsIn(BoardColumn::InReview)]));
        $reads = $this->storedRoundReadsIn($queries);
        self::assertCount($shownRounds, $reads);
        $this->assertOnlyReplayMarksAreRead($reads);
    }

    private function twoRoundsOfOneChange(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $diff = $this->largeDiff();
        $fixture->startWithDiffAtHead(RoundFixture::CHANGE, str_repeat('a', 40), $diff);
        $fixture->startWithDiffAtHead(RoundFixture::CHANGE, str_repeat('b', 40), $diff);
    }

    // Each round starts a minute after the last, so the order by latest round start is the only order that puts the first change on top.
    /**
     * @return array{second: string, oldest: string}
     */
    private function aCrowdedBoard(): array
    {
        $fixture = new RoundFixture(self::getContainer());
        $diff = $this->largeDiff();
        $rounds = [];

        foreach (range(1, self::JUDGED + 1) as $change) {
            $rounds[$change] = $this->startedLater($fixture, $change, $diff);
        }

        foreach (array_slice($rounds, 0, self::JUDGED) as $round) {
            $this->judge($round);
        }

        $second = $this->startedLater($fixture, 1, $diff);
        $this->judge($second);

        return ['second' => $second, 'oldest' => $rounds[2]];
    }

    private function startedLater(RoundFixture $fixture, int $change, string $diff): string
    {
        $fixture->clock->sleep(60);

        return $fixture->startWithDiffAtHead('feat/change-'.$change, hash('sha1', $fixture->clock->now()->format('c')), $diff);
    }

    private function judge(string $round): void
    {
        $payload = ['round' => $round, 'act' => [], 'follow_ups' => [], 'findings' => [], 'dropped' => [], 'fallback' => false];
        self::assertTrue(self::getContainer()->get(Ledger::class)->append(new LedgerEvent(LedgerEventKind::JudgeDone, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
    }

    // Under 64 KiB, because the group also runs on MySQL and MariaDB, whose TEXT column holds no more.
    private function largeDiff(): string
    {
        return self::LARGE_DIFF.str_repeat("+a line of the change under review\n", 1500);
    }

    /**
     * @return list<string>
     */
    private function latestRoundsIn(Board $board, BoardColumn $column): array
    {
        return array_map(static fn (Review $card): string => $card->latest()->round, $board->cardsIn($column));
    }

    /**
     * @return list<string>
     */
    private function roundsOf(?Review $review): array
    {
        return array_map(static fn (ReviewedRound $round): string => $round->round, $review->rounds ?? []);
    }

    private function queries(): DebugDataHolder
    {
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);

        return $queries;
    }

    private function pages(): LedgerReviewPages
    {
        $pages = self::getContainer()->get(LedgerReviewPages::class);
        self::assertInstanceOf(LedgerReviewPages::class, $pages);

        return $pages;
    }

    /**
     * @return list<string>
     */
    private function storedRoundReadsIn(DebugDataHolder $queries): array
    {
        $logged = array_merge(...array_values(array_filter($queries->getData(), is_array(...))));
        $reads = [];

        foreach (array_map(static fn (mixed $query): mixed => is_array($query) ? $query['sql'] ?? null : null, $logged) as $sql) {
            if (is_string($sql) && str_contains($sql, 'review_round')) {
                $reads[] = $sql;
            }
        }

        return $reads;
    }

    /**
     * @param list<string> $reads
     */
    private function assertOnlyReplayMarksAreRead(array $reads): void
    {
        foreach ($reads as $sql) {
            // Exactly the replay mark's one column, so a wildcard or a second column fails.
            self::assertMatchesRegularExpression('/^SELECT \w+\.replay AS replay_0 FROM review_round \w+ WHERE \w+\.id = \?$/', $sql);
        }
    }
}
