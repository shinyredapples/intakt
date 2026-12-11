<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\BoardPage;
use Intakt\Core\Dashboard\Domain\BoardPages;
use Intakt\Core\Dashboard\Domain\PagedCard;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\RoundPlace;
use Intakt\Core\Dashboard\Domain\RoundStart;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BoardPages::class)]
#[CoversClass(BoardPage::class)]
#[CoversClass(PagedCard::class)]
#[UsesClass(Board::class)]
#[UsesClass(BoardColumn::class)]
#[UsesClass(Review::class)]
#[UsesClass(ReviewedRound::class)]
final class BoardPagesTest extends TestCase
{
    public function testTheFirstPageOfAQuietProjectHoldsItsNewestCardsBehindABusierProject(): void
    {
        $pages = new BoardPages($this->busyAndQuiet(), '', null, 0);

        self::assertSame(['q20', 'q19', 'q18', 'q17', 'q16', 'q15', 'q14', 'q13', 'q12', 'q11', 'q10', 'q9'], $this->roundsOf($this->pageOf($pages, 'quiet')->cards));
        self::assertSame('b30', $this->roundsOf($this->pageOf($pages, '')->cards)[0]);
    }

    public function testEveryCardIsListedOnceWithTheScopesWhosePageHoldsIt(): void
    {
        $pages = new BoardPages($this->busyAndQuiet(), '', null, 0);

        $cards = $pages->cardsIn(BoardColumn::InReview, $pages->pagesOf(BoardColumn::InReview));

        self::assertCount(24, $cards);
        self::assertSame(['', 'busy'], $cards[0]->scopes);
        self::assertSame(['quiet'], $cards[23]->scopes);
        self::assertSame('b30', $cards[0]->review->latest()->round);
    }

    public function testTheRequestedOffsetPagesOnlyTheRequestedProjectOfTheRequestedColumn(): void
    {
        $pages = new BoardPages($this->busyAndQuiet(), 'quiet', BoardColumn::InReview, 12);

        self::assertSame(['q8', 'q7', 'q6', 'q5', 'q4', 'q3', 'q2', 'q1'], $this->roundsOf($this->pageOf($pages, 'quiet')->cards));
        self::assertTrue($this->pageOf($pages, '')->isFirst());
        self::assertTrue($this->pageOf($pages, 'busy')->isFirst());
    }

    public function testAnOffsetForAnotherColumnLeavesEveryPageFirst(): void
    {
        $pages = new BoardPages($this->busyAndQuiet(), 'quiet', BoardColumn::Done, 12);

        self::assertTrue($this->pageOf($pages, 'quiet')->isFirst());
    }

    public function testAPageNamesTheOffsetAndSizeOfTheNextPage(): void
    {
        $pages = new BoardPages($this->busyAndQuiet(), '', BoardColumn::InReview, 36);

        $page = $this->pageOf($pages, '');

        self::assertSame([48, 2], [$page->nextOffset(), $page->nextCount()]);
    }

    public function testTheLastPageOffersNoNextPage(): void
    {
        $pages = new BoardPages($this->busyAndQuiet(), 'quiet', BoardColumn::InReview, 12);

        $page = $this->pageOf($pages, 'quiet');

        self::assertSame([null, 0], [$page->nextOffset(), $page->nextCount()]);
    }

    public function testAnOffsetPastTheLastCardOpensTheLastPage(): void
    {
        $pages = new BoardPages($this->busyAndQuiet(), 'quiet', BoardColumn::InReview, 20);

        $page = $this->pageOf($pages, 'quiet');

        self::assertSame([12, ['q8', 'q7', 'q6', 'q5', 'q4', 'q3', 'q2', 'q1']], [$page->offset, $this->roundsOf($page->cards)]);
    }

    public function testAnOffsetRightAtTheLastCardOpensThePageHoldingIt(): void
    {
        $pages = new BoardPages($this->busyAndQuiet(), 'quiet', BoardColumn::InReview, 19);

        self::assertSame(['q1'], $this->roundsOf($this->pageOf($pages, 'quiet')->cards));
    }

    public function testAnEmptyColumnHasOnlyAnEmptyPageOverEveryProject(): void
    {
        $pages = new BoardPages($this->busyAndQuiet(), '', BoardColumn::Done, 12);

        $page = $pages->pagesOf(BoardColumn::Done);

        self::assertSame([['', 0, 0, null]], array_map(static fn (BoardPage $page): array => [$page->scope, $page->offset, $page->total, $page->nextOffset()], $page));
        self::assertSame([], $pages->cardsIn(BoardColumn::Done, $pages->pagesOf(BoardColumn::Done)));
    }

    // Thirty busy reviews newer than twenty quiet ones, all in review, so the first page over every project holds no quiet card.
    private function busyAndQuiet(): Board
    {
        $reviews = [];
        foreach (range(1, 20) as $number) {
            $reviews[] = $this->review('q'.$number, 'quiet', $number);
        }
        foreach (range(1, 30) as $number) {
            $reviews[] = $this->review('b'.$number, 'busy', 100 + $number);
        }

        return new Board(new DateTimeImmutable('2026-11-02T10:00:00+00:00'), $reviews);
    }

    private function review(string $round, string $project, int $minute): Review
    {
        $startedAt = new DateTimeImmutable('2026-11-01T00:00:00+00:00')->modify('+'.$minute.' minutes');

        return new Review([new ReviewedRound(new RoundStart($round, $project, 2), new RoundPlace($round, 1), $startedAt, null)]);
    }

    private function pageOf(BoardPages $pages, string $scope): BoardPage
    {
        $page = array_find($pages->pagesOf(BoardColumn::InReview), static fn (BoardPage $page): bool => $page->scope === $scope);
        self::assertInstanceOf(BoardPage::class, $page);

        return $page;
    }

    /**
     * @param list<Review> $cards
     *
     * @return list<string>
     */
    private function roundsOf(array $cards): array
    {
        return array_map(static fn (Review $card): string => $card->latest()->round, $cards);
    }
}
