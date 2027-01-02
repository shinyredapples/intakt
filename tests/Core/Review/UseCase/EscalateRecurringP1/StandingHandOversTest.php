<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\EscalateRecurringP1;

use Doctrine\ORM\Events;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\EscalationStillPending;
use Intakt\Core\Review\Contract\RecurringP1HandedOver;
use Intakt\Core\Review\Contract\TaskHandedOverOnRecurringP1;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\DecideRound\RecordRecurringP1s;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\EscalationsOfChange;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\HeadsAsDecided;
use Intakt\Core\Review\UseCase\EscalateRecurringP1\StandingHandOvers;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use stdClass;

// The judge_done rows are written directly, so each test names the judged head and the flagged key, and an opened round stays unjudged.
#[Group('persistence')]
#[CoversClass(StandingHandOvers::class)]
#[CoversClass(EscalationsOfChange::class)]
#[CoversClass(HeadsAsDecided::class)]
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

    public function testAHandOverStandsThroughEveryCleanMergeThatKeepsTheHandedOverDecisionUntilAHeadIsJudgedAnewWithoutTheP1(): void
    {
        $this->handedOverOnTheThirdHead();
        $handedOver = $this->roundAtTheThirdHead();
        $merged = $this->keptAt('d', $handedOver);
        $this->keptAt('e', $merged);
        self::assertTrue($this->isRefused());

        // On the merged head itself, because a second look at it shows no newer head.
        $this->judgedAt('e', null);
        self::assertTrue($this->isRefused());

        $this->judgedAt('f', null);
        self::assertFalse($this->isRefused());
    }

    public function testACleanMergeHoldsWhatTheHeadItWasMadeOnHolds(): void
    {
        $this->handedOverOnTheThirdHead();
        $clean = $this->judgedAt('d', null);
        $this->keptAt('e', $clean);
        self::assertFalse($this->isRefused());

        $this->keptAt('f', $this->roundAtTheThirdHead());
        self::assertTrue($this->isRefused());
    }

    public function testACleanMergeOfAHeadThatCannotBeReadAnyMoreReleasesNothing(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->keptAt('d', $this->roundAtTheThirdHead());
        $this->makeUnreadable(3);

        self::assertTrue($this->isRefused());
    }

    public function testAJudgedRoundThatFlagsNothingButWhoseHeadCannotBeReadKeepsTheRefusal(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedCleanOnAnUnreadableHead(4);

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    public function testAJudgedFifthRoundThatFlagsNothingAndWhoseHeadCannotBeReadKeepsTheHandOverReleasedByACleanFourthHead(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedAt('d', null);
        self::assertNull($this->outcome());
        $this->judgedCleanOnAnUnreadableHead(5);

        self::assertNull($this->outcome());
    }

    public function testAJudgedFifthRoundThatFlagsTheHandedOverKeyAndWhoseHeadCannotBeReadRefusesAgain(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedAt('d', null);
        self::assertNull($this->outcome());
        $this->judgedOnAnUnreadableHead(5, ['F1' => self::KEY]);

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    public function testAJudgedRoundWhoseHeadCannotBeReadAndWhoseOnlyP1HasNoKeyKeepsTheHandOverReleased(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedAt('d', null);
        $this->judgedOnAnUnreadableHead(5, ['F1' => null]);

        self::assertNull($this->outcome());
    }

    public function testAJudgedRoundWhoseHeadCannotBeReadAndThatFlagsTheSecondHandedOverKeyRefusesAgain(): void
    {
        $this->handedOverOnTheThirdHead(['F1' => self::KEY, 'F2' => 'second']);
        $this->judgedAt('d', null);
        self::assertNull($this->outcome());
        $this->judgedOnAnUnreadableHead(5, ['F1' => 'second']);

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    // Each judged round after the handed-over head as its head (null when it cannot be read) and the key it flags.
    /**
     * @param list<array{?string, ?string}> $laterRounds
     */
    #[DataProvider('ordersThatKeepTheRefusal')]
    public function testAnOrderOfJudgedRoundsThatMayStillFlagTheHandedOverP1Refuses(array $laterRounds): void
    {
        $this->judgedAfterTheHandOver($laterRounds);

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    /**
     * @return iterable<string, array{list<array{?string, ?string}>}>
     */
    public static function ordersThatKeepTheRefusal(): iterable
    {
        yield 'an unreadable round with another key, no readable one' => [[[null, 'another-key']]];
        yield 'an unreadable round with the key, no readable one' => [[[null, self::KEY]]];
        yield 'two clean unreadable rounds, no readable one' => [[[null, null], [null, null]]];
        yield 'a clean unreadable round after one with the key' => [[['d', null], [null, self::KEY], [null, null]]];
        yield 'an unreadable round with the key after a clean one' => [[['d', null], [null, null], [null, self::KEY]]];
        yield 'a clean unreadable round after the key on a readable head' => [[['d', self::KEY], [null, null]]];
        yield 'a clean unreadable round after the key came back on a later readable head' => [[['d', null], ['e', self::KEY], [null, null]]];
        yield 'the key back on a later readable head after a clean unreadable round' => [[['d', null], [null, null], ['e', self::KEY]]];
        yield 'the key back on a later readable head after an unreadable round with it' => [[['d', null], [null, self::KEY], ['e', self::KEY]]];
        yield 'back on the handed-over head after a clean unreadable round' => [[['d', null], [null, null], ['c', null]]];
        yield 'back on a clean head that is older than an unreadable round with the key' => [[['d', null], [null, self::KEY], ['d', null]]];
        yield 'back on a clean head that is older than a readable head with the key' => [[['d', null], ['e', self::KEY], ['d', null]]];
        yield 'the same, with a clean unreadable round after it' => [[['d', null], [null, self::KEY], ['d', null], [null, null]]];
    }

    /**
     * @param list<array{?string, ?string}> $laterRounds
     */
    #[DataProvider('ordersThatReleaseTheHandOver')]
    public function testAnOrderOfJudgedRoundsWhoseNewestReadableHeadIsNewAndCleanReleasesTheHandOver(array $laterRounds): void
    {
        $this->judgedAfterTheHandOver($laterRounds);

        self::assertNull($this->outcome());
    }

    /**
     * @return iterable<string, array{list<array{?string, ?string}>}>
     */
    public static function ordersThatReleaseTheHandOver(): iterable
    {
        yield 'an unreadable round with another key after the clean head' => [[['d', null], [null, 'another-key']]];
        yield 'several unreadable rounds without the key after the clean head' => [[['d', null], [null, null], [null, 'another-key'], [null, null]]];
        yield 'a clean unreadable round before the clean head' => [[[null, null], ['d', null]]];
        yield 'an unreadable round with the key before the first clean head' => [[[null, self::KEY], ['d', null]]];
        yield 'a new clean head after a readable head with the key' => [[['d', null], ['e', self::KEY], ['0', null]]];
        yield 'a new clean head after an unreadable round with the key' => [[['d', null], [null, self::KEY], ['e', null]]];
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

    #[TestWith(['a', false])]
    #[TestWith(['c', true])]
    #[TestWith(['e', false])]
    public function testReturningToAHandedOverHeadAllowsNoBuildOutcome(string $head, bool $refused): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedAt('d', null);
        self::assertNull($this->outcome());
        $this->fixture->startAtHead(self::CHANGE, str_repeat($head, 40));

        if ($refused) {
            $this->expectException(TaskHandedOverOnRecurringP1::class);
        }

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
        self::assertEqualsCanonicalizing([$first, $second, $third], array_column($this->payloadsOf(LedgerEventKind::RecurringP1HandedOver), 'round'));
        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::PULL_REQUEST);
    }

    public function testACleanRoundUnderAnOldSpellingNeverReleasesAHandOverAndNeitherDoesACleanCanonicalRoundOnANewerHead(): void
    {
        $this->underTwoOldSpellings(['a' => self::KEY, 'b' => self::KEY, 'd' => null]);
        $outcome = fn (): mixed => $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::PULL_REQUEST);

        try {
            $outcome();
            self::fail('A clean round under an old spelling released the hand-over.');
        } catch (TaskHandedOverOnRecurringP1) {
        }

        $this->judgedOn($this->fixture->startAtHead(self::PULL_REQUEST, str_repeat('e', 40)), null);
        $this->expectException(TaskHandedOverOnRecurringP1::class);
        $outcome();
    }

    public function testAnOlderCanonicalHeadCannotClearALaterLegacyHandOver(): void
    {
        $this->judgedOn($this->fixture->startAtHead(self::PULL_REQUEST, str_repeat('d', 40)), null);
        $this->fixture->moveToOldSpelling(self::PULL_REQUEST, self::PULL_REQUEST.'#original-canonical');
        $third = $this->flaggedOnABCUnderAnOldSpelling();
        $this->fixture->recordRecurringP1s($this->fixture->ledger())->of($this->fixture->round($third));

        self::assertNotSame([], $this->payloadsOf(LedgerEventKind::RecurringP1HandedOver));
        $this->expectException(TaskHandedOverOnRecurringP1::class);
        $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::PULL_REQUEST);
    }

    public function testWaitingAliasCannotHideThreeJudgedCanonicalHeads(): void
    {
        $this->fixture->startAtHead(self::PULL_REQUEST, str_repeat('f', 40));
        $this->fixture->entities->getConnection()->executeStatement("UPDATE review_round SET state = 'complete', reported_findings = '[]'");
        $this->fixture->moveToOldSpelling(self::PULL_REQUEST, self::OLD_SPELLING);
        $record = $this->fixture->recordRecurringP1s($this->fixture->ledger());

        foreach (['a', 'b', 'c'] as $head) {
            $record->of($this->fixture->round($this->judgedOnPullRequest($head)));
        }

        $this->expectException(TaskHandedOverOnRecurringP1::class);
        $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::PULL_REQUEST);
    }

    public function testTheThirdFlaggingHeadIsCoveredWhenCanonicalHistoryPredatesItsAlias(): void
    {
        $this->judgedOnPullRequest('a');
        $this->judgedOnPullRequest('b');
        $this->fixture->moveToOldSpelling(self::PULL_REQUEST, self::PULL_REQUEST.'#original-canonical');
        $third = $this->judgedOnPullRequest('c');
        $this->fixture->moveToOldSpelling(self::PULL_REQUEST, self::PULL_REQUEST.'#legacy');
        $this->backToCanonical();
        $round = $this->fixture->round($third);
        $this->fixture->recordRecurringP1s($this->fixture->ledger())->of($round);

        self::assertNotSame([], $this->payloadsOf(LedgerEventKind::RecurringP1HandedOver));
        self::assertTrue($this->fixture->escalationsOfChange()->handedOver($round));
    }

    public function testACanonicalReviewOfAnEarlierLegacyHeadCannotReleaseTheHold(): void
    {
        $this->underTwoOldSpellings(['a' => self::KEY, 'b' => self::KEY, 'd' => null]);
        $this->judgedOn($this->fixture->startAtHead(self::PULL_REQUEST, str_repeat('d', 40)), null);

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::PULL_REQUEST);
    }

    public function testTheThirdFlaggingHeadIsHandedOverAcrossLegacySpellings(): void
    {
        $third = $this->underTwoOldSpellings(['d' => null, 'e' => null, 'a' => self::KEY, 'b' => self::KEY]);

        self::assertTrue($this->fixture->escalationsOfChange()->handedOver($this->fixture->round($third)));
    }

    public function testAReturnToAHeadCannotHideTheFirstFlagUnderAnotherSpelling(): void
    {
        $this->underTwoOldSpellings(['d' => null, 'a' => self::KEY], ['a', 'b', 'c']);

        self::assertCount(3, $this->payloadsOf(LedgerEventKind::RecurringP1HandedOver));
    }

    public function testTheTrueThirdHeadIsCoveredWhenAHeadFlagsUnderTwoOldSpellings(): void
    {
        $this->underTwoOldSpellings(['d' => null, 'e' => null, 'f' => null, 'a' => self::KEY], ['b', 'c', 'a']);
        $this->fixture->recordRecurringP1s($this->fixture->ledger())->of($this->fixture->round($this->judgedOnPullRequest('c')));

        self::assertCount(3, $this->payloadsOf(LedgerEventKind::RecurringP1HandedOver));
        self::assertSame([], $this->fixture->escalations->messages);
    }

    public function testALaterRoundOnAnyHeadOfAKeyWhoseThirdHeadIsUnknownQueuesNoEscalation(): void
    {
        $this->underTwoOldSpellings(['d' => null, 'e' => null, 'a' => self::KEY, 'b' => self::KEY]);
        $record = $this->fixture->recordRecurringP1s($this->fixture->ledger());

        foreach (['a', 'b', 'c'] as $head) {
            $record->of($this->fixture->round($this->judgedOnPullRequest($head)));
        }

        self::assertSame([], $this->fixture->escalations->messages);
    }

    public function testAHandOverWhoseRoundsAllHaveUnreadableHeadsStandsWhileANewerRoundIsOnlyOpened(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->fixture->startAtHead(self::CHANGE, str_repeat('d', 40));
        $this->makeUnreadable(1, 2, 3, 4);

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    #[TestWith([null])]
    #[TestWith(['a'])]
    public function testAHandOverHoldsFromItsOwnRoundAlsoWhenNoReadableJudgingOfItNamesTheKey(?string $backOn): void
    {
        $this->judgedAt('a', null);
        $payload = ['round' => $this->judgedAt('c', null), 'finding' => 'F1', 'key' => self::KEY, 'earlier_rounds' => []];
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::RecurringP1HandedOver, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());

        if (null !== $backOn) {
            $this->judgedAt($backOn, null);
        }

        $this->fixture->startAtHead(self::CHANGE, str_repeat('d', 40));

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    // Also at read 4, because a pass ends there and the judged head is not the latest.
    #[TestWith([3])]
    #[TestWith([4])]
    public function testAJudgingThatFlagsTheKeyDuringAStandingOrTheLastReadRefuses(int $during): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedAt('d', null);
        $fifth = $this->fixture->startAtHead(self::CHANGE, str_repeat('e', 40));
        $this->fixture->startAtHead(self::CHANGE, str_repeat('f', 40));
        $ledger = new BeforeEachReadMentioning($this->fixture->ledger(), function (int $read) use ($during, $fifth): void {
            if ($during === $read) {
                $this->judgedOn($fifth, self::KEY);
            }
        });

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->fixture->escalationsOfChange($ledger)->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    public function testOpeningAFlaggingHeadDuringTheFinalReadRestoresTheHold(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedAt('d', null);
        $waiting = $this->fixture->round($this->fixture->startAtHead(self::CHANGE, str_repeat('e', 40)));
        $waiting->moveTo(RoundState::Complete->value);
        $waiting->keepReportedFindings('[]');
        $this->fixture->entities->flush();
        $ledger = new BeforeEachReadMentioning($this->fixture->ledger(), function (int $read): void {
            if (4 === $read) {
                $this->fixture->recordRecurringP1s($this->fixture->ledger())->of($this->fixture->round($this->judgedAt('f', self::KEY)));
            }
        });

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->fixture->escalationsOfChange($ledger)->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    public function testAHandedOverChangeJudgedDuringEveryStandingReadRefuses(): void
    {
        $this->handedOverOnTheThirdHead();

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcomeWhileJudgedDuringEveryRead();
    }

    public function testAChangeWithoutAHandOverJudgedDuringEveryStandingReadIsStillPending(): void
    {
        $this->expectException(EscalationStillPending::class);

        $this->outcomeWhileJudgedDuringEveryRead();
    }

    public function testBackOnACleanHeadAfterANewerReadableHeadFlaggedTheKeyWithoutItsOwnHandOverRefuses(): void
    {
        $this->handedOverOnTheThirdHead();
        $this->judgedAt('d', null);
        $this->judgedAt('e', self::KEY);
        self::assertCount(1, $this->payloadsOf(LedgerEventKind::RecurringP1HandedOver));
        $this->judgedAt('d', null);

        $this->expectException(TaskHandedOverOnRecurringP1::class);

        $this->outcome();
    }

    // Over 200 rounds, because the ledger then reads them in more than one query: the newest before the fourth, and both judgings commit in between.
    public function testJudgingsCommittedBetweenTwoPartsOfOneStandingReadRefuse(): void
    {
        $this->handedOverOnTheThirdHead();
        $clean = $this->fixture->startAtHead(self::CHANGE, str_repeat('d', 40));
        $rounds = array_map(fn (int $number): string => $this->fixture->startAtHead(self::CHANGE, sprintf('%040x', $number)), range(5, 207));
        $this->judgedOn($rounds[200], null);
        $this->makeUnreadable(205, 206);
        $listener = new OnFirstLoadOf($rounds[200], function () use ($clean, $rounds): void {
            $this->judgedOn($rounds[201], self::KEY);
            $this->judgedOn($clean, null);
        });
        $this->fixture->entities->getEventManager()->addEventListener(Events::postLoad, $listener);
        $refused = false;

        try {
            $this->outcome();
        } catch (TaskHandedOverOnRecurringP1) {
            $refused = true;
        }

        self::assertTrue($listener->done);
        self::assertTrue($refused);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    /**
     * @param array<string, string> $keys
     */
    private function handedOverOnTheThirdHead(array $keys = ['F1' => self::KEY]): void
    {
        $record = $this->fixture->recordRecurringP1s($this->fixture->ledger());

        foreach (['a', 'b', 'c'] as $head) {
            $record->of($this->fixture->round($this->judgedWith($this->fixture->startAtHead(self::CHANGE, str_repeat($head, 40)), $keys)));
        }

        self::assertCount(count($keys), $this->payloadsOf(LedgerEventKind::RecurringP1HandedOver));
    }

    // Without the recording of recurrences, so no later round brings a hand-over of its own.
    /**
     * @param list<array{?string, ?string}> $laterRounds
     */
    private function judgedAfterTheHandOver(array $laterRounds): void
    {
        $this->handedOverOnTheThirdHead();

        foreach ($laterRounds as $index => [$head, $key]) {
            null === $head ? $this->judgedOnAnUnreadableHead($index + 4, null === $key ? [] : ['F1' => $key]) : $this->judgedAt($head, $key);
        }
    }

    private function outcome(): mixed
    {
        return $this->fixture->escalationsOfChange()->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    private function roundAtTheThirdHead(): string
    {
        $round = array_first($this->payloadsOf(LedgerEventKind::RecurringP1HandedOver))['round'] ?? null;

        return is_string($round) ? $round : self::fail('No round was handed over.');
    }

    // As VerdictStepDone::keptIn() writes it: the act list of the round it keeps, without the keys.
    private function keptAt(string $head, string $from): string
    {
        $round = $this->fixture->startAtHead(self::CHANGE, str_repeat($head, 40));
        $payload = ['round' => $round, 'act' => ['F1'], 'follow_ups' => [], 'findings' => [], 'p1_keys' => new stdClass(), 'kept_from' => $from];
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::JudgeDone, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());

        return $round;
    }

    private function isRefused(): bool
    {
        try {
            $this->outcome();

            return false;
        } catch (TaskHandedOverOnRecurringP1) {
            return true;
        }
    }

    private function outcomeWhileJudgedDuringEveryRead(): void
    {
        $opened = array_map(fn (int $head): string => $this->fixture->startAtHead(self::CHANGE, sprintf('%040x', $head)), range(1, 20));
        $ledger = new BeforeEachReadMentioning($this->fixture->ledger(), function (int $read) use ($opened): void {
            if ($read < 20) {
                $this->judgedOn($opened[$read - 1], null);
            }
        });

        $this->fixture->escalationsOfChange($ledger)->outcomeAtLatestHead('alpha', self::CHANGE);
    }

    // Only the judge_done, without the recording of recurrences, so a head can flag a key before its own hand-over is written.
    private function judgedAt(string $head, ?string $key): string
    {
        return $this->judgedOn($this->fixture->startAtHead(self::CHANGE, str_repeat($head, 40)), $key);
    }

    private function judgedCleanOnAnUnreadableHead(int $roundNumber): void
    {
        $this->judgedOnAnUnreadableHead($roundNumber, []);
    }

    // Each round on a commit of its own, so only the unreadable identity hides the head.
    /**
     * @param array<string, ?string> $keys
     */
    private function judgedOnAnUnreadableHead(int $roundNumber, array $keys): void
    {
        $unreadable = $this->fixture->startAtHead(self::CHANGE, str_repeat((string) $roundNumber, 40));
        $this->makeUnreadable($roundNumber);
        $this->judgedWith($unreadable, $keys);
    }

    private function makeUnreadable(int ...$roundNumbers): void
    {
        foreach ($roundNumbers as $number) {
            self::assertSame(1, $this->fixture->entities->getConnection()->executeStatement("UPDATE review_round SET verdict_identity = '' WHERE round_number = ?", [$number]));
        }

        $this->fixture->entities->clear();
    }

    // The given rounds go under one old spelling and the later heads' flagging rounds under another, so their numbers are no timeline; returns the last one.
    /**
     * @param array<string, ?string> $judged
     * @param non-empty-list<string> $later
     */
    private function underTwoOldSpellings(array $judged, array $later = ['c']): string
    {
        foreach ($judged as $head => $key) {
            $this->judgedOn($this->fixture->startAtHead(self::PULL_REQUEST, str_repeat($head, 40)), $key);
        }

        $this->fixture->moveToOldSpelling(self::PULL_REQUEST, self::OLD_SPELLING);
        $rounds = array_map($this->judgedOnPullRequest(...), $later);
        $last = end($rounds);
        $this->fixture->moveToOldSpelling(self::PULL_REQUEST, self::PULL_REQUEST.'#old');
        $this->fixture->recordRecurringP1s($this->fixture->ledger())->of($this->fixture->round($last));

        return $last;
    }

    // Canonical rounds from before the migration, older than the old-spelling ones, because the migration keeps both sets.
    private function flaggedOnABCUnderAnOldSpelling(): string
    {
        $this->judgedOnPullRequest('a');
        $this->judgedOnPullRequest('b');
        $third = $this->judgedOnPullRequest('c');
        $this->fixture->moveToOldSpelling(self::PULL_REQUEST, self::PULL_REQUEST.'#legacy');
        $this->backToCanonical();

        return $third;
    }

    private function backToCanonical(): void
    {
        foreach (['change_findings', 'review_round'] as $table) {
            $this->fixture->entities->getConnection()->executeStatement("UPDATE {$table} SET change_ref = ? WHERE change_ref = ?", [self::PULL_REQUEST, self::PULL_REQUEST.'#original-canonical']);
        }

        $this->fixture->entities->clear();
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
     * @param array<string, ?string> $keys
     */
    private function judgedWith(string $round, array $keys): string
    {
        $payload = ['round' => $round, 'act' => array_keys($keys), 'follow_ups' => [], 'findings' => [], 'p1_keys' => [] === $keys ? new stdClass() : $keys];

        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::JudgeDone, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());

        return $round;
    }
}
