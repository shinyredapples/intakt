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
