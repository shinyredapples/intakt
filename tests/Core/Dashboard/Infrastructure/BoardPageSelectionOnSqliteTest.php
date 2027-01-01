<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\BoardColumnPage;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewerOutcome;
use Intakt\Core\Dashboard\Domain\ReviewerProgress;
use Intakt\Core\Dashboard\Domain\WorkingCard;
use Intakt\Core\Dashboard\Infrastructure\BoardCardRead;
use Intakt\Core\Dashboard\Infrastructure\BoardCardRows;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Subjects;
use Intakt\Core\Ledger\Domain\EventRecord;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use Pdo\Sqlite;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

// On the ledger the database stores, read through the board's own diff-free card read, because the selection must hold on the cards the page really gets: a busy project fills the first page across every project, and a quieter one has more cards than fit on its own first page.
#[Group('persistence')]
#[CoversClass(Board::class)]
#[CoversClass(BoardColumnPage::class)]
#[CoversClass(LedgerReviewPages::class)]
#[CoversClass(BoardCardRead::class)]
#[CoversClass(BoardCardRows::class)]
#[CoversClass(LedgerRounds::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
#[UsesClass(Subjects::class)]
final class BoardPageSelectionOnSqliteTest extends KernelTestCase
{
    private const int BUSY_DONE = 14;
    private const int QUIET_DONE = 15;
    private const int BUSY_RUNNING = 13;

    private MockClock $clock;

    private DoctrineLedger $ledger;

    // The board reads through it, so a test can append rows between the board's reads.
    private LedgerAppendingBeforeAReadFrom $reads;

    /** @var array<string, string> */
    private array $rounds = [];

    /** @var array<string, Uuid> */
    private array $startRows = [];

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

    // Three reviews started in one second, so only the ledger's append order breaks their tie, as on the complete board.
    public function testTheCardReadPlacesOrdersAndCountsEveryColumnAsTheCompleteBoardDoes(): void
    {
        array_map($this->judge(...), $this->startInOneSecond('tied', 3));
        $board = $this->board();
        $complete = $this->pages()->statusBoardOf($this->ledger->readInOrder());

        self::assertSame($this->columnsOf($complete), $this->columnsOf($board));
    }

    public function testTheCardReadNeverReadsTheWholeLedger(): void
    {
        $this->seed();
        $queries = $this->queries();
        $queries->reset();

        $this->shownFirstPages($this->pages()->cardRead());

        self::assertSame([], array_values(array_filter($this->ledgerReadsIn($queries), static fn (array $query): bool => !str_contains($query[0], ' WHERE '))));
    }

    // quiet-4 is the oldest card any first page shows, and quiet-1 to quiet-3 before it are on none, so the history read starts at quiet-4's start row.
    public function testTheShownCardsHistoryIsReadFromTheOldestShownStartOn(): void
    {
        $this->seed();
        $read = $this->pages()->cardRead();
        $queries = $this->queries();
        $queries->reset();

        $this->shownFirstPages($read);

        // SQLite and MySQL bind an id as its bytes, PostgreSQL as its text, so both forms are compared.
        $bound = array_merge([], ...array_map(static fn (array $query): array => $query[1], $this->ledgerReadsIn($queries)));
        $isBound = static fn (Uuid $row): bool => in_array($row->toBinary(), $bound, true) || in_array($row->toRfc4122(), $bound, true);
        self::assertSame([true, false], [$isBound($this->startRows['quiet-4']), $isBound($this->startRows['quiet-1'])]);
    }

    // Only the settled row carries the call's tokens and it names the call alone, so the shown card has a cost only when the read follows its call from the row that ties the call to its round.
    public function testAShownCardIsPricedFromItsCallsSettledRowThatNamesOnlyTheCall(): void
    {
        $this->seed();

        $board = $this->shownFirstPages($this->pages()->cardRead());

        self::assertNotEquals(Cost::none(), $this->cardOf($board, 'quiet-4')->latest()->cost);
    }

    // The older review's rows come before every shown card's start, so the read must not compare their text at all; a read that searched the payloads for the shown rounds compared each of them (#4859).
    public function testTheShownCardsHistoryReadInspectsNoPayloadOfAReviewOffEveryPage(): void
    {
        if (!$this->onSqlite()) {
            self::markTestSkipped('Counting payload comparisons needs a SQLite user function; this engine has none.');
        }

        [$older] = $this->start('widgets', 1, 'older');
        $this->judge($older);
        for ($reviewer = 0; $reviewer < 300; ++$reviewer) {
            $this->append(LedgerEventKind::ReviewerStarted, ['round' => $older, 'reviewer' => 'older-'.$reviewer, 'role' => 'correctness', 'tier' => 'standard', 'model' => 'model-a']);
        }
        array_map($this->judge(...), $this->start('widgets', Board::PAGE_LIMIT, 'widgets-%d'));
        $inspected = 0;
        $this->sqlite()->createFunction('like', static function (string $pattern, string $payload) use (&$inspected, $older): int {
            $inspected += (int) str_contains($payload, $older);

            return (int) str_contains($payload, trim($pattern, '%'));
        }, 3);
        $read = $this->pages()->cardRead();
        $page = $read->board()->pageOf(BoardColumn::Done);
        $inspected = 0;

        $read->shownWith($page->cards);

        self::assertSame([Board::PAGE_LIMIT + 1, false, 0], [$page->count, in_array('older', $this->changesOf($page), true), $inspected]);
    }

    // quiet-1 is on no first page, and its reviewers restarted after every shown card's start, so a read of the starts by kind from the oldest shown start would read them too (#4859).
    public function testTheShownCardsReviewerStartsAreReadByTheirRoundsAloneLeavingAnOffPageReviewsStartsUnread(): void
    {
        $this->seed();
        for ($reviewer = 0; $reviewer < 30; ++$reviewer) {
            $this->startReviewer($this->rounds['quiet-1'], 'quiet-1-again-'.$reviewer, 'model-a');
        }
        $read = $this->pages()->cardRead();
        $queries = $this->queries();
        $queries->reset();

        $this->shownFirstPages($read);

        $startReads = array_values(array_filter($this->ledgerReadsIn($queries), static fn (array $query): bool => in_array(LedgerEventKind::ReviewerStarted->value, self::boundIn($query), true)));
        $bound = array_merge([], ...array_map(self::boundIn(...), $this->ledgerReadsIn($queries)));
        self::assertSame([[], true, false], [
            array_filter($startReads, static fn (array $query): bool => !str_contains($query[0], 'subject')),
            in_array($this->rounds['quiet-4'], $bound, true),
            in_array($this->rounds['quiet-1'], $bound, true),
        ]);
    }

    public function testAShownCardKeepsAReviewerStartStoredBeforeTheLedgerHadASubject(): void
    {
        [$round] = $this->start('widgets', 1, 'legacy');
        $this->append(LedgerEventKind::ReviewerStarted, ['round' => $round, 'reviewer' => 'unsubjected', 'role' => 'correctness', 'tier' => 'standard', 'model' => 'model-b']);

        $board = $this->shownFirstPages($this->pages()->cardRead());

        self::assertContains('unsubjected', array_map(static fn (ReviewerOutcome $outcome): string => $outcome->id, $this->cardOf($board, 'legacy')->latest()->outcomes));
    }

    // quiet-1 is on no first page and its reviewer fails after every shown card's start, so a read of the reviewer rows by kind from the oldest shown start would load that failure (#4859).
    public function testTheShownCardsHistoryLoadsNoReviewerRowOfAnOffPageRoundAppendedAfterThem(): void
    {
        $this->seed();
        $this->failReviewer($this->rounds['quiet-1'], 'quiet-1-reviewer');
        $loaded = $this->failuresLoadedOf($this->rounds['quiet-1']);

        $this->shownFirstPages($this->pages()->cardRead());

        self::assertSame(0, $loaded());
    }

    // On the migrated schema, because a seek that only the entity mapping's index allows would still scan the off-page reviewer rows by kind and position on an install (#4859 review).
    public function testTheShownCardsHistoryReadSeeksTheirRoundsThroughTheSubjectIndexOfTheMigratedSchema(): void
    {
        if (!$this->onSqlite()) {
            self::markTestSkipped('The query plan is read with SQLite\'s EXPLAIN QUERY PLAN; this engine words its plan otherwise.');
        }

        $this->seed();
        for ($reviewer = 0; $reviewer < 30; ++$reviewer) {
            $this->failReviewer($this->rounds['quiet-1'], 'quiet-1-again-'.$reviewer);
        }
        $read = $this->pages()->cardRead();
        $queries = $this->queries();
        $queries->reset();

        $this->shownFirstPages($read);

        $found = array_find(array_merge([], ...array_values(array_filter($queries->getData(), is_array(...)))), static fn (mixed $query): bool => is_array($query) && is_string($query['sql'] ?? null) && str_contains($query['sql'], 'ledger_event') && in_array(LedgerEventKind::ReviewerFailed->value, self::boundIn([$query['sql'], array_values((array) ($query['params'] ?? []))]), true));
        self::assertIsArray($found);
        /** @var array{sql: string, params: list<mixed>, types: list<ParameterType|string>} $history */
        $history = $found;
        $connection = self::getContainer()->get('doctrine')->getConnection();
        self::assertInstanceOf(Connection::class, $connection);
        $plan = implode(', ', array_map(static fn (mixed $detail): string => is_string($detail) ? $detail : '', array_column($connection->fetchAllAssociative('EXPLAIN QUERY PLAN '.$history['sql'], $history['params'], $history['types']), 'detail')));
        self::assertStringContainsString('USING INDEX ledger_event_subject (kind=? AND subject=? AND position>?)', $plan, $plan);
        self::assertStringNotContainsString('ledger_event_kind_position', $plan, $plan);
    }

    public function testAShownCardsReviewerFailureAppendedAboutItsRoundIsOnTheCard(): void
    {
        $this->seed();
        $this->failReviewer($this->rounds['quiet-4'], 'quiet-4-reviewer');

        $board = $this->shownFirstPages($this->pages()->cardRead());

        self::assertSame([ReviewerProgress::Failed], array_map(static fn (ReviewerOutcome $outcome): ReviewerProgress => $outcome->progress, $this->cardOf($board, 'quiet-4')->latest()->outcomes));
    }

    // The failure is stamped ten seconds after the restart that follows it, as on a host whose clock stepped back, so only the ledger's own order tells the restart came last.
    public function testAReviewerRestartedAfterAFailureStampedLaterIsRunningOnTheShownCard(): void
    {
        [$round] = $this->start('widgets', 1, 'skewed');
        $this->clock->sleep(10);
        $this->failReviewer($round, 'skewed-reviewer');
        $this->clock->modify('-10 seconds');
        $this->startReviewer($round, 'skewed-reviewer', 'model-b');

        $board = $this->shownFirstPages($this->pages()->cardRead());

        $outcome = array_find($this->cardOf($board, 'skewed')->latest()->outcomes, static fn (ReviewerOutcome $outcome): bool => 'skewed-reviewer' === $outcome->id);
        self::assertInstanceOf(ReviewerOutcome::class, $outcome);
        self::assertSame([ReviewerProgress::Running, 'model-b'], [$outcome->progress, $outcome->model]);
    }

    // The reviewer starts and fails after the cards are placed and before their history is read, so a history read in two steps would pick up the failure without the start and its model.
    public function testAReviewerThatStartsAndFailsWhileTheBoardReadsKeepsItsModelOnTheShownCard(): void
    {
        [$round] = $this->start('widgets', 1, 'meanwhile');
        $this->reads->beforeTheNextReadFrom(function () use ($round): void {
            $this->startReviewer($round, 'meanwhile-reviewer', 'model-b');
            $this->failReviewer($round, 'meanwhile-reviewer');
        });

        $board = $this->shownFirstPages($this->pages()->cardRead());

        $outcome = array_find($this->cardOf($board, 'meanwhile')->latest()->outcomes, static fn (ReviewerOutcome $outcome): bool => 'meanwhile-reviewer' === $outcome->id);
        self::assertInstanceOf(ReviewerOutcome::class, $outcome);
        self::assertSame([ReviewerProgress::Failed, 'model-b'], [$outcome->progress, $outcome->model]);
    }

    // The failure was stored before reviewer rows carried a subject and the restart after it with one, so the card holds the reviewer's rows in the ledger's order only when one read returns both in it.
    public function testAReviewerStartedAgainAfterItsFailureIsRunningOnTheShownCard(): void
    {
        [$round] = $this->start('widgets', 1, 'retried');
        $this->append(LedgerEventKind::ReviewerFailed, ['round' => $round, 'reviewer' => 'retried-reviewer', 'role' => 'correctness', 'tier' => 'standard', 'failure' => 'timeout']);
        $this->startReviewer($round, 'retried-reviewer', 'model-b');

        $board = $this->shownFirstPages($this->pages()->cardRead());

        $outcome = array_find($this->cardOf($board, 'retried')->latest()->outcomes, static fn (ReviewerOutcome $outcome): bool => 'retried-reviewer' === $outcome->id);
        self::assertInstanceOf(ReviewerOutcome::class, $outcome);
        self::assertSame([ReviewerProgress::Running, 'model-b'], [$outcome->progress, $outcome->model]);
    }

    public function testACardOffEveryShownPageIsPlacedWithoutItsReviewers(): void
    {
        $this->seed();
        $read = $this->pages()->cardRead();

        $board = $this->shownFirstPages($read);

        self::assertSame([], $this->cardOf($board, 'quiet-1')->latest()->outcomes);
    }

    public function testACardTheNextPageShowsCarriesItsReviewers(): void
    {
        $this->seed();
        $read = $this->pages()->cardRead();

        $board = $read->shownWith($read->board()->pageOf(BoardColumn::Done, 'quiet', 2)->cards);

        self::assertSame(['quiet-1-reviewer'], array_map(static fn (ReviewerOutcome $outcome): string => $outcome->id, $this->cardOf($board, 'quiet-1')->latest()->outcomes));
    }

    public function testARunningReviewOffThePageKeepsItsReviewersOnWorkingNow(): void
    {
        $this->seed();

        $board = $this->shownFirstPages($this->pages()->cardRead());

        self::assertNotContains('busy-run-1', $this->changesOf($board->pageOf(BoardColumn::InReview)));
        self::assertSame(['busy-run-1-reviewer'], array_map(static fn (ReviewerOutcome $outcome): string => $outcome->id, $this->cardOf($board, 'busy-run-1')->latest()->outcomes));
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
        $this->reads = new LedgerAppendingBeforeAReadFrom($this->ledger);
        self::getContainer()->set(Ledger::class, $this->reads);
    }

    // The quiet project's reviews are the oldest, so the busy project's newer ones fill the first page across every project.
    private function board(): Board
    {
        $this->seed();

        return $this->pages()->cardRead()->board();
    }

    private function seed(): void
    {
        array_map($this->judge(...), $this->start('quiet', self::QUIET_DONE, 'quiet-%d'));
        array_map($this->judge(...), $this->start('busy', self::BUSY_DONE, 'busy-%d'));
        $this->start('busy', self::BUSY_RUNNING, 'busy-run-%d');
    }

    private function judge(string $round): void
    {
        $this->append(LedgerEventKind::JudgeDone, ['round' => $round, 'act' => [], 'follow_ups' => []]);
    }

    private function onSqlite(): bool
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $connection = $registry->getConnection();
        self::assertInstanceOf(Connection::class, $connection);

        return $connection->getNativeConnection() instanceof Sqlite;
    }

    // A second apart, so the board's newest-first order is the order they started in.
    /**
     * @return list<string>
     */
    private function start(string $project, int $changes, string $name): array
    {
        $started = [];

        for ($number = 1; $number <= $changes; ++$number) {
            $this->clock->sleep(1);
            $started[] = $this->startOne($project, sprintf($name, $number));
        }

        return $started;
    }

    /**
     * @return list<string>
     */
    private function startInOneSecond(string $project, int $changes): array
    {
        return array_map(fn (int $number): string => $this->startOne($project, $project.'-'.$number), range(1, $changes));
    }

    // With one reviewer and one model call each, the call's settled row naming only its call, as the Ai module records it, so a shown card's history read must also find a row that names only its call.
    private function startOne(string $project, string $change): string
    {
        $round = Uuid::v7()->toRfc4122();
        $call = Uuid::v7()->toRfc4122();
        $this->rounds[$change] = $round;
        $this->startRows[$change] = $this->append(LedgerEventKind::ReviewStarted, ['round' => $round, 'project' => $project, 'reviewers' => 2, 'change' => $change, 'number' => 1]);
        $this->startReviewer($round, $change.'-reviewer', 'model-a');
        $this->append(LedgerEventKind::UsageRecorded, ['call' => $call, 'phase' => 'started', 'project' => $project, 'tier' => 'standard', 'round' => $round, 'model' => 'model-a']);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => $call, 'phase' => 'settled', 'usages' => [['model' => 'model-a', 'prompt' => 40, 'completion' => 6, 'total' => 46]]]);

        return $round;
    }

    // With its round as the subject, because RoundLedger appends a start so and the card read finds the start by that subject.
    private function startReviewer(string $round, string $reviewer, string $model): void
    {
        $this->append(LedgerEventKind::ReviewerStarted, ['round' => $round, 'reviewer' => $reviewer, 'role' => 'correctness', 'tier' => 'standard', 'model' => $model], $round);
    }

    // With its round as the subject, because RoundLedger appends every reviewer row so and the card read finds the shown rounds' rows by that subject.
    private function failReviewer(string $round, string $reviewer): void
    {
        $this->append(LedgerEventKind::ReviewerFailed, ['round' => $round, 'reviewer' => $reviewer, 'role' => 'correctness', 'tier' => 'standard', 'failure' => 'timeout'], $round);
    }

    // Counts the reviewer failures of that round Doctrine turns into records from now on, after clearing the ones the appends left in memory, because a row the query returns but the card then drops still costs its load.
    /**
     * @return Closure(): int
     */
    private function failuresLoadedOf(string $round): Closure
    {
        $manager = self::getContainer()->get('doctrine')->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $manager->clear();
        $loaded = new class($round) {
            public int $count = 0;

            public function __construct(private readonly string $round)
            {
            }

            public function postLoad(PostLoadEventArgs $args): void
            {
                $row = $args->getObject();
                $this->count += (int) ($row instanceof EventRecord && LedgerEventKind::ReviewerFailed === $row->kind() && str_contains($row->payload(), $this->round));
            }
        };
        $manager->getEventManager()->addEventListener([Events::postLoad], $loaded);

        return static fn (): int => $loaded->count;
    }

    /**
     * @param array{string, list<mixed>} $query
     *
     * @return list<mixed>
     */
    private static function boundIn(array $query): array
    {
        return array_merge([], ...array_map(static fn (mixed $value): array => is_array($value) ? array_values($value) : [$value], $query[1]));
    }

    private function pages(): LedgerReviewPages
    {
        $pages = self::getContainer()->get(LedgerReviewPages::class);
        self::assertInstanceOf(LedgerReviewPages::class, $pages);

        return $pages;
    }

    private function cardOf(Board $board, string $change): Review
    {
        $card = array_find(array_merge([], ...array_map($board->cardsIn(...), BoardColumn::cases())), static fn (Review $card): bool => $card->change === $change);
        self::assertInstanceOf(Review::class, $card);

        return $card;
    }

    /**
     * @return list<array{list<string>, int}>
     */
    private function columnsOf(Board $board): array
    {
        return array_map(fn (BoardColumn $column): array => [$this->changesOf($board->pageOf($column)), $board->countOf($column)], BoardColumn::cases());
    }

    private function queries(): DebugDataHolder
    {
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);

        return $queries;
    }

    // Every column's first page, because those are the cards the board page asks to be completed.
    private function shownFirstPages(BoardCardRead $read): Board
    {
        return $read->shownWith(array_merge([], ...array_map(static fn (BoardColumn $column): array => $read->board()->pageOf($column)->cards, BoardColumn::cases())));
    }

    /**
     * @return list<array{string, list<mixed>}>
     */
    private function ledgerReadsIn(DebugDataHolder $queries): array
    {
        $reads = [];

        foreach (array_merge([], ...array_values(array_filter($queries->getData(), is_array(...)))) as $query) {
            $sql = is_array($query) ? $query['sql'] ?? null : null;

            if (is_string($sql) && str_starts_with($sql, 'SELECT') && str_contains($sql, 'ledger_event')) {
                $reads[] = [$sql, array_values((array) ($query['params'] ?? []))];
            }
        }

        return $reads;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function append(LedgerEventKind $kind, array $payload, ?string $subject = null): Uuid
    {
        $id = $this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), $subject))->id;
        self::assertInstanceOf(Uuid::class, $id);

        return $id;
    }

    private function sqlite(): Sqlite
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $connection = $registry->getConnection();
        self::assertInstanceOf(Connection::class, $connection);
        $native = $connection->getNativeConnection();
        self::assertInstanceOf(Sqlite::class, $native);

        return $native;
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
