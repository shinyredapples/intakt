<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Infrastructure\StoredParkedQuestions;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\ParkedTasks;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\ChangeState;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Infrastructure\BoardCardRead;
use Intakt\Core\Dashboard\Infrastructure\BoardCardRows;
use Intakt\Core\Dashboard\Infrastructure\LedgerClosedChanges;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Plugin\Forge\Contract\RoundStatusLabel;
use Intakt\Plugin\Forge\Contract\RoundStatusMirror;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Plugin\Forge\RecordingStatusLabels;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

// On the stored rounds a real round opening writes, diff included, because only the database's own query log shows which columns a read selects.
#[Group('persistence')]
#[CoversClass(LedgerReviewPages::class)]
#[CoversClass(LedgerRounds::class)]
#[CoversClass(BoardCardRows::class)]
#[CoversClass(LedgerClosedChanges::class)]
#[UsesClass(ChangeState::class)]
#[CoversClass(Review::class)]
#[UsesClass(StoredLatestRoundStatus::class)]
#[UsesClass(WatchedHeads::class)]
#[UsesClass(ListedHeads::class)]
#[UsesClass(SeenListings::class)]
#[UsesClass(SeenChange::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(RoundStatusMirror::class)]
#[UsesClass(RoundStatusLabel::class)]
#[UsesClass(ReviewStatus::class)]
#[UsesClass(StoredParkedQuestions::class)]
#[UsesClass(ParkedTasks::class)]
#[UsesClass(BuildRun::class)]
#[UsesClass(BuildQuestion::class)]
#[UsesClass(PullRequestHead::class)]
final class BoardCardsOnSqliteTest extends KernelTestCase
{
    private const string LARGE_DIFF = "diff --git a/src/Thing.php b/src/Thing.php\n@@ -1 +1,1500 @@\n";
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    // Exactly the replay mark's one column, the status read's eight or the three of the replaced heads' read (#5958), so a wildcard, the diff or another column fails.
    private const string REPLAY_READ = '/^SELECT \w+\.replay AS replay_0 FROM review_round \w+ WHERE \w+\.id = \?$/';
    private const string STATUS_READ = '/^SELECT \w+\.id AS id_0, \w+\.change_ref AS change_ref_1, \w+\.state AS state_2, \w+\.published_status AS published_status_3, \w+\.published_status_at AS published_status_at_4, \w+\.published_at AS published_at_5, \w+\.published_owner_findings AS published_owner_findings_6, \w+\.published_owner_findings_at AS published_owner_findings_at_7 FROM review_round \w+ WHERE /';
    private const string REPLACED_HEADS_READ = '/^SELECT \w+\.id AS id_0, \w+\.state AS state_1, \w+\.failure AS failure_2 FROM round_reviewer \w+ INNER JOIN review_round \w+ ON \w+\.round_id = \w+\.id WHERE \w+\.state = \?$/';
    private const string HEAD_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string HEAD_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testTheBoardCardsReadTheirStoredRoundsWithoutTheirDiffs(): void
    {
        $this->twoRoundsOfOneChange();
        $queries = $this->queries();
        $queries->reset();

        $board = $this->everyCardPriced($this->pages()->cardRead());

        self::assertSame(1, $board->countOf(BoardColumn::InReview));
        // Counted exactly, because a read repeated per card or per round would grow the board with the project's history unnoticed.
        self::assertSame([2, 1, 1, 4], $this->narrowReadsIn($queries));
    }

    // Thirteen open reviews and a column page of twelve, so the review left off the page stays on Working now and in the count but reads no replay mark.
    public function testOnlyTheCardsOfAColumnsPageReadTheirReplayMarkWhileWorkingNowListsEveryOpenReview(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        foreach (range(1, 13) as $change) {
            $fixture->startWithDiffAtHead('https://github.com/acme/widgets/pull/'.$change, str_pad((string) $change, 40, 'a'), self::LARGE_DIFF);
        }
        // At the moment the fixture opened them, so none is past its wait yet and every one is still in progress.
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt($fixture->clock->now()->format(DATE_ATOM));
        $queries = $this->queries();
        $queries->reset();

        $read = $this->pages()->cardRead();
        $page = $read->board()->pageOf(BoardColumn::InReview);
        $board = $read->shownWith($page->cards);

        self::assertSame([12, 13, 13], [$this->narrowReadsIn($queries)[0], count($board->workingNow()), $board->countOf(BoardColumn::InReview)]);
        $marked = array_values(array_filter($board->cardsIn(BoardColumn::InReview), static fn (Review $card): bool => $card->latest()->mark instanceof ReplayMark));
        self::assertSame(array_map(static fn (Review $card): string => $card->latest()->round, $page->cards), array_map(static fn (Review $card): string => $card->latest()->round, $marked));
        self::assertSame(0, count(array_filter($this->storedRoundReadsIn($queries), static fn (string $sql): bool => 1 === preg_match('/\bdiff\b/', $sql))));
    }

    public function testTheLatestRoundOfABoardCardOpensItsWholeReview(): void
    {
        $this->twoRoundsOfOneChange();
        $card = $this->everyCardPriced($this->pages()->cardRead())->cardsIn(BoardColumn::InReview)[0];

        $review = $this->pages()->reviewOf($card->latest()->round);

        self::assertSame(array_map(static fn (ReviewedRound $round): string => $round->round, $card->rounds), array_map(static fn (ReviewedRound $round): string => $round->round, $review->rounds ?? []));
    }

    // Stands in for the pull requests of 2026-12-11 that wrongly showed waiting on you: none of these asks the owner anything, so the label and the column agree on another status.
    /**
     * @param array<string, Verdict> $verdicts
     * @param list<string>           $labels
     */
    #[DataProvider('publishedStateClasses')]
    public function testAPublishedPullRequestKeepsItsInReviewLabelAndLeavesWaitingOnYouEmpty(array $verdicts, array $labels, BoardColumn $column): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->publishedRound($fixture, $verdicts);
        $recorded = new RecordingStatusLabels($labels);

        new RoundStatusMirror($fixture->latestStatus(), new LockFactory(new InMemoryStore()), new NullLogger(), $recorded)->reconcile('alpha', new ChangeId(self::PULL));
        $board = $this->everyCardPriced($this->pages()->cardRead());

        self::assertSame([$labels, 1], [$recorded->labels, $board->countOf($column)]);
        self::assertSame(0, $board->countOf(BoardColumn::WaitingOnYou));
    }

    // Apart from the three above, because these add the watcher's CI lines after the publication: the state class of 2026-12-11 with red CI on the head (the audit failures) and an approval whose CI turned red.
    /**
     * @param array<string, Verdict> $verdicts
     * @param list<LedgerEventKind>  $ciLines
     */
    #[DataProvider('redCiStateClasses')]
    public function testRedCiOnAPublishedPullRequestKeepsItsInReviewLabelAndLeavesWaitingOnYouEmpty(array $verdicts, array $ciLines, BoardColumn $column): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->publishedRound($fixture, $verdicts);
        foreach ($ciLines as $kind) {
            $this->watcherLine($fixture, $kind);
        }
        $recorded = new RecordingStatusLabels(['status:in-review']);

        new RoundStatusMirror($fixture->latestStatus(), new LockFactory(new InMemoryStore()), new NullLogger(), $recorded)->reconcile('alpha', new ChangeId(self::PULL));
        $board = $this->everyCardPriced($this->pages()->cardRead());

        self::assertSame([['status:in-review'], 1], [$recorded->labels, $board->countOf($column)]);
        self::assertSame(0, $board->countOf(BoardColumn::WaitingOnYou));
    }

    // Because it is the one case that asks the owner: an approved protected head that waits for the owner's approval.
    public function testAPublishedOwnerAskGivesTheWaitingOnYouLabelAndColumn(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->askedAt($fixture, SampleIdentity::HEAD);
        $this->publishedRound($fixture, [], HeadStatus::Pending);
        $recorded = new RecordingStatusLabels(['status:in-review']);

        new RoundStatusMirror($fixture->latestStatus(), new LockFactory(new InMemoryStore()), new NullLogger(), $recorded)->reconcile('alpha', new ChangeId(self::PULL));

        self::assertSame([['status:waiting-on-you'], 1], [$recorded->labels, $this->everyCardPriced($this->pages()->cardRead())->countOf(BoardColumn::WaitingOnYou)]);
    }

    // Through the one shared status, so the label and the column cannot disagree, for an owner-only finding beside an approval and an owner floor finding beside a request for changes.
    #[DataProvider('ownerFindingKinds')]
    public function testAnOpenOwnerFindingOnTheListedHeadGivesTheWaitingOnYouLabelAndColumn(HeadStatus $published): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->ownerRound($fixture, $published);

        $this->listedAt(self::HEAD_A);

        self::assertSame([['status:waiting-on-you'], 1], $this->labelAndWaitingCards($fixture));
    }

    /**
     * @param list<string> $labels
     */
    #[DataProvider('ownerFindingsSettled')]
    public function testTheOwnersApprovalAtTheSameHeadMovesTheLabelAndTheColumnOn(HeadStatus $published, array $labels, BoardColumn $column): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->ownerRound($fixture, $published);
        $this->listedAt(self::HEAD_A);

        new WatcherLedger($fixture->ledger())->ownerDecided('alpha', $this->openAt(self::HEAD_A), new OwnerHeadDecision(OwnerDecisionKind::Approval, new DateTimeImmutable('2026-12-15T12:00:00+00:00')));

        self::assertSame([$labels, 0], $this->labelAndWaitingCards($fixture));
        self::assertSame(1, $this->everyCardPriced($this->pages()->cardRead())->countOf($column));
    }

    // Listed only, with no watcher state line, because a replacement head waiting for a lane has none yet.
    public function testAReplacementHeadListedWithoutAStateLineEndsTheWaitForTheLabelAndTheColumn(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->ownerRound($fixture, HeadStatus::Success);
        $this->listedAt(self::HEAD_A);

        $this->listedAt(self::HEAD_B);

        self::assertSame([['status:in-review'], 0], $this->labelAndWaitingCards($fixture));
    }

    public function testAHeadListedAgainAfterAPendingLineOfTheHeadBetweenWaitsOnYouAgain(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->ownerRound($fixture, HeadStatus::Success);
        $this->listedAt(self::HEAD_A);
        $this->listedAt(self::HEAD_B);
        self::assertTrue($fixture->ledger()->append(new LedgerEvent(LedgerEventKind::HeadPending, json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD_B], JSON_THROW_ON_ERROR), 'watch:alpha'))->succeeded());

        $this->listedAt(self::HEAD_A);

        self::assertSame([['status:waiting-on-you'], 1], $this->labelAndWaitingCards($fixture));
    }

    /**
     * @return iterable<string, array{HeadStatus}>
     */
    public static function ownerFindingKinds(): iterable
    {
        yield 'owner-only finding under an approval' => [HeadStatus::Success];
        yield 'owner floor finding under a request for changes' => [HeadStatus::Failure];
    }

    /**
     * @return iterable<string, array{HeadStatus, list<string>, BoardColumn}>
     */
    public static function ownerFindingsSettled(): iterable
    {
        yield 'owner-only finding under an approval' => [HeadStatus::Success, ['status:in-review'], BoardColumn::Done];
        yield 'owner floor finding under a request for changes' => [HeadStatus::Failure, ['status:in-review'], BoardColumn::InReview];
    }

    // Placed by the judge's call, as before the upgrade, until its next publication keeps the status.
    public function testARequestForChangesPublishedBeforeTheUpgradeIsDoneWithoutAWrite(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->publishedRound($fixture, ['Look at part 1.' => new Verdict(Decision::Changes, [self::p1()], [], [])]);
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE review_round SET published_status = NULL, published_status_at = NULL');
        $queries = $this->queries();
        $queries->reset();

        $board = $this->everyCardPriced($this->pages()->cardRead());

        self::assertSame([0, 1], [$board->countOf(BoardColumn::InReview), $board->countOf(BoardColumn::Done)]);
        self::assertSame([1, 1, 0, 2], $this->narrowReadsIn($queries));
    }

    public function testARequestForChangesWhosePullRequestClosedIsDone(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->publishedRound($fixture, ['Look at part 1.' => new Verdict(Decision::Changes, [self::p1()], [], [])]);

        $this->forgetTheHead($fixture);
        $board = $this->everyCardPriced($this->pages()->cardRead());

        self::assertSame([0, 1], [$board->countOf(BoardColumn::InReview), $board->countOf(BoardColumn::Done)]);
    }

    public function testAnOwnerAskWhosePullRequestMergedIsDone(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->askedAt($fixture, SampleIdentity::HEAD);
        $this->publishedRound($fixture, [], HeadStatus::Pending);
        self::assertSame(1, $this->everyCardPriced($this->pages()->cardRead())->countOf(BoardColumn::WaitingOnYou));

        $this->forgetTheHead($fixture);
        $board = $this->everyCardPriced($this->pages()->cardRead());

        self::assertSame([0, 1], [$board->countOf(BoardColumn::WaitingOnYou), $board->countOf(BoardColumn::Done)]);
    }

    public function testAPullRequestReopenedWithANewRoundAfterItsHeadWasForgottenIsNotClosed(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->forgetTheHead($fixture);

        $this->askedAt($fixture, SampleIdentity::HEAD);
        $this->publishedRound($fixture, [], HeadStatus::Pending);

        self::assertSame(1, $this->everyCardPriced($this->pages()->cardRead())->countOf(BoardColumn::WaitingOnYou));
    }

    // Both boards, because the status's waiting_for_owner lists the Waiting on you cards of statusBoardOf() while the board page reads cardReadOf(), each on the snapshot its caller read.
    public function testABoardFromALedgerSnapshotWithoutTheStoredLatestRoundIgnoresItsStatus(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->publishedRound($fixture, ['Look at part 1.' => new Verdict(Decision::Changes, [self::p1()], [], [])]);
        $snapshot = $fixture->ledger()->readInOrder();
        $this->askedAt($fixture, SampleIdentity::HEAD);
        $this->publishedRound($fixture, [], HeadStatus::Pending);
        self::assertSame(1, $this->everyCardPriced($this->pages()->cardRead())->countOf(BoardColumn::WaitingOnYou));

        $cards = $this->everyCardPriced($this->pages()->cardReadOf($snapshot));
        $status = $this->pages()->statusBoardOf($snapshot);

        self::assertSame([0, 1], [$cards->countOf(BoardColumn::WaitingOnYou), $cards->countOf(BoardColumn::Done)]);
        self::assertSame([], $status->cardsIn(BoardColumn::WaitingOnYou));
    }

    // Ledger first and status after the publication, because a board read racing a publication takes them in that order (decision 1 of the fourth round on #4932); the open round then shows the owner ask early, as the label does.
    public function testAnOpenRoundOfALedgerSnapshotShowsItsOwnerAskPublishedAfterTheSnapshotEarly(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $judgeAndPublish = $this->openedRound($fixture, []);
        $this->askedAt($fixture, SampleIdentity::HEAD);
        $snapshot = $fixture->ledger()->readInOrder();
        self::assertSame(1, $this->everyCardPriced($this->pages()->cardReadOf($snapshot))->countOf(BoardColumn::InReview));

        $judgeAndPublish(HeadStatus::Pending);

        self::assertSame([1, 1], [$this->everyCardPriced($this->pages()->cardReadOf($snapshot))->countOf(BoardColumn::WaitingOnYou), $this->everyCardPriced($this->pages()->cardRead())->countOf(BoardColumn::WaitingOnYou)]);
    }

    // The first round started after the rework run parked its question on the listed head, and one label set across both reconciliations, so the second proves the waiting label is taken off again.
    public function testAReworkQuestionOnTheListedHeadWaitsOnYouFromTheFirstRoundUntilALaterBuildClearsIt(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->listedAt(self::HEAD_A);
        $parked = $this->parkedTasks($fixture);
        $this->reworkQuestionAt($parked, self::HEAD_A);
        $this->openedRound($fixture, []);
        $labels = new RecordingStatusLabels(['status:in-review']);
        $asked = $this->statusLabelAndColumn($fixture, $labels);

        $parked->clear(new BuildRun('alpha', 7, Uuid::v7()->toRfc4122()));

        self::assertSame([ReviewStatus::WaitingOnYou, ['status:waiting-on-you'], BoardColumn::WaitingOnYou], $asked);
        self::assertSame([ReviewStatus::InReview, ['status:in-review'], BoardColumn::InReview], $this->statusLabelAndColumn($fixture, $labels));
    }

    public function testAReworkQuestionOnTheHeadOfARequestForChangesWaitsOnYouUntilALaterBuildClearsIt(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->publishedRound($fixture, ['Look at part 1.' => new Verdict(Decision::Changes, [self::p1()], [], [])]);
        $this->listedAt(self::HEAD_A);
        $parked = $this->parkedTasks($fixture);
        $this->reworkQuestionAt($parked, self::HEAD_A);
        $labels = new RecordingStatusLabels(['status:in-review']);
        $asked = $this->statusLabelAndColumn($fixture, $labels);

        $parked->clear(new BuildRun('alpha', 7, Uuid::v7()->toRfc4122()));

        self::assertSame([ReviewStatus::WaitingOnYou, ['status:waiting-on-you'], BoardColumn::WaitingOnYou], $asked);
        self::assertSame([ReviewStatus::WithBuilder, ['status:in-review'], BoardColumn::InReview], $this->statusLabelAndColumn($fixture, $labels));
    }

    public function testAReworkQuestionOnAHeadTheListingReplacedLeavesTheCardInReview(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $this->listedAt(self::HEAD_B);
        $this->reworkQuestionAt($this->parkedTasks($fixture), self::HEAD_A);
        $this->openedRound($fixture, []);

        self::assertSame([ReviewStatus::InReview, ['status:in-review'], BoardColumn::InReview], $this->statusLabelAndColumn($fixture, new RecordingStatusLabels(['status:in-review'])));
    }

    // Judged and published between the card read's placement and the read of the shown cards' reviewers, so only the later read could see them; the card stays where it was placed.
    public function testAJudgmentPublishedAfterTheCardsWerePlacedLeavesTheShownCardInItsPlacedColumn(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $judgeAndPublish = $this->openedRound($fixture, []);
        $this->askedAt($fixture, SampleIdentity::HEAD);
        $read = $this->pages()->cardRead();

        $judgeAndPublish(HeadStatus::Pending);
        $board = $this->everyCardPriced($read);

        self::assertSame([1, 0, null], [$board->countOf(BoardColumn::InReview), $board->countOf(BoardColumn::WaitingOnYou), $board->cardsIn(BoardColumn::InReview)[0]->latest()->checkedAt]);
    }

    /**
     * @return iterable<string, array{array<string, Verdict>, list<string>, BoardColumn}>
     */
    public static function publishedStateClasses(): iterable
    {
        yield 'changes verdict with a P1 the builder fixes' => [['Look at part 1.' => new Verdict(Decision::Changes, [self::p1()], [], [])], ['status:in-review'], BoardColumn::InReview];
        yield 'approved head waiting for the automated approval job' => [[], ['status:in-review'], BoardColumn::Done];
        yield 'approved head carrying maintainer-merge and landing' => [[], ['maintainer-merge', 'status:in-review'], BoardColumn::Done];
    }

    /**
     * @return iterable<string, array{array<string, Verdict>, list<LedgerEventKind>, BoardColumn}>
     */
    public static function redCiStateClasses(): iterable
    {
        // A pending line before the red one in the same second, so only the append order makes red CI the newest state.
        yield 'changes verdict with red CI on the head' => [['Look at part 1.' => new Verdict(Decision::Changes, [self::p1()], [], [])], [LedgerEventKind::HeadPending, LedgerEventKind::HeadRed], BoardColumn::InReview];
        yield 'approved head whose CI turned red' => [[], [LedgerEventKind::HeadRed], BoardColumn::InReview];
        yield 'approved head whose red CI a newer pending run replaced' => [[], [LedgerEventKind::HeadRed, LedgerEventKind::HeadPending], BoardColumn::Done];
    }

    private function twoRoundsOfOneChange(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        // Under 64 KiB, because the group also runs on MySQL and MariaDB, whose TEXT column holds no more.
        $diff = self::LARGE_DIFF.str_repeat("+a line of the change under review\n", 1500);
        $fixture->startWithDiffAtHead(RoundFixture::CHANGE, str_repeat('a', 40), $diff);
        $fixture->startWithDiffAtHead(RoundFixture::CHANGE, str_repeat('b', 40), $diff);
    }

    private static function p1(): Finding
    {
        return new Finding('F1', Severity::P1, 'src/Thing.php', 3, null, 'The thing breaks on an empty list.', FixableBy::Builder, false, null, null);
    }

    // Appended as ChangedHeads writes it, because the board learns of a closed pull request only from that line.
    private function forgetTheHead(RoundFixture $fixture): void
    {
        self::assertTrue($fixture->ledger()->append(new LedgerEvent(LedgerEventKind::HeadForgotten, json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => str_repeat('c', 40)], JSON_THROW_ON_ERROR), 'alpha'))->succeeded());
    }

    // Recorded with the status the publication would send (or the one given, as an owner ask sends pending), so the stored round holds what the forge took; only this round's messages are delivered, so a second call opens and judges a second round.
    /**
     * @param array<string, Verdict> $verdicts
     */
    private function publishedRound(RoundFixture $fixture, array $verdicts, ?HeadStatus $status = null): void
    {
        $this->openedRound($fixture, $verdicts)($status);
    }

    // The judging and publication handed back undone, so a test can read the ledger while the round is open and only then let the judge call it and the forge take it.
    /**
     * @param array<string, Verdict> $verdicts
     *
     * @return Closure(?HeadStatus): void
     */
    private function openedRound(RoundFixture $fixture, array $verdicts): Closure
    {
        $vendor = new VerdictPerRole($verdicts);
        $sent = count($fixture->bus->messages);
        $judged = count($fixture->judgings());
        $roundId = $fixture->startFor(self::PULL, $fixture->bus, 2);

        return function (?HeadStatus $status) use ($fixture, $vendor, $sent, $judged, $roundId): void {
            foreach (array_slice($fixture->bus->messages, $sent) as $message) {
                $fixture->deliver($message, $vendor);
            }
            foreach (array_slice($fixture->judgings(), $judged) as $judging) {
                $fixture->judge($vendor)($judging);
            }

            $rounds = $fixture->transactions();
            $round = $rounds->stored($roundId);
            $verdictsForTheLoop = new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $fixture->findingStore(), new RoundLedgerReading($fixture->ledger(), $fixture->ledgerPayloads(), new ConfiguredPrices([])), new ChangeDecision());
            $rounds->recordPublication($round, $status ?? $verdictsForTheLoop->of($round)->status, OwnerFindings::None);
        };
    }

    // At head A, because the owner findings wait only at the head the listing holds, and stored as the publication records them, so the shared status reads them as an install does.
    private function ownerRound(RoundFixture $fixture, HeadStatus $published): string
    {
        $vendor = new VerdictPerRole([]);
        $roundId = $fixture->startAtHead(self::PULL, self::HEAD_A);
        foreach ($fixture->bus->messages as $message) {
            $fixture->deliver($message, $vendor);
        }
        foreach ($fixture->judgings() as $judging) {
            $fixture->judge($vendor)($judging);
        }
        $rounds = $fixture->transactions();
        $rounds->recordPublication($rounds->stored($roundId), $published, OwnerFindings::Open);

        return $roundId;
    }

    // As the watcher's listing records it, so a later listing moves the pull request to its new head.
    private function listedAt(string $head): void
    {
        new SeenListings(self::getContainer()->get(EntityManagerInterface::class), new LockFactory(new InMemoryStore()))->record('alpha', [$this->openAt($head)], null);
    }

    // The head listed and its ask recorded as the publisher writes it, because a pending publication waits on the owner only while the ledger holds the ask for the listed head.
    private function askedAt(RoundFixture $fixture, string $head): void
    {
        $this->listedAt($head);
        $fixture->askTheOwnerAt(self::PULL, $head, Uuid::v7()->toRfc4122());
    }

    private function openAt(string $head): OpenChange
    {
        return new OpenChange(new ChangeId(self::PULL), new CommitId($head), new DateTimeImmutable('2026-12-15 12:00:00', new DateTimeZone('UTC')));
    }

    // Both read after the same state, because the label and the column must agree on it.
    /**
     * @return array{list<string>, int}
     */
    private function labelAndWaitingCards(RoundFixture $fixture): array
    {
        $recorded = new RecordingStatusLabels(['status:in-review']);
        new RoundStatusMirror($fixture->latestStatus(), new LockFactory(new InMemoryStore()), new NullLogger(), $recorded)->reconcile('alpha', new ChangeId(self::PULL));

        return [$recorded->labels, $this->everyCardPriced($this->pages()->cardRead())->countOf(BoardColumn::WaitingOnYou)];
    }

    // On the install's connection and ledger, as a build parks and clears a task, so the shared status reads the row the build wrote.
    private function parkedTasks(RoundFixture $fixture): ParkedTasks
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);

        return new ParkedTasks(self::getContainer()->get(EntityManagerInterface::class)->getConnection(), $fixture->ledger(), $doctrine, new MockClock('2026-12-15 12:00:00 UTC'));
    }

    // Parked by a run that names the head, because only a rework run accepted for that head stores one.
    private function reworkQuestionAt(ParkedTasks $parked, string $head): void
    {
        $run = new BuildRun('alpha', 7, Uuid::v7()->toRfc4122(), pullRequestHead: new PullRequestHead(new ChangeId(self::PULL), new CommitId($head)));

        $parked->park($run, BuildQuestion::fromHandedBack('{"question":"Keep the old flag?","choices":["keep","drop"],"recommendation":"keep"}'), null);
    }

    // All three read after the same state, because the label and the column must agree with the shared status.
    /**
     * @return array{?ReviewStatus, list<string>, ?BoardColumn}
     */
    private function statusLabelAndColumn(RoundFixture $fixture, RecordingStatusLabels $labels): array
    {
        new RoundStatusMirror($fixture->latestStatus(), new LockFactory(new InMemoryStore()), new NullLogger(), $labels)->reconcile('alpha', new ChangeId(self::PULL));
        $board = $this->everyCardPriced($this->pages()->cardRead());

        return [$fixture->latestStatus()->of('alpha', self::PULL), $labels->labels, array_find(BoardColumn::cases(), static fn (BoardColumn $column): bool => 1 === $board->countOf($column))];
    }

    // Shaped as the watcher writes what CI said of the head, because WatchedHeads reads the project and the pull request from the payload.
    private function watcherLine(RoundFixture $fixture, LedgerEventKind $kind): void
    {
        self::assertTrue($fixture->ledger()->append(new LedgerEvent($kind, json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => str_repeat('c', 40)], JSON_THROW_ON_ERROR), 'watch:alpha'))->succeeded());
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

    // Every card priced and marked, as a page that shows every card would read it, so a card's cost and mark are checked whatever page it falls on.
    private function everyCardPriced(BoardCardRead $read): Board
    {
        return $read->shownWith(array_merge([], ...array_map($read->board()->cardsIn(...), BoardColumn::cases())));
    }

    // Replay mark reads, status reads, reads of the replaced heads, and every read of review_round, so a fourth kind or a repeated read shows in the total.
    /**
     * @return array{int, int, int, int}
     */
    private function narrowReadsIn(DebugDataHolder $queries): array
    {
        $reads = $this->storedRoundReadsIn($queries);

        return [
            count(array_filter($reads, static fn (string $sql): bool => 1 === preg_match(self::REPLAY_READ, $sql))),
            count(array_filter($reads, static fn (string $sql): bool => 1 === preg_match(self::STATUS_READ, $sql))),
            count(array_filter($reads, static fn (string $sql): bool => 1 === preg_match(self::REPLACED_HEADS_READ, $sql))),
            count($reads),
        ];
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
