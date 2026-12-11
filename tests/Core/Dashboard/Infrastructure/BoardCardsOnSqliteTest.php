<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\BoardPage;
use Intakt\Core\Dashboard\Domain\BoardPages;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\WorkingCard;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;

// On the stored rounds a real round opening writes, diff included, because only the database's own query log shows which columns a read selects.
#[Group('persistence')]
#[CoversClass(LedgerReviewPages::class)]
#[CoversClass(LedgerRounds::class)]
#[CoversClass(BoardPages::class)]
#[CoversClass(BoardPage::class)]
final class BoardCardsOnSqliteTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const string LARGE_DIFF = "diff --git a/src/Thing.php b/src/Thing.php\n@@ -1 +1,1500 @@\n";

    public function testTheBoardCardsReadTheirStoredRoundsWithoutTheirDiffs(): void
    {
        $this->twoRoundsOfOneChange();
        $queries = $this->queries();
        $queries->reset();

        $board = $this->pages()->cardBoard();

        self::assertSame(1, $board->countOf(BoardColumn::InReview));
        $reads = $this->storedRoundReadsIn($queries);
        self::assertCount(2, $reads);
        foreach ($reads as $sql) {
            // Exactly the replay mark's one column, so a wildcard or a second column fails.
            self::assertMatchesRegularExpression('/^SELECT \w+\.replay AS replay_0 FROM review_round \w+ WHERE \w+\.id = \?$/', $sql);
        }
    }

    public function testTheLatestRoundOfABoardCardOpensItsWholeReview(): void
    {
        $this->twoRoundsOfOneChange();
        $card = $this->pages()->cardBoard()->cardsIn(BoardColumn::InReview)[0];

        $review = $this->pages()->reviewOf($card->latest()->round);

        self::assertSame(array_map(static fn (ReviewedRound $round): string => $round->round, $card->rounds), array_map(static fn (ReviewedRound $round): string => $round->round, $review->rounds ?? []));
    }

    public function testAQuietProjectsPagesHoldItsOwnNewestReviewsBehindMoreThanAPageOfABusierProject(): void
    {
        $this->reviewsOf('quiet', 14);
        $this->reviewsOf('busy', 30);
        $board = $this->pages()->cardBoard();

        $first = new BoardPages($board, 'quiet', null, 0);
        $next = new BoardPages($board, 'quiet', BoardColumn::InReview, 12);

        self::assertSame(array_map(static fn (int $number): string => 'quiet-'.$number, range(14, 3)), $this->changesOn($first, 'quiet'));
        self::assertSame(['quiet-2', 'quiet-1'], $this->changesOn($next, 'quiet'));
        self::assertSame(array_map(static fn (int $number): string => 'busy-'.$number, range(30, 19)), $this->changesOn($first, ''));
    }

    // Counted by project, because the test database may hold rounds other tests wrote.
    public function testPagingKeepsTheFullCountAndTheWorkingReviewsOfTheWholeBoard(): void
    {
        $this->reviewsOf('quiet', 14);
        $this->reviewsOf('busy', 30);

        $board = $this->pages()->cardBoard();

        $ours = static fn (Review|WorkingCard $card): bool => in_array($card->project, ['quiet', 'busy'], true);
        self::assertCount(44, array_filter($board->cardsIn(BoardColumn::InReview), $ours));
        self::assertSame(count($board->cardsIn(BoardColumn::InReview)), $board->countOf(BoardColumn::InReview));
        self::assertCount(44, array_filter($board->workingNow(), $ours));
        self::assertSame('busy-30', $board->workingNow()[0]->title);
    }

    // A minute apart, oldest first, so the board's newest-first order is the reverse of the numbers.
    private function reviewsOf(string $project, int $count): void
    {
        $clock = self::mockTime('2026-11-01 08:00:00');
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $clock->sleep(60 * ('quiet' === $project ? 0 : 100));

        foreach (range(1, $count) as $number) {
            $clock->sleep(60);
            $started = $ledger->append(new LedgerEvent(LedgerEventKind::ReviewStarted, json_encode(['round' => Uuid::v7()->toRfc4122(), 'project' => $project, 'reviewers' => 2, 'change' => $project.'-'.$number, 'number' => 1], JSON_THROW_ON_ERROR)));
            self::assertTrue($started->succeeded());
        }
    }

    /**
     * @return list<string>
     */
    private function changesOn(BoardPages $pages, string $scope): array
    {
        $page = array_find($pages->pagesOf(BoardColumn::InReview), static fn (BoardPage $page): bool => $page->scope === $scope);
        self::assertInstanceOf(BoardPage::class, $page);

        return array_map(static fn (Review $card): string => $card->change, $page->cards);
    }

    private function twoRoundsOfOneChange(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        // Under 64 KiB, because the group also runs on MySQL and MariaDB, whose TEXT column holds no more.
        $diff = self::LARGE_DIFF.str_repeat("+a line of the change under review\n", 1500);
        $fixture->startWithDiffAtHead(RoundFixture::CHANGE, str_repeat('a', 40), $diff);
        $fixture->startWithDiffAtHead(RoundFixture::CHANGE, str_repeat('b', 40), $diff);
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
}
