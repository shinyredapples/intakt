<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;

// On the stored rounds a real round opening writes, diff included, because only the database's own query log shows which columns a read selects.
#[Group('persistence')]
#[CoversClass(LedgerReviewPages::class)]
#[CoversClass(LedgerRounds::class)]
#[UsesClass(StoredLatestRoundStatus::class)]
#[UsesClass(SeenListings::class)]
final class BoardCardsOnSqliteTest extends KernelTestCase
{
    private const string LARGE_DIFF = "diff --git a/src/Thing.php b/src/Thing.php\n@@ -1 +1,1500 @@\n";
    private const string PULL = 'https://github.com/acme/widgets/pull/10';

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

    // Both board reads over the container's wiring, because the column must come from the status the label mirrors (issue #4919).
    public function testBothBoardReadsPutBuilderAndRedCiWaitsInReviewAndApprovedWaitsInDoneWithNothingWaitingOnYou(): void
    {
        $this->ordinaryWaits();
        $pages = $this->pages();

        $columns = array_map(static fn (Board $board): array => array_map($board->countOf(...), [BoardColumn::WaitingOnYou, BoardColumn::InReview, BoardColumn::Done]), [$pages->board(), $pages->cardBoard()]);

        self::assertSame([[0, 3, 2], [0, 3, 2]], $columns);
    }

    public function testACardInReviewForItsBuilderHasNoActiveReviewer(): void
    {
        $this->ordinaryWaits();

        $cards = $this->pages()->cardBoard()->cardsIn(BoardColumn::InReview);

        self::assertSame([null, null, null], array_map(static fn (Review $card): ?ReviewedRound => $card->activeRound(), $cards));
    }

    // Judged without a publication, because only a pull request's verdict is published to a forge.
    public function testALocalBranchJudgedAsChangesStaysDone(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $fixture->judgeRound('feat/local', $this->changes());

        self::assertSame(1, $this->pages()->cardBoard()->countOf(BoardColumn::Done));
    }

    public function testAnApprovalThatAskedTheOwnerWaitsOnYou(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $fixture->publishRound(self::PULL.'5', $this->approval());
        $fixture->recordOwnerAsk(self::PULL.'5', SampleIdentity::HEAD);
        $this->listedOpen(self::PULL.'5');

        self::assertSame(1, $this->pages()->cardBoard()->countOf(BoardColumn::WaitingOnYou));
    }

    // Closed or merged since its verdict, so the watcher's last listing no longer holds it.
    public function testAPullRequestTheWatcherNoLongerListsOpenIsDoneWhateverItsVerdict(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $fixture->publishRound(self::PULL.'1', $this->changes());
        $fixture->publishRound(self::PULL.'5', $this->approval());
        $fixture->recordOwnerAsk(self::PULL.'5', SampleIdentity::HEAD);
        $this->listedOpen(self::PULL.'7');

        $pages = $this->pages();

        self::assertSame([[0, 0, 2], [0, 0, 2]], array_map(static fn (Board $board): array => array_map($board->countOf(...), [BoardColumn::WaitingOnYou, BoardColumn::InReview, BoardColumn::Done]), [$pages->board(), $pages->cardBoard()]));
    }

    public function testAnOpenPullRequestListedInAnotherSpellingStillFollowsItsStatus(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $fixture->publishRound(self::PULL.'1', $this->changes());
        $this->listedOpen('https://github.com/Acme/Widgets/pull/101');

        self::assertSame(1, $this->pages()->cardBoard()->countOf(BoardColumn::InReview));
    }

    private function changes(): Verdict
    {
        return new Verdict(Decision::Changes, [new Finding('F1', Severity::P1, 'src/Thing.php', 3, null, 'The total drops the discount.', FixableBy::Builder, false, null, null)], [], []);
    }

    private function approval(): Verdict
    {
        return new Verdict(Decision::Approve, [], [], []);
    }

    // The state classes of the pull requests of 2026-12-11 plus an approval whose next head went red, because those are the ordinary waits (issue #4919, maintainer decision 1).
    private function ordinaryWaits(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $fixture->publishRound(self::PULL.'1', $this->changes());
        $fixture->recordRedCi(self::PULL.'1', SampleIdentity::HEAD);
        $fixture->publishRound(self::PULL.'2', $this->changes());
        $fixture->publishRound(self::PULL.'3', $this->approval());
        $fixture->publishRound(self::PULL.'4', $this->approval(), new Labels('maintainer-merge'));
        $fixture->publishRound(self::PULL.'5', $this->approval());
        $fixture->recordRedCi(self::PULL.'5', SampleIdentity::NEW_HEAD);
        $this->listedOpen(self::PULL.'1', self::PULL.'2', self::PULL.'3', self::PULL.'4', self::PULL.'5');
    }

    // Stored as a watcher pass stores its listing, because the board reads the status only for a pull request listed open.
    private function listedOpen(string ...$pulls): void
    {
        $listings = self::getContainer()->get(SeenListings::class);
        self::assertInstanceOf(SeenListings::class, $listings);
        $listings->record('alpha', array_map(static fn (string $pull): OpenChange => new OpenChange(new ChangeId($pull), new CommitId(SampleIdentity::HEAD), new DateTimeImmutable('2026-12-11 18:00:00')), array_values($pulls)), null);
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
