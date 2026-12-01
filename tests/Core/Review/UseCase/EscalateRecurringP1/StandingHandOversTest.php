<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\EscalateRecurringP1;

use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\EscalationStillPending;
use Intakt\Core\Review\Contract\RecurringP1HandedOver;
use Intakt\Core\Review\Contract\TaskHandedOverOnRecurringP1;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationsOfChange;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\StandingHandOvers;
use Intakt\Core\Review\UseCase\JudgeRound\RecordRecurringP1s;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use stdClass;

// The judge_done rows are written directly, so each test names which head is judged and which key it flags, and a round that is only opened stays unjudged.
#[Group('persistence')]
#[CoversClass(StandingHandOvers::class)]
#[CoversClass(EscalationsOfChange::class)]
#[UsesClass(RecordRecurringP1s::class)]
#[UsesClass(EscalationStillPending::class)]
#[UsesClass(RecurringP1HandedOver::class)]
#[UsesClass(TaskHandedOverOnRecurringP1::class)]
final class StandingHandOversTest extends KernelTestCase
{
    private const string CHANGE = 'handed-over-change';
    private const string KEY = 'k';
    private const string PULL_REQUEST = 'https://github.com/example/example/pull/1';
    private const string OLD_SPELLING = 'https://github.com/Example/Example/pull/1';

    private RoundFixture $fixture;

    public function testTheRefusalHoldsOnTheHandedOverHeadItself(): void
    {
        $this->handedOverOnTheThirdHead();

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    public function testARoundOpenedOnAFourthHeadThatIsNotJudgedYetKeepsTheRefusal(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->fixture->startAtHead(self::CHANGE, str_repeat('d', 40));

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    public function testSeveralRoundsOpenedOnNewerHeadsWithoutAJudgingKeepTheRefusal(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->fixture->startAtHead(self::CHANGE, str_repeat('d', 40));
        $this->fixture->startAtHead(self::CHANGE, str_repeat('e', 40));

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    public function testAJudgedRoundOnAFourthHeadThatFlagsAnotherKeyReleasesTheHandOver(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedAt('d', 'another-key');

        self::assertNull($this->outcome());
    }

    public function testAJudgedRoundOnAFourthHeadThatFlagsNothingReleasesTheHandOver(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedAt('d', null);

        self::assertNull($this->outcome());
    }

    public function testAJudgedRoundThatFlagsNothingButWhoseHeadCannotBeReadKeepsTheRefusal(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedCleanOnAnUnreadableHead(4);

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    public function testAJudgedFifthRoundWhoseHeadCannotBeReadRefusesAgainAfterACleanFourthHeadReleasedTheHandOver(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedAt('d', null);
        self::assertNull($this->outcome());
        $this->judgedCleanOnAnUnreadableHead(5);

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    public function testAJudgedRoundOnAFourthHeadThatFlagsTheKeyAgainKeepsTheRefusalBeforeItsOwnHandOverIsRecorded(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedAt('d', self::KEY);

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    public function testAJudgedRoundBackOnAnEarlierCleanHeadKeepsTheRefusal(): void
    {
        $record = $this->fixture->recordRecurringP1s($this->fixture->ledger());
        $this->judgedAt('e', null);

        foreach (['a', 'b', 'c'] as $head) {
            $record->of($this->fixture->round($this->judgedAt($head, self::KEY)));
        }

        self::assertContains(LedgerEventKind::RecurringP1HandedOver, $this->fixture->ledgerKinds());
        $this->judgedAt('e', null);

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    public function testAnUnjudgedRoundOnAFifthHeadDoesNotBringBackAHandOverTheFourthHeadReleased(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedAt('d', null);
        $this->fixture->startAtHead(self::CHANGE, str_repeat('e', 40));

        self::assertNull($this->outcome());
    }

    public function testAChangeWhoseRoundsAreAllUnjudgedHasNoHandOver(): void
    {
        $this->fixture->startAtHead(self::CHANGE, str_repeat('a', 40));

        self::assertNull($this->outcome());
    }

    public function testAHandOverOfAnotherChangeDoesNotRefuseThisOne(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->fixture->startAtHead('another-change', str_repeat('a', 40));

        self::assertNull($this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', 'another-change'));
    }

    public function testAHandOverCommittedAfterTheFirstStandingReadAndAnUnjudgedNewerHeadOpenedThenStillRefuse(): void
    {
        $record = $this->fixture->recordRecurringP1s($this->fixture->ledger());
        $first = $this->fixture->startAtHead(self::CHANGE, str_repeat('a', 40));
        $record->of($this->fixture->round($this->judgedAt('b', self::KEY)));
        $record->of($this->fixture->round($this->judgedAt('c', self::KEY)));
        $ledger = new AfterTheFirstUnlockedRead($this->fixture->ledger(), static fn (): bool => false, function () use ($record, $first): void {
            $this->judgedOn($first, self::KEY);
            $record->of($this->fixture->round($first));
            self::assertContains(LedgerEventKind::RecurringP1HandedOver, $this->fixture->ledgerKinds());
            $this->fixture->startAtHead(self::CHANGE, str_repeat('d', 40));
        });

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->fixture->escalationsOfChange($ledger)->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    public function testANewerHeadOpenedAndHandedOverRightBeforeTheStandingReadStillRefuses(): void
    {
        $record = $this->fixture->recordRecurringP1s($this->fixture->ledger());
        $record->of($this->fixture->round($this->judgedAt('a', self::KEY)));
        $record->of($this->fixture->round($this->judgedAt('b', self::KEY)));
        $this->fixture->startAtHead(self::CHANGE, str_repeat('c', 40));
        $ledger = new BeforeEachReadMentioning($this->fixture->ledger(), function (int $read) use ($record): void {
            if (2 === $read) {
                $record->of($this->fixture->round($this->judgedAt('d', self::KEY)));
                self::assertContains(LedgerEventKind::RecurringP1HandedOver, $this->fixture->ledgerKinds());
            }
        });

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->fixture->escalationsOfChange($ledger)->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    public function testAnOlderHeadHandedOverWhileANewerHeadIsJudgedCleanDuringTheFirstReadDoesNotRefuse(): void
    {
        $record = $this->fixture->recordRecurringP1s($this->fixture->ledger());
        $record->of($this->fixture->round($this->judgedAt('a', self::KEY)));
        $record->of($this->fixture->round($this->judgedAt('b', self::KEY)));
        $third = $this->fixture->startAtHead(self::CHANGE, str_repeat('c', 40));
        $ledger = new BeforeEachReadMentioning($this->fixture->ledger(), function (int $read) use ($record, $third): void {
            if (1 === $read) {
                $this->judgedAt('d', null);
                $record->of($this->fixture->round($this->judgedOn($third, self::KEY)));
                self::assertContains(LedgerEventKind::RecurringP1HandedOver, $this->fixture->ledgerKinds());
                self::assertNull($this->outcome());
            }
        });

        self::assertNull($this->fixture->escalationsOfChange($ledger)->outcomeAtLatestHead('alpha', self::CHANGE));
    }

    public function testANewerHeadJudgedIntoAPendingEscalationBetweenTheEventReadAndTheStandingReadStillWaits(): void
    {
        $record = $this->fixture->recordRecurringP1s($this->fixture->ledger());
        $record->of($this->fixture->round($this->judgedAt('a', self::KEY)));
        $record->of($this->fixture->round($this->judgedWith($this->fixture->startAtHead(self::CHANGE, str_repeat('b', 40)), ['F1' => self::KEY, 'F2' => 'second'])));
        $record->of($this->fixture->round($this->judgedAt('c', self::KEY)));
        self::assertContains(LedgerEventKind::RecurringP1HandedOver, $this->fixture->ledgerKinds());
        $fourth = $this->fixture->startAtHead(self::CHANGE, str_repeat('d', 40));
        $ledger = new BeforeEachReadMentioning($this->fixture->ledger(), function (int $read) use ($record, $fourth): void {
            if (2 === $read) {
                $record->of($this->fixture->round($this->judgedWith($fourth, ['F1' => 'second'])));
            }
        });

        $this->expectException(EscalationStillPending::class);

        $this->fixture->escalationsOfChange($ledger)->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    public function testAP1FlaggedOnTwoHeadsUnderAnOldSpellingAndOnAThirdUnderTheCanonicalOneIsFoundAndHandedOver(): void
    {
        $record = $this->fixture->recordRecurringP1s($this->fixture->ledger());
        [$first, $second] = [$this->judgedOnPullRequest('a'), $this->judgedOnPullRequest('b')];
        array_map(fn (string $round) => $record->of($this->fixture->round($round)), [$first, $second]);
        $this->fixture->moveToOldSpelling(self::PULL_REQUEST, self::OLD_SPELLING);
        $third = $this->judgedOnPullRequest('c');

        $record->of($this->fixture->round($third));

        self::assertSame([[$second, $first], [$third, $first]], array_map(static fn (array $found): array => [$found['round'], $found['first_round']], $this->payloadsOf(LedgerEventKind::RecurringP1Found)));
        self::assertSame([[$third, [$first, $second]]], array_map(static fn (array $handOver): array => [$handOver['round'], $handOver['earlier_rounds']], $this->payloadsOf(LedgerEventKind::RecurringP1HandedOver)));
        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::PULL_REQUEST);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function handedOverOnTheThirdHead(): void
    {
        $record = $this->fixture->recordRecurringP1s($this->fixture->ledger());

        foreach (['a', 'b', 'c'] as $head) {
            $record->of($this->fixture->round($this->judgedAt($head, self::KEY)));
        }

        self::assertContains(LedgerEventKind::RecurringP1HandedOver, $this->fixture->ledgerKinds());
    }

    private function outcome(): mixed
    {
        return $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    // Only the judge_done, without the recording of recurrences, so a head can flag a key before its own hand-over is written.
    private function judgedAt(string $head, ?string $key): string
    {
        return $this->judgedOn($this->fixture->startAtHead(self::CHANGE, str_repeat($head, 40)), $key);
    }

    private function judgedCleanOnAnUnreadableHead(int $roundNumber): void
    {
        $unreadable = $this->fixture->startAtHead(self::CHANGE, str_repeat('f', 40));
        $this->fixture->entities->getConnection()->executeStatement("UPDATE review_round SET verdict_identity = '' WHERE round_number = ?", [$roundNumber]);
        $this->fixture->entities->clear();
        $this->judgedOn($unreadable, null);
    }

    private function judgedOnPullRequest(string $head): string
    {
        return $this->judgedOn($this->fixture->startAtHead(self::PULL_REQUEST, str_repeat($head, 40)), self::KEY);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function payloadsOf(LedgerEventKind $kind): array
    {
        $payloads = [];

        foreach ($this->fixture->ledger()->readOfKind($kind) as $recorded) {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
            $payloads[] = $payload;
        }

        return $payloads;
    }

    private function judgedOn(string $round, ?string $key): string
    {
        return $this->judgedWith($round, null === $key ? [] : ['F1' => $key]);
    }

    /**
     * @param array<string, string> $keys
     */
    private function judgedWith(string $round, array $keys): string
    {
        $payload = ['round' => $round, 'act' => array_keys($keys), 'follow_ups' => [], 'findings' => [], 'p1_keys' => [] === $keys ? new stdClass() : $keys];

        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::JudgeDone, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());

        return $round;
    }
}
