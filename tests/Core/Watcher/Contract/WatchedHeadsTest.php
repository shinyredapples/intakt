<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\NewestCi;
use Intakt\Core\Watcher\Contract\ProtectedAsk;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\CleanMerges;
use Intakt\Core\Watcher\Domain\DecisionAnswers;
use Intakt\Core\Watcher\Domain\HeadAsks;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WatchedHeads::class)]
#[CoversClass(DecisionAnswers::class)]
#[CoversClass(CleanMerges::class)]
#[CoversClass(HeadAsks::class)]
#[UsesClass(ListedHead::class)]
final class WatchedHeadsTest extends TestCase
{
    private const string FIX = 'https://github.com/acme/widget/pull/4871';

    /**
     * @param list<array{LedgerEventKind, array<string, string>}> $lines
     */
    #[DataProvider('ciLines')]
    public function testCiIsPendingOnAHeadOnlyWhileItsNewestCiLineSaysSo(array $lines, bool $pending): void
    {
        self::assertSame($pending, NewestCi::Pending === $this->after($lines)->newestCiOn(new ListedHead('widget', self::FIX, 'a')));
    }

    /**
     * @return iterable<string, array{list<array{LedgerEventKind, array<string, string>}>, bool}>
     */
    public static function ciLines(): iterable
    {
        $pending = [LedgerEventKind::HeadPending, ['read_again_at' => '2026-12-11T10:10:00+00:00']];

        yield 'no line' => [[], false];
        yield 'a pending line, however long ago its next read was due' => [[$pending], true];
        yield 'a wait for the head itself' => [[[LedgerEventKind::HeadPending, ['cause' => 'head_not_fetched']]], false];
        yield 'a pending line of another head' => [[[LedgerEventKind::HeadPending, ['head' => 'b']]], false];
        yield 'a failed read after the pending line' => [[$pending, [LedgerEventKind::HeadFailed, []]], true];
        yield 'a red line after the pending one' => [[$pending, [LedgerEventKind::HeadRed, []]], false];
        yield 'a queued round after the pending line' => [[$pending, [LedgerEventKind::RoundQueued, []]], false];
    }

    /**
     * @param list<array{LedgerEventKind, array<string, string>}> $lines
     */
    #[DataProvider('redLines')]
    public function testCiIsRedOnAHeadOnlyWhileItsNewestCiLineSaysSo(array $lines, bool $red): void
    {
        self::assertSame($red, NewestCi::Red === $this->after($lines)->newestCiOn(new ListedHead('widget', self::FIX, 'a')));
    }

    /**
     * @return iterable<string, array{list<array{LedgerEventKind, array<string, string>}>, bool}>
     */
    public static function redLines(): iterable
    {
        $red = [LedgerEventKind::HeadRed, []];

        yield 'no line' => [[], false];
        yield 'a failed run' => [[$red], true];
        yield 'a cancelled run no newer run replaced' => [[[LedgerEventKind::HeadRed, ['cause' => 'ci_cancelled']]], true];
        yield 'a head that did not boot, which is no CI result' => [[[LedgerEventKind::HeadRed, ['cause' => 'boot_failed']]], false];
        yield 'a red line of another head' => [[[LedgerEventKind::HeadRed, ['head' => 'b']]], false];
        yield 'a red line of another pull request' => [[[LedgerEventKind::HeadRed, ['change' => 'https://github.com/acme/widget/pull/4872']]], false];
        yield 'a failed read after the red line' => [[$red, [LedgerEventKind::HeadFailed, []]], true];
        yield 'a rerun after the red line' => [[$red, [LedgerEventKind::HeadPending, []]], false];
        yield 'a queued round after the red line' => [[$red, [LedgerEventKind::RoundQueued, []]], false];
    }

    // On head a after the branch moved to b and back, because its own answer is then not always the newest one on what it shows.
    /**
     * @param list<array{LedgerEventKind, array<string, mixed>}> $answers
     */
    #[DataProvider('answersOnTwoHeads')]
    public function testAnApprovedHeadListedAgainWaitsOnlyWhileANewerSendBackStandsOnItsDecision(array $answers, string $shownOnB, ProtectedAskState $state): void
    {
        $heads = $this->after([
            [LedgerEventKind::OwnerDecisionsShown, ['decisions' => [['decision' => 'protected_paths:one']]]],
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            [LedgerEventKind::OwnerDecisionsShown, ['head' => 'b', 'decisions' => [['decision' => $shownOnB]]]],
            ...$answers,
        ]);

        self::assertSame([$state, $state], [$heads->protectedAskStateAt('widget', self::FIX, 'a'), $heads->protectedAskAt('widget', self::FIX, 'a')?->state]);
    }

    /**
     * @return iterable<string, array{list<array{LedgerEventKind, array<string, mixed>}>, string, ProtectedAskState}>
     */
    public static function answersOnTwoHeads(): iterable
    {
        $on = static fn (LedgerEventKind $kind, string $head, string $time): array => [$kind, ['head' => $head, 'decided_at' => '2026-12-20T'.$time.'+00:00']];
        $approvedA = $on(LedgerEventKind::OwnerApprovedHead, 'a', '10:00:00');
        $sentBackB = $on(LedgerEventKind::OwnerSentBackHead, 'b', '11:00:00');

        yield 'a newer send-back of a head that keeps the decision' => [[$approvedA, $sentBackB], 'protected_paths:one', ProtectedAskState::Open];
        yield 'a send-back in the same second' => [[$approvedA, $on(LedgerEventKind::OwnerSentBackHead, 'b', '10:00:00')], 'protected_paths:one', ProtectedAskState::Open];
        yield 'a send-back of another decision' => [[$approvedA, $sentBackB], 'protected_paths:two', ProtectedAskState::Approved];
        yield 'an approval of the head after the send-back' => [[$approvedA, $sentBackB, $on(LedgerEventKind::OwnerApprovedHead, 'a', '12:00:00')], 'protected_paths:one', ProtectedAskState::Approved];
        yield 'a send-back of the head itself, whatever is approved later elsewhere' => [[$on(LedgerEventKind::OwnerSentBackHead, 'a', '10:00:00'), $on(LedgerEventKind::OwnerApprovedHead, 'b', '11:00:00')], 'protected_paths:one', ProtectedAskState::SentBack];
        yield 'a request at the end answered by the older approval' => [[[LedgerEventKind::OwnerAsked, ['round' => 'round-1']], $approvedA, $sentBackB], 'protected_paths:one', ProtectedAskState::Open];
    }

    // On an approved head and on a fresh one that shows the same, because one decision has one newest answer whichever head asks for it.
    /**
     * @param list<array{LedgerEventKind, array<string, mixed>}> $answers
     */
    #[DataProvider('answersOnThreeHeads')]
    public function testAnApprovedHeadListedAgainAndAFreshHeadReadTheSameNewestAnswer(array $answers, ProtectedAskState $state): void
    {
        $shown = ['decisions' => [['decision' => 'protected_paths:one']]];
        $heads = $this->after([
            [LedgerEventKind::OwnerDecisionsShown, $shown],
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            ...array_map(static fn (string $head): array => [LedgerEventKind::OwnerDecisionsShown, ['head' => $head, ...$shown]], ['b', 'c', 'd']),
            [LedgerEventKind::OwnerApprovedHead, ['decided_at' => '2026-12-20T10:00:00+00:00']],
            ...$answers,
        ]);

        self::assertSame([$state, $state], array_map(static fn (string $head): ?ProtectedAskState => $heads->protectedAskStateAt('widget', self::FIX, $head), ['a', 'd']));
    }

    /**
     * @return iterable<string, array{list<array{LedgerEventKind, array<string, mixed>}>, ProtectedAskState}>
     */
    public static function answersOnThreeHeads(): iterable
    {
        $on = static fn (LedgerEventKind $kind, string $head, string $time): array => [$kind, ['head' => $head, 'decided_at' => '2026-12-20T'.$time.'+00:00']];
        $voided = static fn (string $head, string $until): array => [LedgerEventKind::OwnerApprovalsVoided, ['head' => $head, 'voided_until' => '2026-12-20T'.$until.'+00:00']];
        $sentBackB = $on(LedgerEventKind::OwnerSentBackHead, 'b', '11:00:00');

        yield 'an approval of a third head after the send-back' => [[$sentBackB, $on(LedgerEventKind::OwnerApprovedHead, 'c', '12:00:00')], ProtectedAskState::Approved];
        yield 'an approval of a third head in the second of the send-back' => [[$sentBackB, $on(LedgerEventKind::OwnerApprovedHead, 'c', '11:00:00')], ProtectedAskState::Open];
        yield 'an approval of a third head before the send-back' => [[$on(LedgerEventKind::OwnerApprovedHead, 'c', '10:30:00'), $sentBackB], ProtectedAskState::Open];
        yield 'an approval of a third head the forge voided' => [[$sentBackB, $on(LedgerEventKind::OwnerApprovedHead, 'c', '12:00:00'), [LedgerEventKind::OwnerApprovalsVoided, ['head' => 'c', 'voided_until' => '2026-12-20T12:00:00+00:00']]], ProtectedAskState::Open];
        yield 'a later approval of another head the forge voided' => [[$on(LedgerEventKind::OwnerApprovedHead, 'b', '11:00:00'), $voided('b', '11:00:00')], ProtectedAskState::Open];
        yield 'a void on another head the owner never approved' => [[$voided('b', '11:00:00')], ProtectedAskState::Open];
        yield 'a void in the second of the approval' => [[$voided('b', '10:00:00')], ProtectedAskState::Open];
        yield 'a void on a head nobody read' => [[$voided('unread', '11:00:00')], ProtectedAskState::Open];
        yield 'an approval of a third head after the void' => [[$voided('b', '11:00:00'), $on(LedgerEventKind::OwnerApprovedHead, 'c', '12:00:00')], ProtectedAskState::Approved];
        yield 'a void older than the approval' => [[$voided('b', '09:00:00')], ProtectedAskState::Approved];
    }

    // The question's own line can stand after the answer, because an earlier pass posted it and could not record it.
    /**
     * @param array<string, mixed> $more
     */
    #[TestWith([['posted_earlier' => true], ProtectedAskState::Approved])]
    #[TestWith([[], ProtectedAskState::Open])]
    public function testAnApprovalGivenBeforeTheQuestionsLineCarriesOnlyWhenTheQuestionWasPostedEarlier(array $more, ProtectedAskState $state): void
    {
        $shown = ['decisions' => [['decision' => 'protected_paths:one']]];
        $heads = $this->after([
            [LedgerEventKind::OwnerDecisionsShown, $shown],
            [LedgerEventKind::OwnerDecisionsShown, ['head' => 'b', ...$shown]],
            [LedgerEventKind::OwnerApprovedHead, ['head' => 'b', 'decided_at' => '2026-12-20T10:00:00+00:00']],
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one', ...$more]],
            [LedgerEventKind::OwnerDecisionsShown, ['head' => 'c', ...$shown]],
        ]);

        self::assertSame($state, $heads->protectedAskStateAt('widget', self::FIX, 'c'));
    }

    // What the unread head showed is unknown, so the older approval must not carry past the owner's newer word.
    public function testASendBackOfAHeadNobodyReadStopsAnOlderApprovalFromCarrying(): void
    {
        $shown = ['decisions' => [['decision' => 'protected_paths:one']]];
        $lines = [
            [LedgerEventKind::OwnerDecisionsShown, $shown],
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            [LedgerEventKind::OwnerApprovedHead, ['decided_at' => '2026-12-20T10:00:00+00:00']],
            [LedgerEventKind::OwnerDecisionsShown, ['head' => 'c', ...$shown]],
        ];
        $sentBack = [LedgerEventKind::OwnerSentBackHead, ['head' => 'unread', 'decided_at' => '2026-12-20T11:00:00+00:00']];

        self::assertSame(ProtectedAskState::Approved, $this->after($lines)->protectedAskStateAt('widget', self::FIX, 'c'));
        self::assertSame(ProtectedAskState::Open, $this->after([...$lines, $sentBack])->protectedAskStateAt('widget', self::FIX, 'c'));
    }

    // Two decisions on head a, because an approval of a head that shows only one of them must not lift a send-back of the other.
    public function testAnApprovalOfOneDecisionLiftsNoSendBackOfAnother(): void
    {
        $heads = $this->after([
            self::shows('a', 'protected_paths:one', 'dependency_change:two'),
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:two']],
            self::shows('b', 'protected_paths:one', 'dependency_change:two'),
            self::shows('c', 'protected_paths:one'),
            [LedgerEventKind::OwnerApprovedHead, ['decided_at' => '2026-12-20T10:00:00+00:00']],
            [LedgerEventKind::OwnerSentBackHead, ['head' => 'b', 'decided_at' => '2026-12-20T11:00:00+00:00']],
            [LedgerEventKind::OwnerApprovedHead, ['head' => 'c', 'decided_at' => '2026-12-20T12:00:00+00:00']],
        ]);

        self::assertSame(ProtectedAskState::Open, $heads->protectedAskStateAt('widget', self::FIX, 'a'));
    }

    // On the head whose approval was withdrawn, because it has no answer of its own left and must not take the older approval of the head before it.
    public function testAHeadWhoseApprovalWasVoidedTakesNoOlderApprovalOfItsDecision(): void
    {
        $lines = [
            self::shows('a', 'protected_paths:one'),
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            self::shows('b', 'protected_paths:one'),
            self::approved('a', '10:00:00'),
            self::approved('b', '11:00:00'),
        ];
        $voided = [LedgerEventKind::OwnerApprovalsVoided, ['head' => 'b', 'voided_until' => '2026-12-20T11:00:00+00:00']];

        self::assertSame(ProtectedAskState::Approved, $this->after($lines)->protectedAskStateAt('widget', self::FIX, 'b'));
        self::assertSame(ProtectedAskState::Open, $this->after([...$lines, $voided])->protectedAskStateAt('widget', self::FIX, 'b'));
    }

    public function testAVoidOnAHeadThatShowsAnotherDecisionLeavesAnApprovalStanding(): void
    {
        $heads = $this->after([
            self::shows('a', 'protected_paths:one'),
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            self::shows('b', 'protected_paths:two'),
            self::shows('c', 'protected_paths:one'),
            self::approved('a', '10:00:00'),
            [LedgerEventKind::OwnerApprovalsVoided, ['head' => 'b', 'voided_until' => '2026-12-20T11:00:00+00:00']],
        ]);

        self::assertSame([ProtectedAskState::Approved, ProtectedAskState::Approved], array_map(static fn (string $head): ?ProtectedAskState => $heads->protectedAskStateAt('widget', self::FIX, $head), ['a', 'c']));
    }

    #[TestWith(['b', ProtectedAskState::Open])]
    #[TestWith(['a', ProtectedAskState::Approved])]
    public function testAFreshHeadIsApprovedOnlyOnceEveryDecisionItShowsIs(string $approved, ProtectedAskState $state): void
    {
        $heads = $this->after([
            self::shows('a', 'protected_paths:one', 'dependency_change:two'),
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:two']],
            self::shows('b', 'protected_paths:one'),
            self::approved($approved, '10:00:00'),
            self::shows('c', 'protected_paths:one', 'dependency_change:two'),
        ]);

        self::assertSame([$state, $state], [$heads->protectedAskStateAt('widget', self::FIX, 'c'), $heads->protectedAskAt('widget', self::FIX, 'c')?->state]);
    }

    // On a fresh head and on one approved before a newer send-back, because a state without an ask would read as an answer and the second decision would never be asked about.
    public function testAHeadWithOnlyOneOfItsDecisionsAskedAboutIsStillToBeAsked(): void
    {
        $heads = $this->after([
            self::shows('a', 'protected_paths:one', 'dependency_change:two'),
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            self::shows('b', 'protected_paths:one'),
            self::approved('a', '10:00:00'),
            [LedgerEventKind::OwnerSentBackHead, ['head' => 'b', 'decided_at' => '2026-12-20T11:00:00+00:00']],
            self::shows('c', 'protected_paths:one', 'dependency_change:two'),
        ]);

        self::assertSame([null, null, null, null], [
            $heads->protectedAskAt('widget', self::FIX, 'c'),
            $heads->protectedAskStateAt('widget', self::FIX, 'c'),
            $heads->protectedAskAt('widget', self::FIX, 'a'),
            $heads->protectedAskStateAt('widget', self::FIX, 'a'),
        ]);
    }

    // The owner approved what the head's newest reading shows, so a decision that reading no longer holds was not approved.
    public function testAnApprovalCarriesNoDecisionTheHeadsNewestReadingNoLongerShows(): void
    {
        $heads = $this->after([
            self::shows('a', 'protected_paths:one'),
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            self::shows('a'),
            self::approved('a', '10:00:00'),
            self::shows('b', 'protected_paths:one'),
        ]);

        self::assertSame(ProtectedAskState::Open, $heads->protectedAskStateAt('widget', self::FIX, 'b'));
    }

    // The owner may have read the earlier question when they sent it back, so the older approval stays ended.
    public function testASendBackEndsAnApprovalOfADecisionTheHeadShowedOnce(): void
    {
        $heads = $this->after([
            self::shows('a', 'protected_paths:one'),
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            self::approved('a', '10:00:00'),
            self::shows('b', 'protected_paths:one'),
            self::shows('b'),
            [LedgerEventKind::OwnerSentBackHead, ['head' => 'b', 'decided_at' => '2026-12-20T11:00:00+00:00']],
            self::shows('c', 'protected_paths:one'),
        ]);

        self::assertSame(ProtectedAskState::Open, $heads->protectedAskStateAt('widget', self::FIX, 'c'));
    }

    // The owner answered on a head they saw before the watcher read it or recorded the question, so the place of the approval's line does not end its carry.
    public function testAnApprovalOfAHeadFirstReadAfterTheQuestionCarriesAlsoWhenItsLineStandsBeforeIt(): void
    {
        $heads = $this->after([
            self::shows('a', 'protected_paths:one'),
            self::approved('b', '10:00:00'),
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            self::shows('b', 'protected_paths:one'),
            self::shows('c', 'protected_paths:one'),
        ]);

        self::assertSame(ProtectedAskState::Approved, $heads->protectedAskStateAt('widget', self::FIX, 'c'));
    }

    // On a fresh head, on the approved head listed again and on head b itself, whose later approval counts for b alone and must not hide that b was sent back.
    /**
     * @param list<array{LedgerEventKind, array<string, mixed>}> $before
     * @param list<array{LedgerEventKind, array<string, mixed>}> $after
     */
    #[DataProvider('readingsOfAHeadWhoseApprovalDoesNotCarry')]
    public function testASendBackStillEndsOlderApprovalsWhenALaterApprovalOfItsHeadDoesNotCarry(array $before, array $after): void
    {
        $heads = $this->after([
            self::shows('a', 'protected_paths:one'),
            ...$before,
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            ...$after,
            self::approved('a', '10:00:00'),
            [LedgerEventKind::OwnerSentBackHead, ['head' => 'b', 'decided_at' => '2026-12-20T11:00:00+00:00']],
            self::approved('b', '12:00:00'),
            self::shows('c', 'protected_paths:one'),
        ]);

        self::assertSame(
            [ProtectedAskState::Open, ProtectedAskState::Open, ProtectedAskState::Approved],
            array_map(static fn (string $head): ?ProtectedAskState => $heads->protectedAskStateAt('widget', self::FIX, $head), ['c', 'a', 'b']),
        );
    }

    /**
     * @return iterable<string, array{list<array{LedgerEventKind, array<string, mixed>}>, list<array{LedgerEventKind, array<string, mixed>}>}>
     */
    public static function readingsOfAHeadWhoseApprovalDoesNotCarry(): iterable
    {
        yield 'a head nobody read' => [[], []];
        yield 'a head read before the question' => [[self::shows('b', 'protected_paths:one')], []];
        yield 'a head whose newest reading dropped the decision' => [[], [self::shows('b', 'protected_paths:one'), self::shows('b')]];
    }

    /**
     * @param list<array{LedgerEventKind, array<string, mixed>}> $lines
     */
    #[DataProvider('headsAVerdictMayAskAbout')]
    public function testAVerdictMayAskOnlyAboutAReadProtectedHeadTheOwnerIsNotInvolvedIn(array $lines, bool $may): void
    {
        self::assertSame($may, $this->after($lines)->mayAVerdictAskAt(new ListedHead('widget', self::FIX, 'a')));
    }

    /**
     * @return iterable<string, array{list<array{LedgerEventKind, array<string, mixed>}>, bool}>
     */
    public static function headsAVerdictMayAskAbout(): iterable
    {
        yield 'its protected diff has a question' => [[self::shows('a', 'protected_paths:one'), [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']]], true];
        yield 'an earlier head was approved' => [[self::shows('b', 'protected_paths:one'), [LedgerEventKind::OwnerAsked, ['head' => 'b', 'decision' => 'protected_paths:one']], self::approved('b', '10:00:00'), self::shows('a', 'protected_paths:one')], true];
        yield 'never read' => [[], false];
        yield 'only a dependency change' => [[self::shows('a', 'dependency_change:two')], false];
        yield 'a dependency bot\'s' => [[[LedgerEventKind::OwnerDecisionsShown, ['decisions' => [['decision' => 'protected_paths:one']], 'author' => 'dependency_bot']]], false];
        yield 'a request about the head' => [[self::shows('a', 'protected_paths:one'), [LedgerEventKind::OwnerAsked, ['round' => 'r']]], false];
        yield 'approved itself' => [[self::shows('a', 'protected_paths:one'), self::approved('a', '10:00:00')], false];
    }

    /**
     * @param array<string, mixed> $approved
     * @param array<string, mixed> $merged
     */
    #[DataProvider('decisionsOfAMergedHead')]
    public function testACleanMergeKeepsAnApprovalOnlyWhileItShowsNothingTheOwnerDidNotSee(array $approved, array $merged, ?ProtectedAskState $state): void
    {
        $heads = $this->after([self::showsIn('a', $approved), self::approved('a', '10:00:00'), self::showsIn('b', $merged, 'a')]);

        self::assertSame($state, $heads->protectedAskStateAt('widget', self::FIX, 'b'));
        self::assertSame($state instanceof ProtectedAskState, $heads->areOwnerDecisionsSettledAt(new ListedHead('widget', self::FIX, 'b')));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, ?ProtectedAskState}>
     */
    public static function decisionsOfAMergedHead(): iterable
    {
        $paths = static fn (string $decision, string ...$paths): array => ['decision' => $decision, 'paths' => array_map(static fn (string $path): array => ['path' => $path], array_values($paths))];
        $floor = static fn (string $digest, string ...$floors): array => [...$paths('protected_paths:floors:'.$digest, 'gates/rule'), 'floors' => [['path' => 'gates/rule', 'floors' => array_map(static fn (string $floor): array => ['floor' => $floor], array_values($floors))]]];
        $findings = static fn (string $digest, string ...$reasons): array => ['decision' => 'dependency_change:'.$digest, 'findings' => array_map(static fn (string $reason): array => ['subject' => 'acme/tool', 'reason' => $reason], array_values($reasons))];

        yield 'the same path under another digest' => [$paths('protected_paths:one', 'bin/check'), $paths('protected_paths:two', 'bin/check'), ProtectedAskState::Approved];
        yield 'fewer paths, because main took one over' => [$paths('protected_paths:one', 'bin/check', 'bin/probe'), $paths('protected_paths:two', 'bin/check'), ProtectedAskState::Approved];
        yield 'another path of the same kind' => [$paths('protected_paths:one', 'bin/check'), $paths('protected_paths:two', 'bin/check', 'bin/probe'), null];
        yield 'two paths that read alike once redacted' => [$paths('protected_paths:one', 'bin/[redacted]'), $paths('protected_paths:two', 'bin/[redacted]', 'bin/[redacted]'), null];
        $hidden = ['hidden' => true];
        yield 'one hidden path in the place of another' => [[...$paths('protected_paths:one', 'bin/[redacted]'), ...$hidden], [...$paths('protected_paths:two', 'bin/[redacted]'), ...$hidden], null];
        yield 'a path whose name is the marker in the place of a hidden one' => [[...$paths('protected_paths:one', 'bin/[redacted]'), ...$hidden], $paths('protected_paths:two', 'bin/[redacted]'), null];
        yield 'a hidden path in the place of one whose name is the marker' => [$paths('protected_paths:one', 'bin/[redacted]'), [...$paths('protected_paths:two', 'bin/[redacted]'), ...$hidden], null];
        yield 'a hidden path under the same digest' => [[...$paths('protected_paths:one', 'bin/[redacted]'), ...$hidden], [...$paths('protected_paths:one', 'bin/[redacted]'), ...$hidden], ProtectedAskState::Approved];
        // Without the mark on either, as a line from before the mark and a file named like one, because both then read the same.
        yield 'a path whose name is the marker in the place of one an older line hid' => [$paths('protected_paths:one', 'bin/[redacted]'), $paths('protected_paths:two', 'bin/[redacted]'), null];
        yield 'a path whose name holds the substitute for other bytes in the place of one an older line wrote so' => [$paths('protected_paths:one', "bin/\u{FFFD}"), $paths('protected_paths:two', "bin/\u{FFFD}"), null];
        $hiddenFloor = static fn (string $digest): array => ['decision' => 'protected_paths:floors:'.$digest, 'floors' => [['path' => 'gates/[redacted]', 'floors' => [['floor' => 'permissions']]]]];
        yield 'a floor path an older line hid' => [$hiddenFloor('one'), $hiddenFloor('two'), null];
        yield 'a finding an older line hid' => [$findings('one', 'has the type "[redacted]"'), $findings('two', 'has the type "[redacted]"'), null];
        yield 'an older line\'s hidden path under the same digest' => [$paths('protected_paths:one', 'bin/[redacted]'), $paths('protected_paths:one', 'bin/[redacted]'), ProtectedAskState::Approved];
        yield 'one hidden floor path in the place of another' => [[...$floor('one', 'permissions'), ...$hidden], [...$floor('two', 'permissions'), ...$hidden], null];
        yield 'one hidden finding in the place of another' => [[...$findings('one', 'has the type "[redacted]"'), ...$hidden], [...$findings('two', 'has the type "[redacted]"'), ...$hidden], null];
        yield 'the same floor under another digest' => [$floor('one', 'permissions'), $floor('two', 'permissions'), ProtectedAskState::Approved];
        yield 'another floor on the same path' => [$floor('one', 'permissions'), $floor('two', 'permissions', 'approval_system'), null];
        yield 'another reason of the same package' => [$findings('one', 'ships binaries'), $findings('two', 'ships binaries', 'is a Composer plugin'), null];
        yield 'another kind of decision' => [$paths('protected_paths:one', 'bin/check'), $findings('two', 'ships binaries'), null];
    }

    public function testAnApprovalOfAMergeThatShowsLessCoversNoHeadThatShowsMore(): void
    {
        $wide = ['decision' => 'protected_paths:one', 'paths' => [['path' => 'bin/check'], ['path' => 'bin/probe']]];
        $narrow = ['decision' => 'protected_paths:two', 'paths' => [['path' => 'bin/check']]];

        $heads = $this->after([
            self::showsIn('a', $wide),
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            self::showsIn('b', $narrow, 'a'),
            self::approved('b', '10:00:00'),
            self::showsIn('c', $wide),
        ]);

        self::assertSame([ProtectedAskState::Approved, ProtectedAskState::Open], [$heads->protectedAskStateAt('widget', self::FIX, 'b'), $heads->protectedAskStateAt('widget', self::FIX, 'c')]);
    }

    // Head k and the approved head change different things in the same package, and a merge of each shows the same content, because main took over what they differ in.
    /**
     * @param list<array{LedgerEventKind, array<string, mixed>}> $approved
     */
    #[DataProvider('approvalsThatMissAHead')]
    public function testAnApprovalNeverReachesAHeadThatOnlySharesItsNameOrADigestWithAMerge(array $approved, ?ProtectedAskState $before): void
    {
        $changed = self::showsIn('k', self::packages('other', 'acme/tool'));
        $listed = new ListedHead('widget', self::FIX, 'k');
        $answers = static fn (WatchedHeads $heads): array => [$heads->isDependencyChangeApproved($listed), $heads->protectedAskStateAt('widget', self::FIX, 'k'), $heads->protectedAskAt('widget', self::FIX, 'k')?->state, $heads->areOwnerDecisionsSettledAt($listed), $heads->isSentBackSinceTheQuestion($listed)];
        $lines = [...$approved, $changed];
        $asked = $before instanceof ProtectedAskState ? $lines : [...$lines, [LedgerEventKind::OwnerAsked, ['head' => 'k', 'decision' => 'dependency_change:other']]];

        self::assertSame([false, $before, $before, $before instanceof ProtectedAskState, false], $answers($this->after($lines)));
        self::assertSame([false, ProtectedAskState::Open, ProtectedAskState::Open, true, false], $answers($this->after($asked)));
        self::assertSame([true, ProtectedAskState::Approved, ProtectedAskState::Approved, true, false], $answers($this->after([...$asked, self::approved('k', '12:00:00')])));
    }

    /**
     * @return iterable<string, array{list<array{LedgerEventKind, array<string, mixed>}>, ?ProtectedAskState}>
     */
    public static function approvalsThatMissAHead(): iterable
    {
        $shows = static fn (string $head, string $digest, ?string $mergeOf = null): array => self::showsIn($head, self::packages($digest, 'acme/tool'), $mergeOf);
        $asked = static fn (string $head, string $digest): array => [LedgerEventKind::OwnerAsked, ['head' => $head, 'decision' => 'dependency_change:'.$digest]];
        $approvedA = self::approved('a', '10:00:00');

        yield 'the approved head and this one each have a merge that shows the same' => [[$shows('a', 'one'), $asked('a', 'one'), $approvedA, $shows('b', 'two', 'a'), $shows('k', 'other'), $shows('l', 'two', 'k')], null];
        yield 'the approved head itself shows what a merge of this one shows' => [[$shows('a', 'two'), $asked('a', 'two'), $approvedA, $shows('k', 'other'), $shows('l', 'two', 'k')], null];
        yield 'only the merge of this one is approved, and the question was about the merge' => [[$shows('k', 'other'), $shows('l', 'two', 'k'), $asked('l', 'two'), self::approved('l', '10:00:00')], null];
        // The question on this head is still to be answered there, because the owner only saw what the merge left of the change.
        yield 'only the merge of this one is approved, and the question was about this one' => [[$shows('k', 'other'), $asked('k', 'other'), $shows('l', 'two', 'k'), self::approved('l', '10:00:00')], ProtectedAskState::Open];
    }

    // Head r is a push of its own, because what it shows is then the only thing that ties it to merge b; head d merges main a second time.
    #[TestWith(['b', true])]
    #[TestWith(['d', true])]
    #[TestWith(['s', true])]
    #[TestWith(['r', false])]
    public function testAnApprovalGoesToEveryMergeOfTheApprovedHeadAndToNoOtherPushThatShowsWhatAMergeShows(string $head, bool $approved): void
    {
        $shows = static fn (string $shown, string $digest, ?string $mergeOf = null): array => self::showsIn($shown, self::packages($digest, 'acme/tool'), $mergeOf);
        $heads = $this->after([
            $shows('a', 'one'),
            [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:one']],
            self::approved('a', '10:00:00'),
            $shows('s', 'one'),
            $shows('b', 'two', 'a'),
            $shows('d', 'three', 'b'),
            $shows('r', 'two'),
        ]);

        self::assertSame([$approved, $approved ? ProtectedAskState::Approved : null], [$heads->isDependencyChangeApproved(new ListedHead('widget', self::FIX, $head)), $heads->protectedAskStateAt('widget', self::FIX, $head)]);
    }

    // The merged head shows a new path beside it, so it keeps no approval as a whole and gets a question about that path alone.
    public function testAMergeThatShowsAnotherDecisionTooKeepsTheApprovalOfTheOneItLeftAlone(): void
    {
        $path = ['decision' => 'protected_paths:new', 'paths' => [['path' => 'bin/check']]];
        $heads = $this->after([
            self::showsIn('a', self::packages('one', 'acme/tool')),
            [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:one']],
            self::approved('a', '10:00:00'),
            [LedgerEventKind::OwnerDecisionsShown, ['head' => 'b', 'decisions' => [self::packages('two', 'acme/tool'), $path], 'clean_merge_of' => 'a']],
        ]);
        $listed = new ListedHead('widget', self::FIX, 'b');

        self::assertTrue($heads->isDependencyChangeApproved($listed));
        self::assertSame([true, false], [$heads->isOwnerDecisionAsked($listed, 'dependency_change:two'), $heads->isOwnerDecisionAsked($listed, 'protected_paths:new')]);
    }

    // A send-back counts under the shared name, so it holds also where an approval no longer goes.
    public function testASendBackOfAMergeStillEndsTheApprovalOfAnotherHeadThatSharesItsName(): void
    {
        $shows = static fn (string $head, string $digest, ?string $mergeOf = null): array => self::showsIn($head, self::packages($digest, 'acme/tool'), $mergeOf);
        $heads = $this->after([
            $shows('a', 'one'),
            [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:one']],
            self::approved('a', '10:00:00'),
            $shows('b', 'two', 'a'),
            $shows('k', 'other'),
            $shows('l', 'two', 'k'),
            self::sentBack('l', '11:00:00'),
        ]);

        foreach (['a', 'b'] as $head) {
            self::assertFalse($heads->isDependencyChangeApproved(new ListedHead('widget', self::FIX, $head)));
        }
    }

    public function testAnApprovalOfAHiddenPathCoversNoHeadWithAnotherPathThatReadsAlike(): void
    {
        $hidden = static fn (string $decision): array => ['decision' => $decision, 'paths' => [['path' => 'bin/[redacted]']], 'hidden' => true];

        $heads = $this->after([
            self::showsIn('a', $hidden('protected_paths:one')),
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            self::showsIn('b', $hidden('protected_paths:two'), 'a'),
            self::approved('b', '10:00:00'),
            self::showsIn('c', $hidden('protected_paths:one')),
        ]);

        self::assertSame([ProtectedAskState::Approved, ProtectedAskState::Open], [$heads->protectedAskStateAt('widget', self::FIX, 'b'), $heads->protectedAskStateAt('widget', self::FIX, 'c')]);
        self::assertFalse($heads->isOwnerDecisionAsked(new ListedHead('widget', self::FIX, 'b'), 'protected_paths:two'));
    }

    // On head c, which only merges main into an approved head, and about a dependency change, because landing reads the approval of one by another method, which must give the same answer.
    /**
     * @param list<array{LedgerEventKind, array<string, mixed>}> $lines
     */
    #[DataProvider('answersNewerThanAKeptApproval')]
    public function testACleanMergeKeepsAnApprovalOnlyWhileNoNewerAnswerOnTheSameChangeEndsIt(array $lines, bool $kept): void
    {
        $heads = $this->after($lines);
        $listed = new ListedHead('widget', self::FIX, 'c');

        self::assertSame(
            [$kept, $kept, $kept],
            [ProtectedAskState::Approved === $heads->protectedAskStateAt('widget', self::FIX, 'c'), $heads->isDependencyChangeApproved($listed), $heads->areOwnerDecisionsSettledAt($listed)],
        );
    }

    /**
     * @return iterable<string, array{list<array{LedgerEventKind, array<string, mixed>}>, bool}>
     */
    public static function answersNewerThanAKeptApproval(): iterable
    {
        $a = self::showsIn('a', self::packages('one', 'acme/tool', 'acme/probe'));
        $approved = [$a, self::approved('a', '10:00:00')];

        foreach (['less' => ['acme/tool'], 'the same' => ['acme/tool', 'acme/probe']] as $what => $packages) {
            $b = self::showsIn('b', self::packages('two', ...$packages), 'a');
            $c = self::showsIn('c', self::packages('three', ...$packages), 'a');
            $afterB = self::showsIn('c', self::packages('three', ...$packages), 'b');

            yield $what.', with no newer answer' => [[...$approved, $b, $c], true];
            yield $what.', the merged head approved and the approval withdrawn' => [[...$approved, $c, self::approved('c', '11:00:00'), self::voided('c', '11:00:00')], false];
            yield $what.', a void older than the approval' => [[...$approved, $c, self::voided('c', '09:59:59')], true];
            yield $what.', a void in the second of the approval' => [[...$approved, $c, self::voided('c', '10:00:00')], false];
            yield $what.', the earlier head approved again after the void' => [[...$approved, $c, self::voided('c', '11:00:00'), self::approved('a', '12:00:00')], true];
            yield $what.', another merge of the same head sent back' => [[...$approved, $b, self::sentBack('b', '11:00:00'), $c], false];
            yield $what.', sent back before the approval' => [[$a, $b, self::sentBack('b', '09:00:00'), self::approved('a', '10:00:00'), $c], true];
            yield $what.', a void on another merge of the same head' => [[...$approved, $b, self::voided('b', '11:00:00'), $c], false];
            yield $what.', a void on a merge between the two' => [[...$approved, $b, self::approved('b', '11:00:00'), self::voided('b', '11:00:00'), $afterB], false];
            yield $what.', a send-back of a merge between the two' => [[...$approved, $b, self::sentBack('b', '11:00:00'), $afterB], false];
            yield $what.', a send-back of a head nobody read' => [[...$approved, $c, self::sentBack('unread', '11:00:00')], false];
        }

        $narrow = self::showsIn('b', self::packages('two', 'acme/tool'), 'a');
        yield 'less, a send-back that an approval of its own head lifted' => [[...$approved, $narrow, self::sentBack('b', '11:00:00'), self::approved('b', '12:00:00'), self::showsIn('c', self::packages('three', 'acme/tool'), 'a')], true];
        yield 'more than the merge that was sent back and then approved' => [[...$approved, $narrow, self::sentBack('b', '11:00:00'), self::approved('b', '12:00:00'), self::showsIn('c', self::packages('three', 'acme/tool', 'acme/probe'), 'a')], false];
        yield 'a part of what another merge showed when it was sent back' => [[...$approved, self::showsIn('b', self::packages('two', 'acme/tool', 'acme/probe'), 'a'), self::sentBack('b', '11:00:00'), self::showsIn('c', self::packages('three', 'acme/tool'), 'a')], false];
        yield 'another part than the merge that was sent back' => [[...$approved, $narrow, self::sentBack('b', '11:00:00'), self::showsIn('c', self::packages('three', 'acme/probe'), 'a')], true];
        yield 'another merge that hides a name sent back' => [[...$approved, self::showsIn('b', self::packages('two', 'acme/[redacted]'), 'a'), self::sentBack('b', '11:00:00'), self::showsIn('c', self::packages('three', 'acme/tool'), 'a')], false];
        yield 'an older release\'s approval without its time, and a void' => [[$a, [LedgerEventKind::OwnerAsked, ['round' => 'r']], [LedgerEventKind::OwnerApprovedHead, ['round' => 'r']], self::showsIn('c', self::packages('three', 'acme/tool'), 'a'), self::voided('c', '11:00:00')], false];
        yield 'an older release\'s approval without its time, and no newer answer' => [[$a, [LedgerEventKind::OwnerAsked, ['round' => 'r']], [LedgerEventKind::OwnerApprovedHead, ['round' => 'r']], self::showsIn('c', self::packages('three', 'acme/tool'), 'a')], true];
    }

    // Each step as the ledger grows, because a head whose approval ended must get a question of its own and wait on it, and never wait in silence on the one the owner already answered.
    /**
     * @param list<array{LedgerEventKind, array<string, mixed>}> $ending
     */
    #[DataProvider('endingsOfAKeptApproval')]
    public function testAHeadWhoseKeptApprovalEndedWaitsOnAQuestionTheOwnerCanStillAnswer(array $ending): void
    {
        $lines = [
            self::showsIn('a', self::packages('one', 'acme/tool', 'acme/probe')),
            [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:one']],
            self::approved('a', '10:00:00'),
            ...$ending,
        ];
        $asked = [...$lines, [LedgerEventKind::OwnerAsked, ['head' => 'c', 'decision' => 'dependency_change:three']]];
        $states = static fn (WatchedHeads $heads): array => [$heads->protectedAskStateAt('widget', self::FIX, 'c'), $heads->protectedAskAt('widget', self::FIX, 'c')?->state, $heads->areOwnerDecisionsSettledAt(new ListedHead('widget', self::FIX, 'c'))];

        self::assertSame([null, null, false], $states($this->after($lines)));
        self::assertSame([ProtectedAskState::Open, ProtectedAskState::Open, true], $states($this->after($asked)));
        self::assertSame([ProtectedAskState::Approved, ProtectedAskState::Approved, true], $states($this->after([...$asked, self::approved('c', '12:00:00')])));
    }

    /**
     * @return iterable<string, array{list<array{LedgerEventKind, array<string, mixed>}>}>
     */
    public static function endingsOfAKeptApproval(): iterable
    {
        $merged = self::showsIn('c', self::packages('three', 'acme/tool'), 'a');

        yield 'approved on the merged head and withdrawn there' => [[$merged, self::approved('c', '11:00:00'), self::voided('c', '11:00:00')]];
        yield 'sent back on the merged head before main was merged into the earlier one again' => [[self::showsIn('b', self::packages('two', 'acme/tool'), 'a'), self::sentBack('b', '11:00:00'), $merged]];
    }

    // On head c, which shows the whole approved change again while another merge of the same head showed a part of it. The change keeps its name there, so the approval could come back through that name.
    /**
     * @param list<array{LedgerEventKind, array<string, mixed>}> $later
     * @param array{?ProtectedAskState, bool, bool}              $expected
     */
    #[DataProvider('answersOnAMergeThatShowsAPart')]
    public function testAnApprovalEndedOnAMergeThatShowsAPartDoesNotComeBackThroughTheNameOfTheWholeChange(array $later, array $expected): void
    {
        $heads = $this->after([
            self::showsIn('a', self::packages('one', 'acme/tool', 'acme/probe')),
            [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:one']],
            self::approved('a', '10:00:00'),
            self::showsIn('b', self::packages('two', 'acme/tool'), 'a'),
            ...$later,
        ]);
        $listed = new ListedHead('widget', self::FIX, 'c');

        self::assertSame($expected, [$heads->protectedAskStateAt('widget', self::FIX, 'c'), $heads->isDependencyChangeApproved($listed), $heads->isSentBackSinceTheQuestion($listed)]);
    }

    /**
     * @return iterable<string, array{list<array{LedgerEventKind, array<string, mixed>}>, array{?ProtectedAskState, bool, bool}}>
     */
    public static function answersOnAMergeThatShowsAPart(): iterable
    {
        $whole = self::showsIn('c', self::packages('three', 'acme/tool', 'acme/probe'), 'a');

        yield 'no newer answer' => [[$whole], [ProtectedAskState::Approved, true, false]];
        // Sent back after the question, so the owner is asked once more.
        yield 'sent back' => [[self::sentBack('b', '11:00:00'), $whole], [ProtectedAskState::Open, false, true]];
        // The question still stands, because a withdrawn approval is no answer to it.
        yield 'approved and withdrawn' => [[self::approved('b', '11:00:00'), self::voided('b', '11:00:00'), $whole], [ProtectedAskState::Open, false, false]];
        yield 'sent back before the approval' => [[self::sentBack('b', '09:00:00'), $whole], [ProtectedAskState::Approved, true, false]];
        yield 'sent back, and the whole change approved after it' => [[self::sentBack('b', '11:00:00'), $whole, self::approved('a', '12:00:00')], [ProtectedAskState::Approved, true, false]];
        yield 'sent back, and the head itself approved after it' => [[self::sentBack('b', '11:00:00'), $whole, self::approved('c', '12:00:00')], [ProtectedAskState::Approved, true, false]];
    }

    // On head a itself after the branch was moved back to it, because the owner's word on the merge is about a part of what they had approved there.
    /**
     * @param array{LedgerEventKind, array<string, mixed>} $ending
     */
    #[DataProvider('endingsOnAMergeThatShowsAPart')]
    public function testAnApprovedHeadListedAgainWaitsAfterItsApprovalEndedOnAMergeThatShowsAPart(array $ending, bool $isAskedAnew): void
    {
        $lines = [
            self::showsIn('a', self::packages('one', 'acme/tool', 'acme/probe')),
            [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:one']],
            self::approved('a', '10:00:00'),
            self::showsIn('b', self::packages('two', 'acme/tool'), 'a'),
            $ending,
        ];
        $listed = new ListedHead('widget', self::FIX, 'a');
        $states = static fn (WatchedHeads $heads): array => [$heads->protectedAskStateAt('widget', self::FIX, 'a'), $heads->protectedAskAt('widget', self::FIX, 'a')?->state, $heads->isDependencyChangeApproved($listed), $heads->isSentBackSinceTheQuestion($listed)];

        self::assertSame([ProtectedAskState::Open, ProtectedAskState::Open, false, $isAskedAnew], $states($this->after($lines)));
        self::assertSame([ProtectedAskState::Approved, ProtectedAskState::Approved, true, false], $states($this->after([...$lines, self::approved('a', '12:00:00')])));
    }

    /**
     * @return iterable<string, array{array{LedgerEventKind, array<string, mixed>}, bool}>
     */
    public static function endingsOnAMergeThatShowsAPart(): iterable
    {
        // The send-back settled the question, so the owner gets a new request; after a withdrawal they can still answer the old one.
        yield 'sent back' => [self::sentBack('b', '11:00:00'), true];
        yield 'withdrawn' => [self::voided('b', '11:00:00'), false];
    }

    // Head b merges main into a rework and head c merges it into the approved head, so the two share no head under them, only the decision both of those show.
    /**
     * @param array{LedgerEventKind, array<string, mixed>} $ending
     */
    #[DataProvider('endingsOnAMergeIntoARework')]
    public function testAnAnswerOnAMergeIntoAReworkThatKeptTheDecisionEndsTheApprovalOfTheEarlierHead(array $ending): void
    {
        $whole = self::packages('one', 'acme/tool', 'acme/probe');
        $before = [self::showsIn('a', $whole), [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:one']], self::approved('a', '10:00:00'), self::showsIn('rework', $whole)];
        $after = [self::showsIn('b', self::packages('two', 'acme/tool'), 'rework'), $ending, self::showsIn('c', self::packages('three', 'acme/tool'), 'a')];
        $listed = new ListedHead('widget', self::FIX, 'c');

        $heads = $this->after([...$before, ...$after]);

        self::assertSame([null, false], [$heads->protectedAskStateAt('widget', self::FIX, 'c'), $heads->isDependencyChangeApproved($listed)]);
        self::assertContains('b', array_column($heads->otherHeadsSharingItsDecisions($listed) ?? [], 'head'));
        self::assertSame(ProtectedAskState::Open, $heads->protectedAskStateAt('widget', self::FIX, 'a'));
    }

    /**
     * @return iterable<string, array{array{LedgerEventKind, array<string, mixed>}}>
     */
    public static function endingsOnAMergeIntoARework(): iterable
    {
        yield 'sent back' => [self::sentBack('b', '11:00:00')];
        yield 'withdrawn' => [self::voided('b', '11:00:00')];
    }

    public function testAnAnswerOnAMergeIntoAReworkWithAnotherDecisionLeavesTheApprovalStanding(): void
    {
        $heads = $this->after([
            self::showsIn('a', self::packages('one', 'acme/tool', 'acme/probe')),
            self::approved('a', '10:00:00'),
            self::showsIn('rework', self::packages('other', 'acme/tool', 'acme/more')),
            self::showsIn('b', self::packages('two', 'acme/tool'), 'rework'),
            self::sentBack('b', '11:00:00'),
            self::showsIn('c', self::packages('three', 'acme/tool'), 'a'),
        ]);

        self::assertSame(ProtectedAskState::Approved, $heads->protectedAskStateAt('widget', self::FIX, 'c'));
    }

    // Head c is a push of its own and no merge, so it takes the approval over by the name of the change alone.
    public function testAPushThatShowsTheWholeChangeAgainTakesNoApprovalOverASendBackOfAPart(): void
    {
        $heads = $this->after([
            self::showsIn('a', self::packages('one', 'acme/tool', 'acme/probe')),
            [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:one']],
            self::approved('a', '10:00:00'),
            self::showsIn('b', self::packages('two', 'acme/tool'), 'a'),
            self::sentBack('b', '11:00:00'),
            self::showsIn('c', self::packages('one', 'acme/tool', 'acme/probe')),
        ]);

        self::assertSame(ProtectedAskState::Open, $heads->protectedAskStateAt('widget', self::FIX, 'c'));
        self::assertFalse($heads->isDependencyChangeApproved(new ListedHead('widget', self::FIX, 'c')));
        self::assertSame(['a', 'b'], array_column($heads->otherHeadsSharingItsDecisions(new ListedHead('widget', self::FIX, 'c')) ?? [], 'head'));
    }

    // By each decision alone, because the send-back says nothing about the protected path, whose approval is the older one.
    public function testASendBackOfAPartEndsNoApprovalOfAnotherDecisionOfTheSameHead(): void
    {
        $path = ['decision' => 'protected_paths:one', 'paths' => [['path' => 'bin/check']]];

        $heads = $this->after([
            self::showsIn('path', $path),
            [LedgerEventKind::OwnerAsked, ['head' => 'path', 'decision' => 'protected_paths:one']],
            self::approved('path', '10:00:00'),
            [LedgerEventKind::OwnerDecisionsShown, ['decisions' => [$path, self::packages('one', 'acme/tool', 'acme/probe')]]],
            [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:one']],
            self::showsIn('b', self::packages('two', 'acme/tool'), 'a'),
            self::sentBack('b', '11:00:00'),
            self::showsIn('packages', self::packages('one', 'acme/tool', 'acme/probe')),
            self::approved('packages', '12:00:00'),
            [LedgerEventKind::OwnerDecisionsShown, ['head' => 'c', 'decisions' => [$path, self::packages('three', 'acme/tool', 'acme/probe')], 'clean_merge_of' => 'a']],
        ]);

        self::assertSame(ProtectedAskState::Approved, $heads->protectedAskStateAt('widget', self::FIX, 'c'));
        self::assertTrue($heads->isDependencyChangeApproved(new ListedHead('widget', self::FIX, 'c')));
    }

    // Head d shows less again, so it must not stand behind the question about the whole change, which the send-back already settled.
    public function testAMergeThatShowsLessAfterASendBackOfAPartNeedsAQuestionOfItsOwn(): void
    {
        $heads = $this->after([
            self::showsIn('a', self::packages('one', 'acme/tool', 'acme/probe')),
            [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:one']],
            self::approved('a', '10:00:00'),
            self::showsIn('b', self::packages('two', 'acme/tool'), 'a'),
            self::sentBack('b', '11:00:00'),
            self::showsIn('c', self::packages('three', 'acme/tool', 'acme/probe'), 'a'),
            self::showsIn('d', self::packages('four', 'acme/tool'), 'c'),
        ]);

        self::assertNotInstanceOf(ProtectedAskState::class, $heads->protectedAskStateAt('widget', self::FIX, 'd'));
        self::assertFalse($heads->areOwnerDecisionsSettledAt(new ListedHead('widget', self::FIX, 'd')));
    }

    // The earlier head's request at the end was answered twice, so the new merge must not stand behind it.
    public function testAMergeAfterASendBackOfTheSameChangeDoesNotWaitOnTheAnsweredRequest(): void
    {
        $heads = $this->after([
            self::showsIn('a', self::packages('one', 'acme/tool')),
            [LedgerEventKind::OwnerAsked, ['round' => 'r']],
            self::approved('a', '10:00:00'),
            self::showsIn('b', self::packages('two', 'acme/tool'), 'a'),
            self::sentBack('b', '11:00:00'),
            self::showsIn('c', self::packages('three', 'acme/tool'), 'a'),
        ]);

        self::assertNotInstanceOf(ProtectedAsk::class, $heads->protectedAskAt('widget', self::FIX, 'c'));
        self::assertFalse($heads->areOwnerDecisionsSettledAt(new ListedHead('widget', self::FIX, 'c')));
    }

    public function testTheForgeIsAskedAgainAboutEveryMergeWhoseAnswerCanEndAKeptApproval(): void
    {
        $heads = $this->after([
            self::showsIn('a', self::packages('one', 'acme/tool', 'acme/probe')),
            self::showsIn('b', self::packages('two', 'acme/tool'), 'a'),
            self::showsIn('c', self::packages('three', 'acme/tool'), 'a'),
            self::showsIn('d', self::packages('four', 'acme/probe'), 'a'),
            self::showsIn('e', self::packages('five', 'acme/tool')),
        ]);

        self::assertEqualsCanonicalizing(['a', 'b', 'd'], array_column($heads->otherHeadsSharingItsDecisions(new ListedHead('widget', self::FIX, 'c')) ?? [], 'head'));
        // Without a question too, because a request at the end leaves none and an answer on a merge ends that approval as well.
        self::assertSame(['b', 'c', 'd'], array_column($heads->otherHeadsSharingItsDecisions(new ListedHead('widget', self::FIX, 'a')) ?? [], 'head'));
        self::assertSame([], $heads->otherHeadsSharingItsDecisions(new ListedHead('widget', self::FIX, 'e')));
    }

    // No question on any head, because each was approved before the watcher read it, so only the shared decision leads from head a to the merge.
    public function testAnApprovedHeadListedAgainReadsTheAnswerOnAMergeIntoAReworkAlsoWithoutAQuestion(): void
    {
        $whole = self::packages('one', 'acme/tool', 'acme/probe');
        $lines = [self::showsIn('a', $whole), self::approved('a', '10:00:00'), self::showsIn('rework', $whole), self::approved('rework', '10:30:00'), self::showsIn('b', self::packages('two', 'acme/tool'), 'rework')];
        $listed = new ListedHead('widget', self::FIX, 'a');

        self::assertContains('b', array_column($this->after($lines)->otherHeadsSharingItsDecisions($listed) ?? [], 'head'));
        self::assertFalse($this->after([...$lines, self::sentBack('b', '11:00:00')])->isDependencyChangeApproved($listed));
    }

    // Long enough that a reading that looks at each earlier head twice would never end.
    public function testManyCleanMergesInARowWithoutAnAnswerAreReadOnceEach(): void
    {
        $shown = ['decision' => 'protected_paths:one', 'paths' => [['path' => 'bin/check']]];
        $merges = array_map(static fn (int $merge): array => self::showsIn('head-'.$merge, $shown, 'head-'.($merge - 1)), range(1, 60));

        $heads = $this->after([self::showsIn('head-0', $shown), ...$merges]);

        self::assertNotInstanceOf(ProtectedAsk::class, $heads->protectedAskAt('widget', self::FIX, 'head-60'));
        self::assertNotInstanceOf(ProtectedAskState::class, $heads->protectedAskStateAt('widget', self::FIX, 'head-60'));
    }

    public function testARequestAtTheEndIsStillTheOneThatWaitsAfterTwoCleanMerges(): void
    {
        $shown = ['decision' => 'protected_paths:one', 'paths' => [['path' => 'bin/check']]];

        $ask = $this->after([self::showsIn('a', $shown), [LedgerEventKind::OwnerAsked, ['round' => 'r']], self::showsIn('b', $shown, 'a'), self::showsIn('c', $shown, 'b')])->protectedAskAt('widget', self::FIX, 'c');

        self::assertSame(['r', ProtectedAskState::Open], [$ask?->round, $ask?->state]);
    }

    // On the request and not on the question, because the send-back settled that one.
    public function testARequestAtTheEndAfterASendBackStillWaitsAfterTwoCleanMerges(): void
    {
        $shown = self::packages('one', 'acme/tool');

        $ask = $this->after([
            self::showsIn('z', $shown),
            [LedgerEventKind::OwnerAsked, ['head' => 'z', 'decision' => 'dependency_change:one']],
            self::sentBack('z', '10:00:00'),
            self::showsIn('a', $shown),
            [LedgerEventKind::OwnerAsked, ['round' => 'r']],
            self::showsIn('b', $shown, 'a'),
            self::showsIn('c', $shown, 'b'),
        ])->protectedAskAt('widget', self::FIX, 'c');

        self::assertSame(['r', ProtectedAskState::Open], [$ask?->round, $ask?->state]);
    }

    /**
     * @param array<string, mixed> $decision
     *
     * @return array{LedgerEventKind, array<string, mixed>}
     */
    private static function showsIn(string $head, array $decision, ?string $cleanMergeOf = null): array
    {
        return [LedgerEventKind::OwnerDecisionsShown, ['head' => $head, 'decisions' => [$decision], ...null === $cleanMergeOf ? [] : ['clean_merge_of' => $cleanMergeOf]]];
    }

    /**
     * @return array{LedgerEventKind, array<string, mixed>}
     */
    private static function shows(string $head, string ...$decisions): array
    {
        return [LedgerEventKind::OwnerDecisionsShown, ['head' => $head, 'decisions' => array_map(static fn (string $decision): array => ['decision' => $decision], array_values($decisions))]];
    }

    /**
     * @return array{LedgerEventKind, array<string, mixed>}
     */
    private static function approved(string $head, string $time): array
    {
        return [LedgerEventKind::OwnerApprovedHead, ['head' => $head, 'decided_at' => '2026-12-20T'.$time.'+00:00']];
    }

    /**
     * @return array<string, mixed>
     */
    private static function packages(string $digest, string ...$packages): array
    {
        return ['decision' => 'dependency_change:'.$digest, 'findings' => array_map(static fn (string $package): array => ['subject' => $package, 'reason' => 'ships binaries'], array_values($packages))];
    }

    /**
     * @return array{LedgerEventKind, array<string, mixed>}
     */
    private static function voided(string $head, string $until): array
    {
        return [LedgerEventKind::OwnerApprovalsVoided, ['head' => $head, 'voided_until' => '2026-12-20T'.$until.'+00:00']];
    }

    /**
     * @return array{LedgerEventKind, array<string, mixed>}
     */
    private static function sentBack(string $head, string $time): array
    {
        return [LedgerEventKind::OwnerSentBackHead, ['head' => $head, 'decided_at' => '2026-12-20T'.$time.'+00:00']];
    }

    /**
     * @param list<array{LedgerEventKind, array<string, mixed>}> $lines
     */
    private function after(array $lines): WatchedHeads
    {
        $ledger = new DashboardLedger();
        foreach ($lines as [$kind, $fields]) {
            self::assertTrue($ledger->append(new LedgerEvent($kind, json_encode(['project' => 'widget', 'change' => self::FIX, 'head' => 'a', ...$fields], JSON_THROW_ON_ERROR)))->succeeded());
        }

        return new WatchedHeads($ledger);
    }
}
