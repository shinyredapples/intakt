<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Dashboard\UseCase\ListReviews\ListReviewsController;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Intakt\Core\Review\Contract\CatchUpRunRequested;
use Intakt\Core\Review\Contract\CatchUpState;
use Intakt\Core\Review\Contract\CatchUpTaskSettled;
use Intakt\Core\Review\Contract\CatchUpTaskUnfiled;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\FollowUpNote;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpHistory;
use Intakt\Core\Review\UseCase\RunCatchUp\DueCatchUps;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\DomCrawler\Crawler;

// Rows written by the writer of the landing and the runs, because the page must read what they really store.
#[CoversClass(ListReviewsController::class)]
#[CoversClass(DueCatchUps::class)]
#[CoversClass(CatchUpHistory::class)]
#[CoversClass(CatchUpState::class)]
final class CatchUpsPageTest extends DashboardPageTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/';

    // Told apart by its number, because it is the one change that touches sensitive paths.
    private const string SENSITIVE = '4';

    public function testAnInstallWithoutACatchUpShowsNoCatchUpSection(): void
    {
        self::assertCount(0, $this->page()->filter('#catch-ups'));
    }

    public function testADueCatchUpWaitsToRunAndNamesItsProjectChangeReviewerAndMerge(): void
    {
        $this->due('1');

        $row = $this->page()->filter('#catch-ups tbody tr');

        self::assertSame('alpha', $row->attr('data-project'));
        self::assertSame(
            ['alpha', self::PULL.'1', 'role-1', '2026-10-28 09:00:00 UTC', 'Waiting to run', '0', ''],
            $row->filter('td')->each(static fn (Crawler $cell): string => $cell->text()),
        );
    }

    public function testTheWaitingCatchUpsComeFirstInTheOrderTheyRunAndTheOthersByTheNewestMerge(): void
    {
        $this->ended($this->due('1', 'role-1', -2), Decision::Approve);
        $this->ended($this->due('2', 'role-1', -1), Decision::Approve);
        $this->due('3');
        $this->due(self::SENSITIVE, 'role-1', 1);
        $this->due('3', 'role-2');

        self::assertSame(
            ['4 role-1 Waiting to run', '3 role-1 Waiting to run', '3 role-2 Waiting to run', '2 role-1 Approved', '1 role-1 Approved'],
            $this->rows(),
        );
        self::assertSame(self::PULL.'4 sensitive paths', $this->page()->filter('#catch-ups tbody tr')->first()->filter('td')->eq(1)->text());
    }

    public function testAnApprovingCatchUpShowsItsKeptSuggestionsRedactedAndAsPlainText(): void
    {
        $due = $this->due('1');
        $this->ended($due, Decision::Approve, ['<b>Name</b> the constant.', 'Drop Bearer abcdefgh12345678']);

        $page = $this->page();

        self::assertSame(['1 role-1 Approved'], $this->rows());
        self::assertSame(['<b>Name</b> the constant.', 'Drop [redacted]'], $page->filter('#catch-ups .suggestions li')->each(static fn (Crawler $item): string => $item->text()));
        self::assertCount(0, $page->filter('#catch-ups .suggestions b'));
    }

    public function testARejectionShowsThatItsTaskIsOwedThenWhyItIsNotFiledAndThenItsNumber(): void
    {
        $due = $this->due('1');
        $rejection = $this->ended($due, Decision::Changes, ['Only the task holds this.']);
        $owed = $this->cells(4, 6);

        $this->writer()->catchUpTaskUnfiled(CatchUpTaskUnfiled::of($rejection, 'GitHub answered 403 to a write.', new DateTimeImmutable('2026-10-28T11:00:00+00:00')));
        $unfiled = $this->cells(4, 6);
        $this->writer()->catchUpTaskSettled(CatchUpTaskSettled::filed($rejection, 12));

        self::assertSame(['Changes asked, task not filed yet', ''], $owed);
        self::assertSame(['Changes asked, task not filed yet', 'GitHub answered 403 to a write.'], $unfiled);
        self::assertSame(['Changes asked, task #12 filed', ''], $this->cells(4, 6));
    }

    // Amber means that the owner must act, and Intakt files this task itself.
    public function testATaskThatIntaktStillFilesIsNotMarkedAsWaitingOnTheOwner(): void
    {
        $this->ended($this->due('1'), Decision::Changes);

        self::assertSame('dot idle', $this->page()->filter('#catch-ups tbody .dot')->attr('class'));
    }

    public function testAnApprovalThatStillListsAP1ReadsAsARejection(): void
    {
        $due = $this->due('1');
        $finding = new Finding('A', Severity::P1, 'src/Thing.php', 3, null, 'Fix the guard.', FixableBy::Developer, false, 'The task asks for it.', null);
        $this->writer()->catchUpEnded(new CatchUpEnded($due->round, $due->reviewer, 'run-1', Decision::Approve, [$finding]));

        self::assertSame(['1 role-1 Changes asked, task not filed yet'], $this->rows());
    }

    public function testARejectionWhoseTaskWasRefusedIsAFailedTryThatShowsNothingOfTheReview(): void
    {
        $due = $this->due('1');
        $rejection = $this->ended($due, Decision::Changes, ['Words of the review.']);
        $this->writer()->catchUpTaskSettled(CatchUpTaskSettled::refused($rejection, 'The text still trips the secret scan.'));

        self::assertSame(['Failed, waiting for its retry', 'The text still trips the secret scan.'], $this->cells(4, 6));
        self::assertStringNotContainsString('Words of the review.', $this->page()->filter('#catch-ups')->text());
    }

    public function testACatchUpThatKeepsFailingShowsEachStepUntilItIsGivenUp(): void
    {
        $due = $this->due('1');

        $this->withoutVerdict($due, 'run-1', 'The first answer was no verdict.');
        $retrying = $this->cells(4, 5, 6);
        $this->withoutVerdict($due, 'run-2', 'The second answer was no verdict.');
        $handedOver = $this->cells(4, 5, 6);
        $this->writer()->catchUpRunRequested(new CatchUpRunRequested($due->round, $due->reviewer, 'run-2'));
        $asked = $this->cells(4, 5, 6);
        $this->withoutVerdict($due, 'run-3', 'The third answer was no verdict.');

        self::assertSame(['Failed, waiting for its retry', '1', 'The first answer was no verdict.'], $retrying);
        self::assertSame(['Failed, waiting for the Maintainer', '2', 'The second answer was no verdict.'], $handedOver);
        self::assertSame(['Failed, one more run asked for', '2', 'The second answer was no verdict.'], $asked);
        self::assertSame(['Failed, given up', '3', 'The third answer was no verdict.'], $this->cells(4, 5, 6));
    }

    public function testAnApprovalAfterAFailedTryShowsItsSuggestionAndNoLongerTheFailure(): void
    {
        $due = $this->due('1');
        $this->withoutVerdict($due, 'run-1', 'The first answer was no verdict.');
        $this->writer()->catchUpEnded(new CatchUpEnded($due->round, $due->reviewer, 'run-2', Decision::Approve, followUps: [new FollowUpNote('Name the constant.')]));

        self::assertSame(['Approved', '2', 'Name the constant.'], $this->cells(4, 5, 6));
    }

    public function testABlockedReviewIsAFailedTryThatShowsTheReasonIntaktRecorded(): void
    {
        $verdict = Verdict::noTools();
        $this->writer()->catchUpEnded(CatchUpEnded::withVerdict($this->due('1'), 'run-1', $verdict));

        self::assertSame(['Failed, waiting for its retry', $verdict->blockedReason()], $this->cells(4, 6));
    }

    public function testABlockedReviewWithoutARecordedReasonSaysSoAndBlamesNobody(): void
    {
        $due = $this->due('1');
        $this->writer()->catchUpEnded(new CatchUpEnded($due->round, $due->reviewer, 'run-1', Decision::Blocked));

        self::assertSame(['Failed, waiting for its retry', 'No reason was recorded.'], $this->cells(4, 6));
    }

    public function testARunWhoseRowCannotBeReadClosesItsCatchUp(): void
    {
        $due = $this->due('1');
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::CatchUpEnded, json_encode(['round' => $due->round, 'reviewer' => $due->reviewer], JSON_THROW_ON_ERROR)))->succeeded());

        self::assertSame(['Closed, its result cannot be read', '1'], $this->cells(4, 5));
    }

    // One kernel for the whole test, because a reboot would answer the next load from a ledger of its own.
    protected function setUp(): void
    {
        parent::setUp();
        $this->browser->disableReboot();
    }

    // Landed at nine or some hours off it, because only the order of the landings matters.
    private function due(string $number, string $role = 'role-1', int $hoursLater = 0): CatchUpDue
    {
        return $this->written($this->landed($number, $role, $hoursLater));
    }

    private function landed(string $number, string $role, int $hoursLater): CatchUpDue
    {
        $landedAt = new DateTimeImmutable('2026-10-28T09:00:00+00:00')->modify($hoursLater.' hours');

        return new CatchUpDue('round-'.$number, $role.'-id', $role, Tier::Standard, 'alpha', self::PULL.$number, str_repeat('1', 40), str_repeat('2', 40), str_repeat('3', 40), $landedAt, self::SENSITIVE === $number);
    }

    private function written(CatchUpDue $due): CatchUpDue
    {
        $this->writer()->catchUpDue($due);

        return $due;
    }

    /**
     * @param list<string> $followUps
     */
    private function ended(CatchUpDue $due, Decision $decision, array $followUps = []): CatchUpEnded
    {
        $notes = array_map(static fn (string $text): FollowUpNote => new FollowUpNote($text), $followUps);
        $ended = new CatchUpEnded($due->round, $due->reviewer, 'run-1', $decision, followUps: $notes);
        $this->writer()->catchUpEnded($ended);

        return $ended;
    }

    private function withoutVerdict(CatchUpDue $due, string $run, string $reason): void
    {
        $this->writer()->catchUpEnded(CatchUpEnded::withoutVerdict($due, $run, $reason));
    }

    private function page(): Crawler
    {
        $page = $this->browser->request('GET', '/reviews');
        self::assertResponseIsSuccessful();

        return $page;
    }

    // Short of the other columns, because the order and the state are what a test compares across rows.
    /**
     * @return list<string>
     */
    private function rows(): array
    {
        return $this->page()->filter('#catch-ups tbody tr')->each(static function (Crawler $row): string {
            $cells = $row->filter('td');
            $change = explode(' ', $cells->eq(1)->text())[0];

            return sprintf('%s %s %s', substr($change, strlen(self::PULL)), $cells->eq(2)->text(), $cells->eq(4)->text());
        });
    }

    // By column, because a test compares only what a step changes: 4 is the state, 5 the tries, 6 the notes.
    /**
     * @return list<string>
     */
    private function cells(int ...$columns): array
    {
        $cells = $this->page()->filter('#catch-ups tbody tr')->first()->filter('td');

        return array_values(array_map(static fn (int $column): string => $cells->eq($column)->text(), $columns));
    }

    private function writer(): RoundLedger
    {
        return self::getContainer()->get(RoundLedger::class);
    }
}
