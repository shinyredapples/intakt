<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\BoardColumnPage;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\WorkingCard;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

// On the ledger the database stores, read through the board's own diff-free card read, because the selection must hold on the cards the page really gets: a busy project fills the first page across every project, and a quieter one has more cards than fit on its own first page.
#[Group('persistence')]
#[CoversClass(Board::class)]
#[CoversClass(BoardColumnPage::class)]
#[UsesClass(LedgerReviewPages::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
final class BoardPageSelectionOnSqliteTest extends KernelTestCase
{
    private const int BUSY_DONE = 14;
    private const int QUIET_DONE = 15;
    private const int BUSY_RUNNING = 13;

    private MockClock $clock;

    private DoctrineLedger $ledger;

    /** @var array<string, string> */
    private array $rounds = [];

    public function testTheFirstPageAcrossEveryProjectHoldsTheTwelveNewestCardsFirst(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done);

        self::assertSame($this->changes('busy', 14, 3), array_slice($this->changesOf($page), 0, Board::PAGE_LIMIT));
    }

    public function testAProjectTheBusyOnePushesOffTheFirstPageStillHasItsOwnFirstPage(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done);

        self::assertSame($this->changes('quiet', 15, 4), $this->changesOf($page, 'quiet'));
    }

    public function testTheNamedProjectsNextPageStartsWithItsThirteenthCardInOrder(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done, 'quiet', 2);

        self::assertSame($this->changes('quiet', 15, 1), $this->changesOf($page, 'quiet'));
    }

    public function testTheNamedProjectsNextPageAddsNoCardOfAnotherProject(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done, 'quiet', 2);

        self::assertSame($this->changes('busy', 14, 3), $this->changesOf($page, 'busy'));
    }

    public function testThePageKeepsEachCardOnceInTheBoardsNewestFirstOrder(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done, 'quiet', 2);

        self::assertSame([...$this->changes('busy', 14, 3), ...$this->changes('quiet', 15, 1)], $this->changesOf($page));
    }

    public function testAPageNumberBelowOneSelectsTheFirstPages(): void
    {
        $board = $this->board();

        self::assertSame($this->changesOf($board->pageOf(BoardColumn::Done)), $this->changesOf($board->pageOf(BoardColumn::Done, 'quiet', 0)));
    }

    public function testAProjectWithoutCardsInTheColumnAddsNoNextPage(): void
    {
        $board = $this->board();

        self::assertSame($this->changesOf($board->pageOf(BoardColumn::Done)), $this->changesOf($board->pageOf(BoardColumn::Done, 'unknown', 2)));
    }

    public function testAPageNumberFarPastTheEndKeepsTheBaseSelection(): void
    {
        $board = $this->board();

        self::assertSame($this->changesOf($board->pageOf(BoardColumn::Done)), $this->changesOf($board->pageOf(BoardColumn::Done, 'quiet', 9_223_372_036_854_775_807)));
    }

    public function testTheColumnCountCoversEveryCardBeyondTheSelectedPage(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done);

        self::assertSame(self::BUSY_DONE + self::QUIET_DONE, $page->count);
    }

    public function testEachProjectCountCoversItsCardsBeyondTheSelectedPage(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done);

        self::assertSame([self::BUSY_DONE, self::QUIET_DONE, 0], [$page->countOf('busy'), $page->countOf('quiet'), $page->countOf('unknown')]);
    }

    public function testEveryProjectsShownPageIsTheFirstPageAcrossEveryProject(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done);

        self::assertSame($this->changes('busy', 14, 3), $this->changesOfScope($page, ''));
    }

    public function testAQuieterProjectsShownPageIsItsOwnFirstPage(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done);

        self::assertSame($this->changes('quiet', 15, 4), $this->changesOfScope($page, 'quiet'));
    }

    public function testTheNamedProjectShowsItsRequestedPageUnderAScopeOfItsOwn(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done, 'quiet', 2);

        self::assertSame(['quiet/2', $this->changes('quiet', 3, 1), 2, 0, 'quiet'], [$page->shownScope(), $this->changesOfScope($page, 'quiet/2'), $page->pageIn('quiet/2'), $page->nextCountIn('quiet/2'), $page->projectIn('quiet/2')]);
    }

    public function testTheNamedProjectKeepsItsFirstPageBesideItsRequestedPage(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done, 'quiet', 2);

        self::assertSame([$this->changes('quiet', 15, 4), 1, 3, ['', 'busy', 'quiet', 'quiet/2']], [$this->changesOfScope($page, 'quiet'), $page->pageIn('quiet'), $page->nextCountIn('quiet'), $page->scopes()]);
    }

    public function testEveryProjectsRequestedPageKeepsTheFirstPageOverEveryProject(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done, null, 2);

        self::assertSame([$this->changes('busy', 14, 3), '/2', null], [$this->changesOfScope($page, ''), $page->shownScope(), $page->projectIn('/2')]);
    }

    public function testTheNamedProjectsPageLeavesEveryProjectOnItsFirstPage(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done, 'quiet', 2);

        self::assertSame([$this->changes('busy', 14, 3), 1], [$this->changesOfScope($page, ''), $page->pageIn('')]);
    }

    public function testWithoutAProjectTheRequestedPageIsCutOverEveryProject(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done, null, 2);

        self::assertSame([...$this->changes('busy', 2, 1), ...$this->changes('quiet', 15, 6)], $this->changesOfScope($page, '/2'));
    }

    public function testEachScopeOffersAtMostOneMorePage(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done);

        self::assertSame([['', 'busy', 'quiet'], 12, 2, 3], [$page->scopes(), $page->nextCountIn(''), $page->nextCountIn('busy'), $page->nextCountIn('quiet')]);
    }

    public function testAPageNumberPastTheEndShowsTheFirstPage(): void
    {
        $page = $this->board()->pageOf(BoardColumn::Done, 'quiet', 3);

        self::assertSame([1, 'quiet', $this->changes('quiet', 15, 4)], [$page->pageIn('quiet'), $page->shownScope(), $this->changesOfScope($page, 'quiet')]);
    }

    public function testARunningReviewOutsideTheSelectedPageIsStillWorkingNow(): void
    {
        $board = $this->board();

        self::assertNotContains('busy-run-1', $this->changesOf($board->pageOf(BoardColumn::InReview)));
        self::assertContains($this->rounds['busy-run-1'], array_map(static fn (WorkingCard $card): ?string => $card->round, $board->workingNow()));
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $now = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $now);
        // From the board's own now, because a running round past its reviewers' deadline counts as ended and leaves Working now.
        $this->clock = new MockClock($now->now());
        $this->ledger = new DoctrineLedger($registry, $this->clock);
        self::getContainer()->set(Ledger::class, $this->ledger);
    }

    // The quiet project's reviews are the oldest, so the busy project's newer ones fill the first page across every project.
    private function board(): Board
    {
        array_map($this->judge(...), $this->start('quiet', self::QUIET_DONE, 'quiet-%d'));
        array_map($this->judge(...), $this->start('busy', self::BUSY_DONE, 'busy-%d'));
        $this->start('busy', self::BUSY_RUNNING, 'busy-run-%d');

        $pages = self::getContainer()->get(LedgerReviewPages::class);
        self::assertInstanceOf(LedgerReviewPages::class, $pages);

        return $pages->cardRead()->board();
    }

    private function judge(string $round): void
    {
        $this->append(LedgerEventKind::JudgeDone, ['round' => $round, 'act' => [], 'follow_ups' => []]);
    }

    // A second apart, so the board's newest-first order is the order they started in.
    /**
     * @return list<string>
     */
    private function start(string $project, int $changes, string $name): array
    {
        $started = [];

        for ($number = 1; $number <= $changes; ++$number) {
            $change = sprintf($name, $number);
            $round = Uuid::v7()->toRfc4122();
            $this->rounds[$change] = $round;
            $started[] = $round;
            $this->clock->sleep(1);
            $this->append(LedgerEventKind::ReviewStarted, ['round' => $round, 'project' => $project, 'reviewers' => 2, 'change' => $change, 'number' => 1]);
        }

        return $started;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function append(LedgerEventKind $kind, array $payload): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
    }

    /**
     * @return list<string>
     */
    private function changes(string $project, int $from, int $to): array
    {
        return array_map(static fn (int $number): string => $project.'-'.$number, range($from, $to));
    }

    /**
     * @return list<string>
     */
    private function changesOf(BoardColumnPage $page, ?string $project = null): array
    {
        $cards = array_filter($page->cards, static fn (Review $card): bool => null === $project || $card->project === $project);

        return array_values(array_map(static fn (Review $card): string => $card->change, $cards));
    }

    /**
     * @return list<string>
     */
    private function changesOfScope(BoardColumnPage $page, string $scope): array
    {
        $cards = array_filter($page->cards, static fn (Review $card): bool => in_array($scope, $page->scopesOf($card), true));

        return array_values(array_map(static fn (Review $card): string => $card->change, $cards));
    }
}
