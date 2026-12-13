<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\BoardColumnPage;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\RoundPlace;
use Intakt\Core\Dashboard\Domain\RoundStart;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

#[CoversClass(Board::class)]
#[UsesClass(BoardColumnPage::class)]
#[UsesClass(Review::class)]
#[UsesClass(ReviewedRound::class)]
#[UsesClass(RoundPlace::class)]
#[UsesClass(RoundStart::class)]
final class BoardColumnTemplateTest extends KernelTestCase
{
    // The layout puts this tab's own fold back on a pushed column, so a Done column rendered open still needs the strip that opens it again.
    public function testADoneColumnRenderedOpenOnABoardWithoutOtherCardsStillHasItsStrip(): void
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        $board = new Board(new DateTimeImmutable('2026-11-01T10:30:00+00:00'), []);
        $html = $twig->render('dashboard/_board_column.html.twig', [
            'board' => $board,
            'page' => $board->pageOf(BoardColumn::Done),
            'column' => BoardColumn::Done,
            'limit' => Board::PAGE_LIMIT,
        ]);

        self::assertStringContainsString('class="col-fold" aria-expanded="true"', $html);
    }

    // Done starts folded beside other cards, but a Show more link opens its later page, so the reader sees the page without opening the column again.
    public function testTheDonePageAShowMoreLinkOpenedStartsOpenBesideOtherCards(): void
    {
        $board = $this->boardWithThirteenDoneCardsAndOneInReview();

        $html = $this->rendered($board, $board->pageOf(BoardColumn::Done, null, 2), true);

        self::assertCount(1, $html->filter('#col-done:not(.collapsed)'));
        self::assertCount(1, $html->filter('#col-done .col-fold[aria-expanded="true"]'));
        self::assertCount(1, $html->filter('#col-done article:not([data-off-page])'));
    }

    // Show the newest 12 names the column and its first page, so Done stays open on the page the reader went back to.
    public function testTheFirstDonePageALinkNamedStartsOpenBesideOtherCards(): void
    {
        $board = $this->boardWithThirteenDoneCardsAndOneInReview();

        $html = $this->rendered($board, $board->pageOf(BoardColumn::Done), true);

        self::assertCount(1, $html->filter('#col-done:not(.collapsed)'));
        self::assertCount(1, $html->filter('#col-done .col-fold[aria-expanded="true"]'));
        self::assertCount(12, $html->filter('#col-done article:not([data-off-page])'));
    }

    // Because the page number comes from the address, the largest integer must not overflow the cut (a review probe found it).
    public function testTheLargestPageNumberFallsBackToTheFirstPage(): void
    {
        $page = $this->boardWithThirteenDoneCardsAndOneInReview()->pageOf(BoardColumn::Done, null, PHP_INT_MAX);

        self::assertSame([1, 13, 12], [$page->pageIn(''), $page->count, count($page->cards)]);
    }

    // PHP 8 counts '1' and '01' as equal, so the card's scope check must be strict or a card of project 1 shows on the page of project 01.
    public function testACardOfProjectOneIsOffThePageOfProjectZeroOne(): void
    {
        $now = new DateTimeImmutable('2026-10-28T12:00:00+00:00');
        $board = new Board($now, array_map(
            static fn (string $project): Review => new Review([new ReviewedRound(new RoundStart('round-'.$project, $project, 2), new RoundPlace('change-'.$project, 1), $now, null)->checkedWith([], $now)]),
            ['1', '01'],
        ));

        $html = $this->rendered($board, $board->pageOf(BoardColumn::Done, '01'), true);

        self::assertSame(['01'], $html->filter('#col-done article:not([data-off-page])')->each(static fn (Crawler $card): string => (string) $card->attr('data-project')));
    }

    public function testTheFirstDonePageStillStartsFoldedBesideOtherCards(): void
    {
        $board = $this->boardWithThirteenDoneCardsAndOneInReview();

        $html = $this->rendered($board, $board->pageOf(BoardColumn::Done));

        self::assertCount(1, $html->filter('#col-done.collapsed'));
    }

    private function boardWithThirteenDoneCardsAndOneInReview(): Board
    {
        $now = new DateTimeImmutable('2026-10-28T12:00:00+00:00');
        $reviews = [];

        foreach (range(1, 14) as $number) {
            $round = new ReviewedRound(new RoundStart('round-'.$number, 'alpha', 2), new RoundPlace((string) $number, 1), $now, null);
            $reviews[] = new Review([$number < 14 ? $round->checkedWith([], $now) : $round]);
        }

        return new Board($now, $reviews);
    }

    private function rendered(Board $board, BoardColumnPage $page, bool $paged = false): Crawler
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return new Crawler($twig->render('dashboard/_board_column.html.twig', [
            'board' => $board,
            'page' => $page,
            'paged' => $paged,
            'column' => BoardColumn::Done,
            'limit' => Board::PAGE_LIMIT,
        ]));
    }
}
