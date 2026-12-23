<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\TaskHandedOverOnRecurringP1;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Infrastructure\StoredChangeRequests;
use Intakt\Core\Review\Infrastructure\StoredHoldingFindings;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Core\Watcher\Infrastructure\StalledRounds;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(StoredHoldingFindings::class)]
#[UsesClass(StoredChangeRequests::class)]
#[UsesClass(WatchedHeads::class)]
final class StoredHoldingFindingsTest extends KernelTestCase
{
    private const string FIX = 'https://github.com/acme/widget/pull/4871';

    private RoundFixture $fixture;

    private StalledRounds $stalls;

    public function testTheMostSevereFindingOfAPublishedRequestForChangesHoldsItsHead(): void
    {
        $this->published(new Verdict(Decision::Changes, [$this->finding('A', Severity::P2, 'Fix the guard.'), $this->finding('B', Severity::P1, 'Close the hole.')], [], []), HeadStatus::Failure);

        self::assertSame('Close the hole.', $this->holding());
        self::assertNull($this->holding(SampleIdentity::NEW_HEAD), 'A finding of another head holds nothing.');
    }

    public function testAnApprovedHeadIsHeldByNoFinding(): void
    {
        $this->published(new Verdict(Decision::Approve, [], [], []), HeadStatus::Success);

        self::assertNull($this->holding());
    }

    public function testAJudgedRoundWhoseVerdictIsNotPublishedYetHoldsNothing(): void
    {
        $this->judged($this->oneFinding(), SampleIdentity::HEAD);

        self::assertNull($this->holding());
    }

    public function testANewRoundHidesTheOpenFindingOnlyUntilItsWaitCeiling(): void
    {
        $this->published($this->oneFinding(), HeadStatus::Failure);
        $running = $this->fixture->startAtHead(self::FIX, SampleIdentity::HEAD);
        self::assertNull($this->holding());

        $this->stalls->stall($running);

        self::assertSame('Fix the guard.', $this->holding());
    }

    public function testAJudgedRoundThatNeverPublishedLeavesTheOwnerFindingThePullRequestShows(): void
    {
        $evidence = new Finding('A', Severity::P2, 'PR.md', 1, null, 'E2 is not proved.', FixableBy::Developer, false, Finding::NEEDS_THE_OWNER.' E2', null);
        $this->published(new Verdict(Decision::Changes, [$evidence], [], []), HeadStatus::Success, OwnerFindings::Open);
        $unpublished = $this->judged(new Verdict(Decision::Changes, [$this->finding('B', Severity::P1, 'Close the hole.')], [], []), SampleIdentity::HEAD);
        self::assertNull($this->holding(), 'Its publication is still due.');

        $this->stalls->stall($unpublished);

        self::assertSame('E2 is not proved.', $this->holding());
    }

    public function testAnEscalationHidesTheFindingUntilTheStrongTierIsDone(): void
    {
        $round = $this->published(new Verdict(Decision::Changes, [$this->finding('A', Severity::P1, 'Close the hole.')], [], []), HeadStatus::Failure);
        $this->escalation(LedgerEventKind::RecurringP1Found, ['round' => $round, 'finding' => 'F1', 'key' => 'k', 'first_round' => $round]);
        self::assertNull($this->holding());

        $this->escalation(LedgerEventKind::EscalationFailed, ['round' => $round, 'finding' => 'F1', 'key' => 'k', 'reason' => 'The strong tier gave no verdict.']);

        self::assertSame('Close the hole.', $this->holding());
    }

    public function testAnEscalationHandedOverKeepsTheFindingVisible(): void
    {
        $round = $this->published(new Verdict(Decision::Changes, [$this->finding('A', Severity::P1, 'Close the hole.')], [], []), HeadStatus::Failure);
        $this->escalation(LedgerEventKind::RecurringP1Found, ['round' => $round, 'finding' => 'F1', 'key' => 'k', 'first_round' => $round]);
        $this->escalation(LedgerEventKind::RecurringP1HandedOver, ['round' => $round, 'finding' => 'F1', 'key' => 'k', 'earlier_rounds' => []]);
        try {
            $outcome = $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::FIX);
            self::fail('The task was not handed over: '.($outcome->value ?? 'no outcome'));
        } catch (TaskHandedOverOnRecurringP1) {
            self::assertSame('Close the hole.', $this->holding());
        }
    }

    public function testRedCiAfterTheReviewComesBeforeItsFindings(): void
    {
        $this->published($this->oneFinding(), HeadStatus::Failure);

        $this->line(LedgerEventKind::HeadRed, []);

        self::assertNull($this->holding());
    }

    public function testAnOwnerFindingBesideAnApprovalHoldsTheHeadUntilTheOwnerApprovesIt(): void
    {
        $evidence = new Finding('A', Severity::P2, 'PR.md', 1, null, 'E2 is not proved.', FixableBy::Developer, false, Finding::NEEDS_THE_OWNER.' E2', null);
        $round = $this->published(new Verdict(Decision::Changes, [$evidence], [], []), HeadStatus::Success, OwnerFindings::Open);
        self::assertSame('E2 is not proved.', $this->holding());

        $this->line(LedgerEventKind::OwnerApprovedHead, ['round' => $round]);

        self::assertNull($this->holding());
    }

    public function testOnlyAPublishedApprovalOfTheSameHeadGivesItAnApproval(): void
    {
        self::assertTrue($this->lacksApproval(), 'No review ran.');

        $this->published(new Verdict(Decision::Approve, [], [], []), HeadStatus::Success);

        self::assertFalse($this->lacksApproval());
        self::assertTrue($this->lacksApproval(SampleIdentity::NEW_HEAD), 'An approval of an older head leaves the new one without.');
    }

    public function testARequestForChangesIsNoApproval(): void
    {
        $this->published($this->oneFinding(), HeadStatus::Failure);

        self::assertTrue($this->lacksApproval());
    }

    public function testAProtectedHeadLacksItsApprovalUntilTheOwnersIsRecorded(): void
    {
        $round = $this->published(new Verdict(Decision::Approve, [], [], []), HeadStatus::Pending);
        self::assertTrue($this->lacksApproval(), 'A pending status without a recorded ask proves no approval.');
        $this->line(LedgerEventKind::OwnerAsked, ['round' => $round]);
        self::assertTrue($this->lacksApproval());

        $this->line(LedgerEventKind::OwnerApprovedHead, ['round' => $round]);

        self::assertFalse($this->lacksApproval());
    }

    public function testARunningReviewLeavesTheApprovalOpenOnlyUntilItsWaitCeiling(): void
    {
        $running = $this->fixture->startAtHead(self::FIX, SampleIdentity::HEAD);
        self::assertSame([true, false], [$this->findings()->isUnderReview('alpha', self::FIX), $this->lacksApproval()]);

        $this->stalls->stall($running);

        self::assertSame([false, true], [$this->findings()->isUnderReview('alpha', self::FIX), $this->lacksApproval()]);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->stalls = new StalledRounds();
    }

    private function finding(string $id, Severity $severity, string $text): Finding
    {
        return new Finding($id, $severity, 'src/'.$id.'.php', 3, null, $text, FixableBy::Developer, false, null, null);
    }

    private function oneFinding(): Verdict
    {
        return new Verdict(Decision::Changes, [$this->finding('A', Severity::P2, 'Fix the guard.')], [], []);
    }

    private function judged(Verdict $verdict, string $head): string
    {
        $vendor = new VerdictPerRole([], null, $verdict);
        $round = $this->fixture->startAtHead(self::FIX, $head);
        foreach ($this->fixture->bus->messages as $message) {
            $this->fixture->deliver($message, $vendor);
        }
        foreach ($this->fixture->judgings() as $judging) {
            $this->fixture->judge($vendor)($judging);
        }

        return $round;
    }

    private function published(Verdict $verdict, HeadStatus $status, OwnerFindings $ownerFindings = OwnerFindings::None): string
    {
        $round = $this->judged($verdict, SampleIdentity::HEAD);
        $this->fixture->transactions()->recordPublication($this->fixture->round($round), $status, $ownerFindings);

        return $round;
    }

    /**
     * @param array<string, string> $fields
     */
    private function line(LedgerEventKind $kind, array $fields): void
    {
        $payload = json_encode(['project' => 'alpha', 'change' => self::FIX, 'head' => SampleIdentity::HEAD, ...$fields], JSON_THROW_ON_ERROR);
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent($kind, $payload))->succeeded());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function escalation(LedgerEventKind $kind, array $payload): void
    {
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function holding(string $head = SampleIdentity::HEAD): ?string
    {
        return $this->findings()->mostSevereAt('alpha', self::FIX, new CommitId($head))?->text;
    }

    private function lacksApproval(string $head = SampleIdentity::HEAD): bool
    {
        return $this->findings()->lacksApprovalAt('alpha', self::FIX, new CommitId($head));
    }

    private function findings(): StoredHoldingFindings
    {
        $ledger = new RoundLedgerReading($this->fixture->ledger(), $this->fixture->ledgerPayloads(), new ConfiguredPrices([]));
        $verdicts = new VerdictForTheLoop(new StoredVerdicts(self::getContainer()->get('serializer.stored')), $this->fixture->findingStore(), $ledger, new ChangeDecision());
        $requests = new StoredChangeRequests($this->fixture->transactions(), $verdicts, $this->fixture->ledger(), $this->fixture->ledgerPayloads(), $this->fixture->findingStore(), $ledger);

        return new StoredHoldingFindings($this->fixture->transactions(), $this->stalls, $this->fixture->escalationsOfChange(), $requests, new WatchedHeads($this->fixture->ledger()), $this->fixture->findingStore(), $ledger);
    }
}
