<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\MarkedBlocker;
use Intakt\Core\Lanes\Contract\MarkedHeads;
use Intakt\Core\Lanes\Infrastructure\LedgerMarkedBlockers;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[CoversClass(LedgerMarkedBlockers::class)]
#[CoversClass(MarkedBlocker::class)]
#[CoversClass(MarkedHeads::class)]
#[UsesClass(ChangeAddress::class)]
final class LedgerMarkedBlockersTest extends TestCase
{
    private const string FIX = 'https://github.com/acme/widget/pull/4871';

    public function testEachMarkedHeadOfAPullRequestIsReadWithItsGreenTimeWhateverItsOrder(): void
    {
        $marks = new LedgerMarkedBlockers(new DashboardLedger(), new NullLogger());
        $marks->record($this->mark(self::FIX, 'a'));
        $marks->record($this->mark('https://github.com/acme/widget/pull/4872', 'c'));
        $marks->record($this->mark('https://github.com/Acme/Widget/pull/4871', 'b'));

        self::assertEquals([new MarkedHeads('widget', self::FIX, [$this->mark(self::FIX, 'a'), $this->mark('https://github.com/Acme/Widget/pull/4871', 'b')]), new MarkedHeads('widget', 'https://github.com/acme/widget/pull/4872', [$this->mark('https://github.com/acme/widget/pull/4872', 'c')])], $marks->headsOfEachChange());
    }

    public function testARowWithoutAReadableGreenTimeNamesNoBlocker(): void
    {
        $ledger = new DashboardLedger();
        self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::BlockerMarked, json_encode(['project' => 'widget', 'issue' => 4870, 'change' => self::FIX, 'head' => 'a', 'green_at' => 'soon'], JSON_THROW_ON_ERROR)))->succeeded());

        self::assertSame([], new LedgerMarkedBlockers($ledger, new NullLogger())->headsOfEachChange());
    }

    public function testARefusedAppendIsLoggedAndNeverThrown(): void
    {
        $log = new BufferingLogger();

        new LedgerMarkedBlockers(new InMemoryLedger(0), $log)->record($this->mark(self::FIX, 'a'));

        self::assertSame([['error', 'Could not record a marked blocker, so the stall check and the landing order do not see this head.']], array_map(static fn (mixed $line): array => is_array($line) ? [$line[0] ?? null, $line[1] ?? null] : [], $log->cleanLogs()));
    }

    private function mark(string $change, string $head): MarkedBlocker
    {
        return new MarkedBlocker('widget', 4870, $change, $head, new DateTimeImmutable('2026-12-11T09:40:00+00:00'));
    }
}
