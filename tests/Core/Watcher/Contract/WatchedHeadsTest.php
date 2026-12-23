<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Contract;

use DateTimeImmutable;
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
    private const string LATER = '2026-12-11T10:10:01+00:00';

    /**
     * @param list<array{LedgerEventKind, array<string, string>}> $lines
     */
    #[DataProvider('ciLines')]
    public function testCiRunsOnAHeadOnlyWhileItsNewestCiLineWaitsForItsNextRead(array $lines, bool $running): void
    {
        $ledger = new DashboardLedger();
        foreach ($lines as [$kind, $fields]) {
            self::assertTrue($ledger->append(new LedgerEvent($kind, json_encode(['project' => 'widget', 'change' => self::FIX, 'head' => 'a', ...$fields], JSON_THROW_ON_ERROR)))->succeeded());
        }

        self::assertSame($running, new WatchedHeads($ledger)->isCiRunningOn(new ListedHead('widget', self::FIX, 'a'), new DateTimeImmutable('2026-12-11T10:10:00Z')));
    }

    /**
     * @return iterable<string, array{list<array{LedgerEventKind, array<string, string>}>, bool}>
     */
    public static function ciLines(): iterable
    {
        $pending = [LedgerEventKind::HeadPending, ['read_again_at' => self::LATER]];

        yield 'no line' => [[], false];
        yield 'a pending line read again later' => [[$pending], true];
        yield 'a pending line whose next read is due' => [[[LedgerEventKind::HeadPending, ['read_again_at' => '2026-12-11T10:10:00+00:00']]], true];
        yield 'a due read that waits for the next tick' => [[[LedgerEventKind::HeadPending, ['read_again_at' => '2026-12-11T10:08:01+00:00']]], true];
        yield 'a pending line nobody read again for two minutes' => [[[LedgerEventKind::HeadPending, ['read_again_at' => '2026-12-11T10:08:00+00:00']]], false];
        yield 'a pending line without a readable time' => [[[LedgerEventKind::HeadPending, ['read_again_at' => 'soon']]], false];
        yield 'a wait for the head itself' => [[[LedgerEventKind::HeadPending, ['read_again_at' => self::LATER, 'cause' => 'head_not_fetched']]], false];
        yield 'a pending line of another head' => [[[LedgerEventKind::HeadPending, ['read_again_at' => self::LATER, 'head' => 'b']]], false];
        yield 'a red line after the pending one' => [[$pending, [LedgerEventKind::HeadRed, []]], false];
    }
}
