<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Maintainer\Contract\StalledBlocker;
use Intakt\Core\Maintainer\Infrastructure\LedgerStalledBlockers;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[CoversClass(LedgerStalledBlockers::class)]
#[CoversClass(StalledBlocker::class)]
#[UsesClass(ChangeAddress::class)]
final class LedgerStalledBlockersTest extends TestCase
{
    private const string FIX = 'https://github.com/acme/widget/pull/4871';
    private const string OTHER = 'https://github.com/acme/widget/pull/4872';

    public function testAStallStandsUntilItEndsAndKeepsItsFindingLinkAndMoments(): void
    {
        $stalls = new LedgerStalledBlockers(new DashboardLedger(), new NullLogger());
        self::assertTrue($stalls->raise($this->stalled(self::FIX, 'P2: Fix the guard.')));
        self::assertTrue($stalls->raise($this->stalled(self::OTHER, 'P1: Close the hole.')));
        self::assertEquals([$this->stalled(self::FIX, 'P2: Fix the guard.'), $this->stalled(self::OTHER, 'P1: Close the hole.')], $stalls->standingOldestFirst());

        self::assertTrue($stalls->end($this->stalled('https://github.com/Acme/Widget/pull/4871', 'P2: Fix the guard.')));

        self::assertEquals([$this->stalled(self::OTHER, 'P1: Close the hole.')], $stalls->standingOldestFirst());
    }

    public function testAStallRaisedWithAnotherFindingStandsOnceWithTheNewOne(): void
    {
        $stalls = new LedgerStalledBlockers(new DashboardLedger(), new NullLogger());
        self::assertTrue($stalls->raise($this->stalled(self::FIX, 'P2: Fix the guard.')));

        self::assertTrue($stalls->raise($this->stalled(self::FIX, 'P1: Close the hole.')));

        self::assertEquals([$this->stalled(self::FIX, 'P1: Close the hole.')], $stalls->standingOldestFirst());
    }

    public function testARowWithoutAReadableMomentShowsNoStall(): void
    {
        $ledger = new DashboardLedger();
        self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::BlockerStalled, json_encode(['project' => 'alpha', 'change' => self::FIX, 'head' => 'a', 'finding' => 'P2: Fix the guard.', 'finding_id' => 'F1', 'green_at' => 'soon', 'since' => '2026-12-11T10:10:00+00:00'], JSON_THROW_ON_ERROR)))->succeeded());

        self::assertSame([], new LedgerStalledBlockers($ledger, new NullLogger())->standingOldestFirst());
    }

    public function testARefusedLineIsLoggedAndAnsweredWithFalse(): void
    {
        $log = new BufferingLogger();

        self::assertFalse(new LedgerStalledBlockers(new InMemoryLedger(0), $log)->raise($this->stalled(self::FIX, 'P2: Fix the guard.')));

        self::assertSame([['error', 'Could not record a change of a stalled blocker, so the next check tries it again.']], array_map(static fn (mixed $line): array => is_array($line) ? [$line[0] ?? null, $line[1] ?? null] : [], $log->cleanLogs()));
    }

    public function testAChangeThatIsNoPullRequestIsNamedByItsAddress(): void
    {
        self::assertSame(['#4871', 'feat/fix'], [$this->stalled(self::FIX, 'P2: Fix the guard.')->name(), $this->stalled('feat/fix', 'P2: Fix the guard.')->name()]);
    }

    private function stalled(string $change, string $finding): StalledBlocker
    {
        return new StalledBlocker('alpha', $change, 'a', $finding, 'F1', new DateTimeImmutable('2026-12-11T09:40:00+00:00'), new DateTimeImmutable('2026-12-11T10:10:00+00:00'));
    }
}
