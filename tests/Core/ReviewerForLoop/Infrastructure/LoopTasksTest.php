<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\ReviewerForLoop\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\ReviewerForLoop\Domain\LoopHeads;
use Intakt\Core\ReviewerForLoop\Domain\LoopPullRequest;
use Intakt\Core\ReviewerForLoop\Domain\LoopTaskOutcomes;
use Intakt\Core\ReviewerForLoop\Domain\LoopTaskReport;
use Intakt\Core\ReviewerForLoop\Domain\RecordedCount;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Core\ReviewerForLoop\Infrastructure\HandOverCause;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerCallTokens;
use Intakt\Core\ReviewerForLoop\Infrastructure\LoopHeadHistory;
use Intakt\Core\ReviewerForLoop\Infrastructure\LoopRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\LoopTasks;
use Intakt\Core\ReviewerForLoop\Infrastructure\RecordedMoment;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\IssueNumbers;
use Intakt\Plugin\Forge\Contract\PastPullRequest;
use Intakt\Plugin\Forge\Contract\PastPullRequests;
use Intakt\Plugin\Forge\Contract\PullRequestHistory;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(LoopTasks::class)]
#[CoversClass(LoopHeadHistory::class)]
#[CoversClass(LoopRounds::class)]
#[CoversClass(LoopHeads::class)]
#[CoversClass(LoopPullRequest::class)]
#[CoversClass(LoopTaskReport::class)]
#[CoversClass(LoopTaskOutcomes::class)]
#[CoversClass(RecordedCount::class)]
#[CoversClass(LedgerCallTokens::class)]
#[CoversClass(HandOverCause::class)]
final class LoopTasksTest extends TestCase
{
    private const string LAST_WEEK = '2026-12-10T10:00:00Z';
    private const string THIS_WEEK = '2026-12-15T10:00:00Z';
    private const string LATER = '2026-12-16T10:00:00Z';

    /** @var list<RecordedEvent> */
    private array $rows = [];
    /** @var list<PastPullRequest> */
    private array $pulls = [];
    private string $now = self::THIS_WEEK;

    public function testASentBackHeadFollowedByANewerHeadIsOneSendBackAndOneMoreBuildAndCycle(): void
    {
        $this->pull(7, ['merged' => self::LATER]);
        $this->reviewed('a1', 'changes');
        $this->reviewed('b2', 'approve');

        self::assertEquals([new LoopTaskOutcomes(42, RecordedCount::atLeast(2), RecordedCount::exactly(1), [], RecordedCount::exactly(2), RecordedCount::notRecorded())], $this->report()->tasks());
    }

    public function testAHeadThatAFailedCheckAndAReviewBothSentBackCountsOnce(): void
    {
        $this->pull(7);
        $this->reviewed('a1', 'changes');
        $this->row(LedgerEventKind::RedCiSentBack, ['head' => 'a1']);
        $this->row(LedgerEventKind::HeadPending, ['head' => 'b2']);

        self::assertEquals(RecordedCount::exactly(1), $this->report()->sendBacks());
    }

    public function testASentBackHeadWithoutANewerHeadIsNoSendBack(): void
    {
        $this->pull(7);
        $this->reviewed('a1', 'changes');

        self::assertEquals(RecordedCount::exactly(0), $this->report()->sendBacks());
    }

    public function testANewerHeadAfterAnApprovalIsNoSendBack(): void
    {
        $this->pull(7);
        $this->reviewed('a1', 'approve');
        $this->reviewed('b2', 'approve');

        self::assertEquals(RecordedCount::exactly(0), $this->report()->sendBacks());
    }

    public function testAnApprovalWithAnOpenP1SendsTheHeadBackAsThePublishedVerdictDoes(): void
    {
        $this->pull(7);
        $this->reviewed('a1', 'approve', ['act' => ['f1'], 'findings' => [['id' => 'f1', 'severity' => 'P1', 'text' => 'A guard is missing.']]]);
        $this->reviewed('b2', 'approve');

        self::assertEquals(RecordedCount::exactly(1), $this->report()->sendBacks());
    }

    public function testAReviewIntaktKeptToItselfLeavesTheSendBacksNotRecordedAndTheCyclesAMinimum(): void
    {
        $this->pull(7, ['merged' => self::LATER]);
        $this->reviewed('a1', 'changes', ['mode' => 'live']);
        $this->reviewed('b2', 'approve', ['mode' => 'live']);

        self::assertEquals([new LoopTaskOutcomes(42, RecordedCount::atLeast(1), RecordedCount::notRecorded(), [], RecordedCount::atLeast(1), RecordedCount::notRecorded())], $this->report()->tasks());
    }

    public function testOnlyAFailedCheckOnAPullRequestWithoutACountedReviewIsAMinimum(): void
    {
        $this->pull(7);
        $this->row(LedgerEventKind::RedCiSentBack, ['head' => 'a1']);
        $this->row(LedgerEventKind::RoundQueued, ['head' => 'b2', 'round' => 'r']);

        self::assertEquals(RecordedCount::atLeast(1), $this->report()->sendBacks());
    }

    public function testReworksOfAnEarlierWeekCountTowardTheCyclesOnly(): void
    {
        $this->pull(7, ['opened' => self::LAST_WEEK, 'merged' => self::LATER]);
        $this->now = self::LAST_WEEK;
        $this->reviewed('a1', 'changes');
        $this->reviewed('b2', 'approve');

        self::assertEquals([new LoopTaskOutcomes(42, RecordedCount::notRecorded(), RecordedCount::exactly(0), [], RecordedCount::exactly(2), RecordedCount::notRecorded())], $this->report()->tasks());
    }

    public function testATaskMergedFirstInAnEarlierWeekHasNoCyclesInThisWeek(): void
    {
        $this->pull(6, ['opened' => self::LAST_WEEK, 'merged' => self::LAST_WEEK]);
        $this->pull(7, ['merged' => self::LATER]);

        self::assertNull($this->report()->tasks()[0]->cycles);
    }

    public function testAnIncompleteListingLeavesTheFirstMergeFiguresNotRecordedAndTheSendBacksAMinimum(): void
    {
        $this->pull(7, ['merged' => self::LATER]);
        $this->reviewed('a1', 'changes');
        $this->reviewed('b2', 'approve');
        $this->call('review', 'round-a1', 300);

        $report = $this->reportOver(new PastPullRequests($this->pulls, false));

        self::assertEquals([new LoopTaskOutcomes(42, RecordedCount::atLeast(2), RecordedCount::atLeast(1), [], RecordedCount::notRecorded(), RecordedCount::notRecorded())], $report->tasks());
        self::assertNull($report->mergedTasks());
        self::assertEquals(RecordedCount::notRecorded(), $report->cycles());
        self::assertEquals(RecordedCount::notRecorded(), $report->tokensPerTask());
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[TestWith([LedgerEventKind::ReviewCyclesHandedOver, ['cause' => 'review_cycles'], 'review_cycles'])]
    #[TestWith([LedgerEventKind::CiStartHandedOver, ['cause' => 'closed-unmerged'], 'closed-unmerged'])]
    #[TestWith([LedgerEventKind::HeadSplitRequested, [], 'split_tier'])]
    #[TestWith([LedgerEventKind::RecurringP1HandedOver, ['project' => null, 'change' => null, 'round' => 'round-a1'], 'recurring_p1'])]
    public function testAHandOverOfALoopPullRequestCountsUnderItsCause(LedgerEventKind $kind, array $fields, string $cause): void
    {
        $this->pull(7);
        $this->reviewed('a1', 'changes');
        $this->row($kind, ['head' => 'a1', ...$fields]);

        self::assertSame([$cause => 1], $this->report()->handOversByCause());
        self::assertSame([$cause => 1], $this->report()->tasks()[0]->handOversByCause);
    }

    public function testARecurringP1OfAReviewIntaktKeptToItselfIsNoHandOverOfTheLoop(): void
    {
        $this->pull(7);
        $this->reviewed('a1', 'changes', ['mode' => 'live']);
        $this->row(LedgerEventKind::RecurringP1HandedOver, ['project' => null, 'change' => null, 'round' => 'round-a1']);

        self::assertSame([], $this->report()->handOversByCause());
    }

    public function testTheSameCauseCountsOncePerHeadAndAgainForANewerHead(): void
    {
        $this->pull(7);
        $this->handedOver(['head' => 'a1']);
        $this->handedOver(['head' => 'a1']);

        self::assertSame(['review_cycles' => 1], $this->report()->handOversByCause());

        $this->handedOver(['head' => 'b2']);

        self::assertSame(['review_cycles' => 2], $this->report()->handOversByCause());
    }

    #[TestWith(['2026-12-13T23:59:59Z', []])]
    #[TestWith(['2026-12-14T00:00:00Z', ['review_cycles' => 1]])]
    #[TestWith(['2026-12-20T23:59:59Z', ['review_cycles' => 1]])]
    #[TestWith(['2026-12-21T00:00:00Z', []])]
    /**
     * @param array<string, int> $handOvers
     */
    public function testAHandOverCountsOnlyInTheWeekItWasFirstRecordedIn(string $at, array $handOvers): void
    {
        $this->pull(7, ['opened' => self::LAST_WEEK]);
        $this->now = $at;
        $this->handedOver(['head' => 'a1']);
        $this->now = '2026-12-22T10:00:00Z';
        $this->handedOver(['head' => 'a1']);

        self::assertSame($handOvers, $this->report()->handOversByCause());
    }

    public function testAHandOverAddsNoSendBackBuildOrCycle(): void
    {
        $this->pull(7, ['merged' => self::LATER]);
        $this->reviewed('a1', 'changes');
        $this->handedOver(['head' => 'b2']);

        self::assertEquals([new LoopTaskOutcomes(42, RecordedCount::atLeast(1), RecordedCount::exactly(0), ['review_cycles' => 1], RecordedCount::exactly(1), RecordedCount::notRecorded())], $this->report()->tasks());
    }

    public function testATaskOnlyHandedOverInTheWeekIsListed(): void
    {
        $this->pull(7, ['opened' => self::LAST_WEEK]);
        $this->handedOver(['head' => 'a1']);

        self::assertEquals([new LoopTaskOutcomes(42, RecordedCount::notRecorded(), RecordedCount::notRecorded(), ['review_cycles' => 1])], $this->report()->tasks());
    }

    #[TestWith(['usage limit reached, resets at 18:00'])]
    #[TestWith([null])]
    public function testACauseThatIsNoPlainNameCountsAsUnreadable(?string $cause): void
    {
        $this->pull(7);
        $this->handedOver(['head' => 'a1', 'cause' => $cause]);

        self::assertSame(['unreadable' => 1], $this->report()->handOversByCause());
    }

    public function testAHandOverOfAnotherProjectOrWithoutAHeadDoesNotCount(): void
    {
        $this->pull(7);
        $this->handedOver(['head' => 'a1', 'project' => 'beta']);
        $this->handedOver([]);

        self::assertSame([], $this->report()->handOversByCause());
    }

    public function testAHandOverOfAPullRequestThatClosesTwoIssuesCountsOnceInTheTotals(): void
    {
        $this->pull(7, [], new IssueNumbers(42, 43));
        $this->handedOver(['head' => 'a1']);

        self::assertSame([['review_cycles' => 1], ['review_cycles' => 1]], array_column($this->report()->tasks(), 'handOversByCause'));
        self::assertSame(['review_cycles' => 1], $this->report()->handOversByCause());
    }

    public function testTheTokensOfAMergedTaskAreAtLeastThoseOfTheReviewsThatCountedForTheLoop(): void
    {
        $this->pull(7, ['merged' => self::LATER]);
        $this->reviewed('a1', 'changes');
        $this->reviewed('b2', 'approve', ['mode' => 'live']);
        $this->call('counted', 'round-a1', 300);
        $this->call('own', 'round-b2', 5000);

        self::assertEquals(RecordedCount::atLeast(300), $this->report()->tasks()[0]->tokens);
        self::assertEquals(RecordedCount::atLeast(300), $this->report()->tokensPerTask());
    }

    public function testATaskNotMergedInTheWeekHasNoTokens(): void
    {
        $this->pull(7);
        $this->reviewed('a1', 'changes');
        $this->call('review', 'round-a1', 300);

        self::assertNull($this->report()->tasks()[0]->tokens);
        self::assertNull($this->report()->tokensPerTask());
    }

    public function testReviewsOfAnEarlierUnmergedPullRequestCountTowardTheTokensOfItsTask(): void
    {
        $this->pull(7, ['opened' => self::LAST_WEEK]);
        $this->pull(8, ['merged' => self::LATER]);
        $this->now = self::LAST_WEEK;
        $this->reviewed('a1', 'changes');
        $this->call('review', 'round-a1', 300);

        self::assertEquals(RecordedCount::atLeast(300), $this->report()->tokensPerTask());
    }

    public function testAReviewCallAfterTheWeekAddsNoTokens(): void
    {
        $this->pull(7, ['merged' => self::LATER]);
        $this->reviewed('a1', 'changes');
        $this->now = '2026-12-21T00:00:00Z';
        $this->call('late', 'round-a1', 300);

        self::assertEquals(RecordedCount::notRecorded(), $this->report()->tokensPerTask());
    }

    public function testAReviewThatCountedOnlyAfterTheWeekAddsNoTokens(): void
    {
        $this->pull(7, ['merged' => self::LATER]);
        $this->call('early', 'round-a1', 300);
        $this->now = '2026-12-21T00:00:00Z';
        $this->reviewed('a1', 'approve');

        self::assertEquals(RecordedCount::notRecorded(), $this->report()->tokensPerTask());
    }

    public function testAPullRequestThatClosesTwoMergedIssuesIsPaidForOnceInTheAverage(): void
    {
        $this->pull(7, ['merged' => self::LATER], new IssueNumbers(42, 43));
        $this->reviewed('a1', 'approve');
        $this->call('review', 'round-a1', 301);

        self::assertEquals([RecordedCount::atLeast(301), RecordedCount::atLeast(301)], array_column($this->report()->tasks(), 'tokens'));
        self::assertEquals(RecordedCount::atLeast(150), $this->report()->tokensPerTask());
    }

    public function testAnOlderOpenPullRequestWithoutAReviewLeavesTheTotalsNotRecorded(): void
    {
        $this->pull(7, ['opened' => self::LAST_WEEK]);

        self::assertSame([], $this->report()->tasks());
        self::assertEquals(RecordedCount::notRecorded(), $this->report()->builds());
        self::assertEquals(RecordedCount::notRecorded(), $this->report()->sendBacks());
    }

    public function testAnOlderPullRequestLeftOffTheListMakesTheSendBackTotalAMinimum(): void
    {
        $this->pull(7);
        $this->pull(6, ['opened' => self::LAST_WEEK], new IssueNumbers(41));
        $this->reviewed('a1', 'changes');
        $this->reviewed('b2', 'approve');

        self::assertEquals(RecordedCount::atLeast(1), $this->report()->sendBacks());
        self::assertEquals(RecordedCount::atLeast(2), $this->report()->builds());
    }

    public function testAWeekWithoutAPullRequestHasNoRecordedBuildsAndNoSendBack(): void
    {
        self::assertEquals(RecordedCount::notRecorded(), $this->report()->builds());
        self::assertEquals(RecordedCount::exactly(0), $this->report()->sendBacks());
    }

    public function testAPullRequestThatClosesTwoIssuesCountsOnceInTheTotals(): void
    {
        $this->pull(7, [], new IssueNumbers(42, 43));
        $this->reviewed('a1', 'changes');
        $this->reviewed('b2', 'approve');

        self::assertCount(2, $this->report()->tasks());
        self::assertEquals(RecordedCount::atLeast(2), $this->report()->builds());
        self::assertEquals(RecordedCount::exactly(1), $this->report()->sendBacks());
    }

    public function testALaterRowOfAnEarlierHeadAnswersNoSendBack(): void
    {
        $this->pull(7);
        $this->row(LedgerEventKind::HeadPending, ['head' => 'a1']);
        $this->reviewed('b2', 'changes');
        $this->row(LedgerEventKind::HeadPending, ['head' => 'a1']);

        self::assertEquals(RecordedCount::exactly(0), $this->report()->sendBacks());

        $this->row(LedgerEventKind::HeadPending, ['head' => 'c3']);

        self::assertEquals(RecordedCount::exactly(1), $this->report()->sendBacks());
    }

    public function testAReviewRecordedAfterTheWeekLeavesTheSendBacksNotRecorded(): void
    {
        $this->pull(7);
        $this->now = '2026-12-22T10:00:00Z';
        $this->reviewed('a1', 'approve');

        self::assertEquals(RecordedCount::notRecorded(), $this->report()->sendBacks());
    }

    #[TestWith([self::LATER, true])]
    #[TestWith(['2026-12-16T10:00:01Z', false])]
    public function testOnlyAReviewRecordedByTheMergeMakesTheCyclesExact(string $reviewed, bool $exact): void
    {
        $this->pull(7, ['merged' => self::LATER]);
        $this->now = $reviewed;
        $this->reviewed('a1', 'approve');

        self::assertEquals($exact ? RecordedCount::exactly(1) : RecordedCount::atLeast(1), $this->report()->cycles());
    }

    public function testARoundWithoutARecordedQuorumLeavesTheSendBacksNotRecorded(): void
    {
        $this->pull(7);
        $this->reviewed('a1', 'changes', ['quorum' => null]);
        $this->reviewed('b2', 'approve', ['quorum' => null]);

        self::assertEquals(RecordedCount::notRecorded(), $this->report()->sendBacks());
    }

    #[TestWith(['someone'])]
    #[TestWith([null])]
    public function testAPullRequestOfAnotherAuthorIsNotALoopTask(?string $author): void
    {
        $this->pulls[] = new PastPullRequest(new ChangeId($this->address(7)), $author, new IssueNumbers(42), $this->moment(self::THIS_WEEK));

        self::assertSame([], $this->report()->tasks());
    }

    public function testAPullRequestHandedToIntaktIsNotALoopTask(): void
    {
        $this->pull(7);
        $this->row(LedgerEventKind::ChangeHandedToIntakt, ['head' => 'a1']);

        self::assertSame([], $this->report()->tasks());
    }

    public function testALoopPullRequestThatClosesNoIssueIsLeftOutAndCounted(): void
    {
        $this->pull(7, [], new IssueNumbers());
        $this->pull(6, ['opened' => self::LAST_WEEK], new IssueNumbers());

        self::assertSame([], $this->report()->tasks());
        self::assertSame(1, $this->report()->pullRequestsWithoutTask());
    }

    public function testRowsOfAnotherProjectWithTheSameAddressDoNotCount(): void
    {
        $this->pull(7);
        $this->reviewed('a1', 'changes', ['project' => 'beta']);
        $this->reviewed('b2', 'approve', ['project' => 'beta']);

        self::assertEquals(RecordedCount::notRecorded(), $this->report()->sendBacks());
    }

    /**
     * @param array{opened?: string, merged?: string} $moments
     */
    private function pull(int $number, array $moments = [], IssueNumbers $closes = new IssueNumbers(42)): void
    {
        $merged = isset($moments['merged']) ? $this->moment($moments['merged']) : null;
        $this->pulls[] = new PastPullRequest(new ChangeId($this->address($number)), 'Loop[bot]', $closes, $this->moment($moments['opened'] ?? self::THIS_WEEK), $merged, $merged);
    }

    private function address(int $number): string
    {
        return 'https://github.com/Acme/Alpha/pull/'.$number;
    }

    private function moment(string $text): DateTimeImmutable
    {
        $moment = RecordedMoment::parse($text);
        self::assertNotNull($moment);

        return $moment;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function reviewed(string $head, string $decision, array $fields = []): void
    {
        $round = ['round' => 'round-'.$head, 'mode' => 'reviewer-for-loop', ...$fields];
        $this->row(LedgerEventKind::ReviewStarted, ['reviewers' => 1, 'number' => 1, 'task' => '', 'quorum' => 'all', ...$round]);
        $this->row(LedgerEventKind::RoundQueued, ['head' => $head, ...$round]);
        $this->row(LedgerEventKind::VerdictReceived, ['reviewer' => 'r1', 'role' => 'correctness', 'tier' => 'standard', 'decision' => $decision, ...$round, 'findings' => 0]);
        $this->row(LedgerEventKind::JudgeDone, ['act' => [], 'follow_ups' => [], 'findings' => [], ...$round]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function handedOver(array $fields): void
    {
        $this->row(LedgerEventKind::ReviewCyclesHandedOver, ['cause' => 'review_cycles', 'cycles' => 5, 'limit' => 5, ...$fields]);
    }

    private function call(string $call, string $round, int $tokens): void
    {
        $this->row(LedgerEventKind::UsageRecorded, ['call' => $call, 'phase' => 'started', 'round' => $round]);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => $call, 'phase' => 'settled', 'usages' => [['prompt' => $tokens - 1, 'completion' => 1]]]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function row(LedgerEventKind $kind, array $fields): void
    {
        $this->rows[] = new RecordedEvent(Uuid::v4(), new LedgerEvent($kind, json_encode(['project' => 'alpha', 'change' => strtolower($this->address(7)), ...$fields], JSON_THROW_ON_ERROR)), $this->moment($this->now));
    }

    private function report(): LoopTaskReport
    {
        return $this->reportOver(new PastPullRequests($this->pulls, true));
    }

    private function reportOver(PastPullRequests $listed): LoopTaskReport
    {
        $forge = self::createStub(PullRequestHistory::class);
        $forge->method('of')->willReturn($listed);
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKinds')->willReturnCallback(fn (LedgerEventKind ...$kinds): RecordedEvents => $this->rowsOf(...$kinds));
        $ledger->method('readOfKindsMentioning')->willReturnCallback(fn (mixed $texts, LedgerEventKind ...$kinds): RecordedEvents => $this->rowsOf(...$kinds));

        $payloads = new LedgerPayloads(StoredSerializerFactory::create());

        return new LoopTasks($forge, new HandedOverChanges($ledger), $ledger, $payloads, new LoopRounds(new ChangeDecision()), new LedgerCallTokens($ledger, $payloads))->of('alpha', 'loop[bot]', Week::endingAt(new DateTimeImmutable('2026-12-21T00:00:00Z')));
    }

    private function rowsOf(LedgerEventKind ...$kinds): RecordedEvents
    {
        return new RecordedEvents(array_values(array_filter($this->rows, static fn (RecordedEvent $row): bool => in_array($row->event->kind, $kinds, true))));
    }
}
