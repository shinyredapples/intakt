<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WatchedHeads::class)]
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
        $ledger = new DashboardLedger();
        foreach ($lines as [$kind, $fields]) {
            self::assertTrue($ledger->append(new LedgerEvent($kind, json_encode(['project' => 'widget', 'change' => self::FIX, 'head' => 'a', ...$fields], JSON_THROW_ON_ERROR)))->succeeded());
        }

        self::assertSame($pending, new WatchedHeads($ledger)->isCiPendingOn(new ListedHead('widget', self::FIX, 'a')));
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
}
