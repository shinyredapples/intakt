<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\ReviewerOutcome;
use Intakt\Core\Dashboard\Domain\ReviewOutcome;
use Intakt\Core\Dashboard\Domain\RoundFinding;
use Intakt\Core\Dashboard\Domain\RoundPlace;
use Intakt\Core\Dashboard\Domain\RoundStart;
use Intakt\Core\Dashboard\Infrastructure\BoardCardRead;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\Infrastructure\LedgerTokens;
use Intakt\Core\Dashboard\Infrastructure\ReplayMarks;
use Intakt\Core\Dashboard\Infrastructure\RoundPanelDecision;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\RoundEnding;
use Intakt\Core\Review\Contract\RoundEndings;
use Intakt\Core\Review\Contract\RoundEnds;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenFigures;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Core\Dashboard\UseCase\ReviewBoundLedger;
use Intakt\Tests\Support\FixedRoundCosts;
use Intakt\Tests\Support\FixedRoundEndings;
use Intakt\Tests\Support\ReplayMarkBus;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(LedgerReviewPages::class)]
#[CoversClass(LedgerRounds::class)]
#[CoversClass(RoundPanelDecision::class)]
#[CoversClass(ReplayMarks::class)]
#[UsesClass(Board::class)]
#[UsesClass(BoardColumn::class)]
#[UsesClass(Review::class)]
#[UsesClass(ReviewedRound::class)]
#[UsesClass(ReviewerOutcome::class)]
#[UsesClass(RoundPlace::class)]
#[UsesClass(RoundStart::class)]
#[UsesClass(RoundPayloads::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(LedgerTokens::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(Cost::class)]
#[UsesClass(TokenFigures::class)]
#[UsesClass(ChangeDecision::class)]
#[UsesClass(FailureInWords::class)]
final class LedgerReviewPagesTest extends TestCase
{
    public function testTheRoundsOfOneChangeAreOneCardOnTheBoard(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->judgeRound('r1');
        $ledger->startRoundOf('feat/a', 'r2', 2);

        $cards = $this->pagesOn($ledger)->cardRead()->board()->cardsIn(BoardColumn::InReview);

        self::assertSame([['r1', 'r2']], array_map(static fn (Review $card): array => array_map(static fn (ReviewedRound $round): string => $round->round, $card->rounds), $cards));
    }

    public function testAReviewIsReadFromItsStartsAndTheRowsThatNameItsRoundsOrTheirCalls(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/b', 'other', 1);
        $ledger->startReviewer('other', 'security');
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->startReviewer('r1', 'correctness');
        $ledger->answer('r1', 'correctness', 0);
        $ledger->useTokens('r1', 1000, 200);
        $ledger->judgeFindings('r1', []);
        $ledger->startRoundOf('feat/a', 'r2', 2);

        $review = $this->pagesOn(new ReviewBoundLedger($ledger))->reviewOf('r2');

        self::assertNotNull($review);
        self::assertSame(['r1', 'r2'], array_map(static fn (ReviewedRound $round): string => $round->round, $review->rounds));
        self::assertSame(1200, $review->rounds[0]->tokens->total());
        self::assertCount(1, $review->rounds[0]->outcomes);
        self::assertTrue($review->rounds[0]->isChecked());
    }

    public function testATokenRowNamingBothItsRoundAndItsCallIsCountedOnce(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->useTokensSettledNamingTheRound('r1', 1000, 200);

        $review = $this->pagesOn(new ReviewBoundLedger($ledger))->reviewOf('r1');

        self::assertSame(1200, $review?->rounds[0]->tokens->total());
    }

    public function testTheFirstRoundIsTheFirstRoundOfTheReviewStartedFirstReadFromTheStartsAlone(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->startRoundOf('feat/b', 'other', 1);
        $ledger->startRoundOf('feat/a', 'r2', 2);

        self::assertSame('r1', $this->pagesOn(new ReviewBoundLedger($ledger))->firstRound());
    }

    public function testAFreshInstallHasNoFirstRound(): void
    {
        self::assertNull($this->pagesOn(new ReviewBoundLedger(new DashboardLedger()))->firstRound());
    }

    public function testAReviewOfARoundTheLedgerNeverStartedIsNotRead(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);

        self::assertNull($this->pagesOn(new ReviewBoundLedger($ledger))->reviewOf('r9'));
    }

    public function testAJudgedRoundOfTheLedgerIsACardInDone(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->judgeRound('r1');

        $board = $this->pagesOn($ledger)->cardRead()->board();

        self::assertSame([1, 0], [$board->countOf(BoardColumn::Done), $board->countOf(BoardColumn::InReview)]);
    }

    public function testRoundsWithoutAChangeNameAreACardEach(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRound('r1', 'alpha');
        $ledger->startRound('r2', 'alpha');

        self::assertSame(2, $this->pagesOn($ledger)->cardRead()->board()->countOf(BoardColumn::InReview));
    }

    public function testRoundsOfDifferentChangesAreSeparateCards(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->startRoundOf('feat/b', 'r2', 1);

        self::assertSame(2, $this->pagesOn($ledger)->cardRead()->board()->countOf(BoardColumn::InReview));
    }

    public function testRoundsWhoseIdsAreDigitsAreCardsOnTheBoard(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', '42', 1);
        $ledger->startRound('7', 'alpha');

        self::assertSame(2, $this->pagesOn($ledger)->cardRead()->board()->countOf(BoardColumn::InReview));
    }

    public function testTheRoundsOfOneChangeWithDigitIdsAreOneCard(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', '42', 1);
        $ledger->startRoundOf('feat/a', '43', 2);

        self::assertSame(1, $this->pagesOn($ledger)->cardRead()->board()->countOf(BoardColumn::InReview));
    }

    public function testAnEmptyLedgerGivesABoardWithNoCards(): void
    {
        $board = $this->pagesOn(new DashboardLedger())->cardRead()->board();

        self::assertSame(array_fill(0, 9, 0), array_map($board->countOf(...), BoardColumn::cases()));
    }

    public function testACardCarriesTheCostOfAllItsRounds(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->startRoundOf('feat/a', 'r2', 2);

        $card = $this->everyCardPriced($this->pagesOn($ledger)->cardRead())->cardsIn(BoardColumn::InReview)[0];

        self::assertSame(1.0, $card->cost()->usd);
    }

    public function testACardOfAProjectFlaggedAsReplayCarriesTheReplayMark(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);

        $card = $this->everyCardPriced($this->pagesOn($ledger, ['alpha'])->cardRead())->cardsIn(BoardColumn::InReview)[0];

        self::assertSame(ReplayMark::Replay, $card->latest()->mark);
    }

    public function testACardOfAProjectNeverFlaggedCarriesTheLiveMark(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);

        $card = $this->everyCardPriced($this->pagesOn($ledger, ['beta'])->cardRead())->cardsIn(BoardColumn::InReview)[0];

        self::assertSame(ReplayMark::Live, $card->latest()->mark);
    }

    public function testEveryRoundUnknownToReviewTakesTheReplayMarkOfItsProject(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->judgeRound('r1');
        $ledger->startRoundOf('feat/a', 'r2', 2);

        self::assertSame([ReplayMark::Replay, ReplayMark::Replay], $this->marksOf($this->pagesOn($ledger, ['alpha'])->reviewOf('r1')));
    }

    public function testARoundStoredLiveStaysLiveAfterItsProjectWasFlagged(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);

        $card = $this->everyCardPriced($this->pagesOn($ledger, ['alpha'], ['r1' => ReplayMark::Live])->cardRead())->cardsIn(BoardColumn::InReview)[0];

        self::assertSame(ReplayMark::Live, $card->latest()->mark);
    }

    public function testAReplayRoundOpenedAfterALiveRoundOfTheSameChangeIsMarkedAsAReplay(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->judgeRound('r1');
        $ledger->startRoundOf('feat/a', 'r2', 2);

        $review = $this->pagesOn($ledger, ['alpha'], ['r1' => ReplayMark::Live, 'r2' => ReplayMark::Replay])->reviewOf('r2');

        self::assertSame([[ReplayMark::Live, ReplayMark::Replay], false], [$this->marksOf($review), $review?->everyRoundIsAReplay()]);
    }

    public function testAReviewWhoseRoundsAreAllStoredAsReplayIsAReplayThroughout(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->judgeRound('r1');
        $ledger->startRoundOf('feat/a', 'r2', 2);

        self::assertTrue($this->pagesOn($ledger, [], ['r1' => ReplayMark::Replay, 'r2' => ReplayMark::Replay])->reviewOf('r1')?->everyRoundIsAReplay());
    }

    public function testAStartedReviewerIsReadFromTheRowsThatNameItsRoundAlone(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startReviewer('other', 'correctness');
        $ledger->startReviewerOn('r1', 'correctness', 'claude-test');

        $started = $this->pagesOn(new ReviewBoundLedger($ledger))->startedReviewerOf('r1', 'r1-correctness');

        self::assertSame(['correctness', 'claude-test'], [$started?->role, $started?->model]);
    }

    public function testAReviewerStartedInAnotherRoundIsNotStartedInThisOne(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startReviewer('other', 'correctness');

        self::assertNull($this->pagesOn(new ReviewBoundLedger($ledger))->startedReviewerOf('r1', 'other-correctness'));
    }

    public function testAStartInARoundWhoseIdContainsThisRoundsIdIsNotAStartInThisRound(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startReviewer('r10', 'correctness');

        self::assertNull($this->pagesOn(new ReviewBoundLedger($ledger))->startedReviewerOf('r1', 'r10-correctness'));
    }

    public function testTheLatestStartOfAReviewerInARoundWins(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startReviewerOn('r1', 'correctness', 'first-model');
        $ledger->startReviewerOn('r1', 'correctness', 'second-model');

        self::assertSame('second-model', $this->pagesOn(new ReviewBoundLedger($ledger))->startedReviewerOf('r1', 'r1-correctness')?->model);
    }

    public function testTheLatestStartAfterARetryWinsWithAStartOfAnotherRoundBetween(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startReviewerOn('r1', 'correctness', 'first-model');
        $ledger->startReviewerOn('r10', 'correctness', 'unrelated-model');
        $ledger->startReviewerOn('r1', 'correctness', 'latest-model');

        self::assertSame('latest-model', $this->pagesOn(new ReviewBoundLedger($ledger))->startedReviewerOf('r1', 'r1-correctness')?->model);
    }

    public function testARoundIdThatIsAPrefixOfTheStoredRoundFindsNoStartedReviewer(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startReviewer('r1', 'correctness');

        self::assertNull($this->pagesOn(new ReviewBoundLedger($ledger))->startedReviewerOf('r', 'r1-correctness'));
    }

    public function testARowThatNamesTheReviewerButIsNoStartIsNotAStartedReviewer(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->answer('r1', 'correctness', 0);

        self::assertNull($this->pagesOn(new ReviewBoundLedger($ledger))->startedReviewerOf('r1', 'r1-correctness'));
    }

    public function testAnotherReviewerStartedInTheRoundIsNotThisReviewer(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startReviewer('r1', 'security');

        self::assertNull($this->pagesOn(new ReviewBoundLedger($ledger))->startedReviewerOf('r1', 'r1-correctness'));
    }

    public function testABoardCardLeavesOutTheFindingsOfItsRound(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->judgeFindings('r1', ['F1' => 'act', 'F2' => 'defer']);

        $card = $this->everyCardPriced($this->pagesOn($ledger)->cardRead())->cardsIn(BoardColumn::Done)[0];

        self::assertSame([], $card->latest()->findings);
    }

    public function testABoardCardLeavesOutTheTokensOfItsRoundButKeepsItsCost(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->useTokens('r1', 1000, 200);

        $card = $this->everyCardPriced($this->pagesOn($ledger)->cardRead())->cardsIn(BoardColumn::InReview)[0];

        self::assertSame([0, 0.5], [$card->latest()->tokens->total(), $card->cost()->usd]);
    }

    public function testTheReviewOfABoardCardsRoundStillHoldsItsFindings(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->judgeFindings('r1', ['F1' => 'act', 'F2' => 'defer']);
        $round = $this->everyCardPriced($this->pagesOn($ledger)->cardRead())->cardsIn(BoardColumn::Done)[0]->latest()->round;

        $review = $this->pagesOn(new ReviewBoundLedger($ledger))->reviewOf($round);

        self::assertSame(['F1', 'F2'], array_map(static fn (RoundFinding $finding): string => $finding->id, $review?->latest()->findings ?? []));
    }

    public function testTheCardBoardPlacesDecidesPricesAndMarksEveryCardAsTheFullBoard(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOfQuorumAll('feat/a', 'a1', 1);
        $ledger->answer('a1', 'correctness', 1);
        $ledger->answer('a1', 'security', 0);
        $ledger->judgeFindings('a1', ['F1' => 'act']);
        $ledger->startRoundOfQuorumAll('feat/a', 'a2', 2);
        $ledger->answer('a2', 'correctness', 0);
        $ledger->answer('a2', 'security', 0);
        $ledger->judgeFindings('a2', []);
        $ledger->startRoundOf('feat/b', 'b1', 1);
        $ledger->startReviewer('b1', 'correctness');
        $ledger->useTokens('b1', 1000, 200);
        $ledger->startRound('c1', 'beta');
        $ledger->failReviewer('c1', 'correctness', 'timeout');
        $pages = $this->pagesOn($ledger, ['beta']);

        $complete = new Board(new MockClock()->now(), $pages->reviewsWithoutStatusOf($ledger->readInOrder()));

        self::assertSame($this->shownOn($complete), $this->shownOn($this->everyCardPriced($pages->cardRead())));
    }

    // Two rounds on the shown review, so a batch that priced only its latest round would cost 0.5, and an off-page review, so a card left off the page proves it stays unpriced and unmarked.
    public function testOnlyTheShownCardsArePricedAndMarkedWhileEveryCardIsPlaced(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'a1', 1);
        $ledger->judgeRound('a1');
        $ledger->startRoundOf('feat/a', 'a2', 2);
        $ledger->startRoundOf('feat/b', 'b1', 1);
        $read = $this->pagesOn($ledger, ['alpha'])->cardRead();
        $shown = array_values(array_filter($read->board()->cardsIn(BoardColumn::InReview), static fn (Review $card): bool => 'feat/a' === $card->change));

        $board = $read->shownWith($shown);

        self::assertSame(
            [['feat/a', 1.0, [ReplayMark::Replay, ReplayMark::Replay]], ['feat/b', 0.0, [null]]],
            array_map(fn (Review $card): array => [$card->change, $card->cost()->usd, $this->marksOf($card)], $board->cardsIn(BoardColumn::InReview)),
        );
    }

    public function testAnUnjudgedRoundThatEndedIsACardInReviewWithNothingRunning(): void
    {
        $ledger = new DashboardLedger();
        $ledger->startRoundOf('feat/a', 'r1', 1);
        $ledger->startReviewer('r1', 'correctness');
        $ending = new RoundEnding(RoundEnds::NoOutcomeInTime, 'No outcome in time.', new DateTimeImmutable('2026-10-28T13:00:00+00:00'));

        $board = $this->pagesWith($ledger, new ReplayMarks(new ReplayMarkBus()), new FixedRoundEndings($ending))->cardRead()->board();

        self::assertSame([1, []], [$board->countOf(BoardColumn::InReview), $board->workingNow()]);
        self::assertSame(ReviewOutcome::Blocked, $board->cardsIn(BoardColumn::InReview)[0]->latest()->reviewOutcome());
    }

    /**
     * @return array<string, list<array{list<string>, ?string, ?float, ?string, ?string, int}>>
     */
    private function shownOn(Board $board): array
    {
        $shown = [];

        foreach (BoardColumn::cases() as $column) {
            $shown[$column->value] = array_map(static fn (Review $card): array => [
                array_map(static fn (ReviewedRound $round): string => $round->round, $card->rounds),
                $card->latest()->reviewOutcome()?->value,
                $card->cost()->usd,
                $card->latest()->mark?->value,
                $card->activeRound()?->round,
                count($card->latest()->outcomes),
            ], $board->cardsIn($column));
        }

        return $shown;
    }

    // Every card priced and marked, as a page that shows every card would read it, so a card's cost and mark are checked whatever page it falls on.
    private function everyCardPriced(BoardCardRead $read): Board
    {
        return $read->shownWith(array_merge([], ...array_map($read->board()->cardsIn(...), BoardColumn::cases())));
    }

    /**
     * @return list<?ReplayMark>
     */
    private function marksOf(?Review $review): array
    {
        return array_map(static fn (ReviewedRound $round): ?ReplayMark => $round->mark, $review->rounds ?? []);
    }

    /**
     * @param list<string>              $replays
     * @param array<string, ReplayMark> $stored
     */
    private function pagesOn(Ledger $ledger, array $replays = [], array $stored = []): LedgerReviewPages
    {
        return $this->pagesWith($ledger, new ReplayMarks(new ReplayMarkBus($replays, $stored)), new FixedRoundEndings());
    }

    private function pagesWith(Ledger $ledger, ReplayMarks $marks, RoundEndings $endings): LedgerReviewPages
    {
        $costs = new FixedRoundCosts(Cost::inUsd(0.5));

        return new LedgerReviewPages(new MockClock(), $ledger, new RoundPayloads(new LedgerPayloads(StoredSerializerFactory::create())), $costs, new ChangeDecision(), new FailureInWords(), $endings, $marks);
    }
}
