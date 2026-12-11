<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;

// On the stored rounds a real round opening writes, diff included, because only the database's own query log shows which columns a read selects.
#[Group('persistence')]
#[CoversClass(LedgerReviewPages::class)]
#[CoversClass(LedgerRounds::class)]
final class BoardCardsOnSqliteTest extends KernelTestCase
{
    private const string LARGE_DIFF = "diff --git a/src/Thing.php b/src/Thing.php\n@@ -1 +1,4000 @@\n";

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
            self::assertDoesNotMatchRegularExpression('/\bdiff\b/i', $sql);
        }
    }

    public function testTheLatestRoundOfABoardCardOpensItsWholeReview(): void
    {
        $this->twoRoundsOfOneChange();
        $card = $this->pages()->cardBoard()->cardsIn(BoardColumn::InReview)[0];

        $review = $this->pages()->reviewOf($card->latest()->round);

        self::assertSame(array_map(static fn (ReviewedRound $round): string => $round->round, $card->rounds), array_map(static fn (ReviewedRound $round): string => $round->round, $review->rounds ?? []));
    }

    private function twoRoundsOfOneChange(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $diff = self::LARGE_DIFF.str_repeat("+a line of the change under review\n", 4000);
        $fixture->startWithDiffAtHead(RoundFixture::CHANGE, str_repeat('a', 40), $diff);
        $fixture->startWithDiffAtHead(RoundFixture::CHANGE, str_repeat('b', 40), $diff);
    }

    private function queries(): DebugDataHolder
    {
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);

        return $queries;
    }

    /**
     * @return list<string>
     */
    private function storedRoundReadsIn(DebugDataHolder $queries): array
    {
        $sqls = array_map(static fn (array $query): string => is_string($query['sql']) ? $query['sql'] : '', array_merge(...array_values($queries->getData())));

        return array_values(array_filter($sqls, static fn (string $sql): bool => str_contains($sql, 'review_round')));
    }

    private function pages(): LedgerReviewPages
    {
        $pages = self::getContainer()->get(LedgerReviewPages::class);
        self::assertInstanceOf(LedgerReviewPages::class, $pages);

        return $pages;
    }
}
