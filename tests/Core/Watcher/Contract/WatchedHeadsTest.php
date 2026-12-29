<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\NewestCi;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\DecisionAnswers;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WatchedHeads::class)]
#[CoversClass(DecisionAnswers::class)]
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
        $sentBackB = $on(LedgerEventKind::OwnerSentBackHead, 'b', '11:00:00');

        yield 'an approval of a third head after the send-back' => [[$sentBackB, $on(LedgerEventKind::OwnerApprovedHead, 'c', '12:00:00')], ProtectedAskState::Approved];
        yield 'an approval of a third head in the second of the send-back' => [[$sentBackB, $on(LedgerEventKind::OwnerApprovedHead, 'c', '11:00:00')], ProtectedAskState::Open];
        yield 'an approval of a third head before the send-back' => [[$on(LedgerEventKind::OwnerApprovedHead, 'c', '10:30:00'), $sentBackB], ProtectedAskState::Open];
        yield 'an approval of a third head the forge voided' => [[$sentBackB, $on(LedgerEventKind::OwnerApprovedHead, 'c', '12:00:00'), [LedgerEventKind::OwnerApprovalsVoided, ['head' => 'c', 'voided_until' => '2026-12-20T12:00:00+00:00']]], ProtectedAskState::Open];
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
        $shows = static fn (string $head, string ...$decisions): array => [LedgerEventKind::OwnerDecisionsShown, ['head' => $head, 'decisions' => array_map(static fn (string $decision): array => ['decision' => $decision], $decisions)]];
        $heads = $this->after([
            $shows('a', 'protected_paths:one', 'dependency_change:two'),
            [LedgerEventKind::OwnerAsked, ['decision' => 'protected_paths:one']],
            [LedgerEventKind::OwnerAsked, ['decision' => 'dependency_change:two']],
            $shows('b', 'protected_paths:one', 'dependency_change:two'),
            $shows('c', 'protected_paths:one'),
            [LedgerEventKind::OwnerApprovedHead, ['decided_at' => '2026-12-20T10:00:00+00:00']],
            [LedgerEventKind::OwnerSentBackHead, ['head' => 'b', 'decided_at' => '2026-12-20T11:00:00+00:00']],
            [LedgerEventKind::OwnerApprovedHead, ['head' => 'c', 'decided_at' => '2026-12-20T12:00:00+00:00']],
        ]);

        self::assertSame(ProtectedAskState::Open, $heads->protectedAskStateAt('widget', self::FIX, 'a'));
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
