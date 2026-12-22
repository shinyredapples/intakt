<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\ChangeState;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Infrastructure\LedgerClosedChanges;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\Infrastructure\ReplayMarks;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Support\FixedRoundEndings;
use Intakt\Tests\Support\ReplayMarkBus;
use Intakt\Tests\Support\StoredSerializerFactory;
use Intakt\Tests\Support\UnpricedRoundCosts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(LedgerRounds::class)]
#[CoversClass(ChangeState::class)]
#[UsesClass(LedgerReviewPages::class)]
#[UsesClass(LedgerClosedChanges::class)]
#[UsesClass(Review::class)]
final class ClosedCardStatusTest extends TestCase
{
    private const string CHANGE = 'https://github.com/acme/shop/pull/7';

    private DashboardLedger $ledger;

    public function testACheckedClosedCardIsDoneWithoutAskingForItsStatus(): void
    {
        $this->judgedRound('r-1', 1);
        $this->close(self::CHANGE);

        self::assertSame([['r-1' => BoardColumn::Done], []], $this->placedWith(ReviewStatus::WithBuilder));
    }

    public function testAnUncheckedClosedCardStaysInReviewWithoutAskingForItsStatus(): void
    {
        $this->ledger->startRoundOf(self::CHANGE, 'r-1', 1);
        $this->close(self::CHANGE);

        self::assertSame([['r-1' => BoardColumn::InReview], []], $this->placedWith(ReviewStatus::WaitingOnYou));
    }

    public function testEveryOpenCardStillAsksForItsStatusAlsoWhileTheOwnerIsAwaited(): void
    {
        $this->judgedRound('r-1', 1);
        $this->ledger->startRoundOf('https://github.com/acme/shop/pull/8', 'r-2', 1);

        self::assertSame([['r-1' => BoardColumn::WaitingOnYou, 'r-2' => BoardColumn::WaitingOnYou], ['r-1', 'r-2']], $this->placedWith(ReviewStatus::WaitingOnYou));
    }

    public function testAReopenedPullRequestOnTheSameHeadAsksAgain(): void
    {
        $this->judgedRound('r-1', 1);
        $this->close(self::CHANGE);
        $this->reopen(self::CHANGE);

        self::assertSame([['r-1' => BoardColumn::InReview], ['r-1']], $this->placedWith(ReviewStatus::WithBuilder));
        self::assertSame([['r-1' => BoardColumn::Done], ['r-1']], $this->placedWith(ReviewStatus::Approved));
    }

    public function testAPullRequestClosedAgainAfterItsReopeningAsksNoMore(): void
    {
        $this->judgedRound('r-1', 1);
        $this->close(self::CHANGE);
        $this->reopen(self::CHANGE);
        $this->close(self::CHANGE);

        self::assertSame([['r-1' => BoardColumn::Done], []], $this->placedWith(ReviewStatus::WithBuilder));
    }

    // Every row of this ledger has the same time, so only the order of the rows can say which came first.
    public function testARoundStartedAfterTheCloseInTheSameSecondAsksForItsStatus(): void
    {
        $this->judgedRound('r-1', 1);
        $this->close(self::CHANGE);
        $this->judgedRound('r-2', 2);

        self::assertSame([['r-2' => BoardColumn::InReview], ['r-2']], $this->placedWith(ReviewStatus::WithBuilder));
    }

    public function testACloseOfTheSamePullRequestInAnotherProjectLeavesTheCardOpen(): void
    {
        $this->judgedRound('r-1', 1);
        $this->ledger->forgetHead('beta', self::CHANGE, 'a');

        self::assertSame([['r-1' => BoardColumn::InReview], ['r-1']], $this->placedWith(ReviewStatus::WithBuilder));
    }

    public function testACloseRecordedUnderAnotherSpellingClosesTheCard(): void
    {
        $this->judgedRound('r-1', 1);
        $this->close('https://GitHub.com/Acme/Shop/pull/7');

        self::assertSame([['r-1' => BoardColumn::Done], []], $this->placedWith(ReviewStatus::WithBuilder));
    }

    public function testACloseAfterTheReadIsSeenByTheNextReadOnly(): void
    {
        $this->judgedRound('r-1', 1);
        $before = $this->placedWith(ReviewStatus::WithBuilder);
        $this->close(self::CHANGE);

        self::assertSame([['r-1' => BoardColumn::InReview], ['r-1']], $before);
        self::assertSame([['r-1' => BoardColumn::Done], []], $this->placedWith(ReviewStatus::WithBuilder));
    }

    public function testHistoryKeptApartUnderAnotherSpellingAsksForNoStatusAsBefore(): void
    {
        $this->ledger->startRoundOf('https://github.com/Acme/Shop/pull/7', 'kept-apart', 1);
        $this->ledger->judgeRound('kept-apart');
        $this->judgedRound('r-1', 1);

        self::assertSame([['kept-apart' => BoardColumn::Done, 'r-1' => BoardColumn::InReview], ['r-1']], $this->placedWith(ReviewStatus::WithBuilder));
    }

    public function testTheReviewPageOfAClosedPullRequestStillAsksForItsStatus(): void
    {
        $this->judgedRound('r-1', 1);
        $this->close(self::CHANGE);
        $statuses = new CountedLatestStatus(ReviewStatus::WithBuilder);

        self::assertNotNull($this->pagesWith($statuses)->reviewOf('r-1'));
        self::assertSame(['r-1'], $statuses->takeAsked());
    }

    protected function setUp(): void
    {
        $this->ledger = new DashboardLedger();
    }

    private function judgedRound(string $round, int $number): void
    {
        $this->ledger->startRoundOf(self::CHANGE, $round, $number);
        $this->ledger->judgeRound($round);
    }

    private function close(string $change): void
    {
        $this->ledger->forgetHead('alpha', $change, 'a');
    }

    /**
     * @return array{array<string, BoardColumn>, list<string>}
     */
    private function placedWith(ReviewStatus $status): array
    {
        $statuses = new CountedLatestStatus($status);
        $columns = [];

        $board = $this->pagesWith($statuses)->cardReadOf($this->ledger->readInOrder())->board();

        foreach (BoardColumn::cases() as $column) {
            foreach ($board->cardsIn($column) as $card) {
                $columns[$card->latest()->round] = $column;
            }
        }

        ksort($columns);

        return [$columns, $statuses->takeAsked()];
    }

    private function reopen(string $change): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::HeadReopened, json_encode(['project' => 'alpha', 'change' => $change, 'head' => 'a'], JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function pagesWith(CountedLatestStatus $statuses): LedgerReviewPages
    {
        return new LedgerReviewPages(new MockClock(), $this->ledger, new RoundPayloads(new LedgerPayloads(StoredSerializerFactory::create())), new UnpricedRoundCosts(), new ChangeDecision(), new FailureInWords(), new FixedRoundEndings(), new ReplayMarks(new ReplayMarkBus()), statuses: $statuses);
    }
}
