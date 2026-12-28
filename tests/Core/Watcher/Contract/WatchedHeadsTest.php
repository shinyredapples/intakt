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
