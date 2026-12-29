<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\OutageNotice;
use Intakt\Core\Budget\Contract\OwnerNotices;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Dashboard\Domain\HandOverItem;
use Intakt\Core\Dashboard\Infrastructure\LedgerHandedOverTasks;
use Intakt\Core\Dashboard\Infrastructure\WaitingCount;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Maintainer\Contract\AdvisoryAlert;
use Intakt\Core\Maintainer\Contract\AdvisoryAlerts;
use Intakt\Core\Maintainer\Contract\StalledBlocker;
use Intakt\Core\Maintainer\Contract\StalledBlockers;
use Intakt\Core\Maintainer\Contract\StallHold;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Support\Log\LogRecords;
use Intakt\Tests\Support\Log\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[CoversClass(WaitingCount::class)]
#[UsesClass(StalledBlocker::class)]
#[UsesClass(StallHold::class)]
#[UsesClass(AdvisoryAlert::class)]
#[UsesClass(OutageNotice::class)]
#[UsesClass(Account::class)]
#[UsesClass(RecordingLogger::class)]
#[UsesClass(LogRecords::class)]
#[UsesClass(LedgerHandedOverTasks::class)]
#[UsesClass(HandOverItem::class)]
#[UsesClass(OutcomeCause::class)]
final class WaitingCountTest extends TestCase
{
    public function testItCountsTheNoticesStillInForce(): void
    {
        $notice = new OutageNotice(new Account(Provider::ClaudeCode, 'main'), new DateTimeImmutable('2026-11-01T08:00:00+00:00'), new DateTimeImmutable('2026-11-01T11:00:00+00:00'));
        $notices = self::createStub(OwnerNotices::class);
        $notices->method('stillRunningOldestFirst')->willReturn([$notice, $notice]);

        self::assertSame(2, new WaitingCount($notices, new NullLogger(), $this->handOvers(new DashboardLedger()), self::createStub(StalledBlockers::class), self::createStub(AdvisoryAlerts::class))->now());
    }

    public function testAnUnreadableNoticeStoreShowsNoCount(): void
    {
        $notices = self::createStub(OwnerNotices::class);
        $notices->method('stillRunningOldestFirst')->willThrowException(new RuntimeException('no such table'));

        self::assertSame(0, new WaitingCount($notices, new NullLogger(), $this->handOvers(new DashboardLedger()), self::createStub(StalledBlockers::class), self::createStub(AdvisoryAlerts::class))->now());
    }

    public function testItHandsOverTheNoticesStillInForceOldestFirst(): void
    {
        $notice = new OutageNotice(new Account(Provider::ClaudeCode, 'main'), new DateTimeImmutable('2026-11-01T08:00:00+00:00'), new DateTimeImmutable('2026-11-01T11:00:00+00:00'));
        $notices = self::createStub(OwnerNotices::class);
        $notices->method('stillRunningOldestFirst')->willReturn([$notice]);

        self::assertSame([$notice], new WaitingCount($notices, new NullLogger(), $this->handOvers(new DashboardLedger()), self::createStub(StalledBlockers::class), self::createStub(AdvisoryAlerts::class))->stillRunningOldestFirst());
    }

    public function testAnUnreadableNoticeStoreHandsOverNothingWaiting(): void
    {
        $notices = self::createStub(OwnerNotices::class);
        $notices->method('stillRunningOldestFirst')->willThrowException(new RuntimeException('no such table'));

        self::assertSame([], new WaitingCount($notices, new NullLogger(), $this->handOvers(new DashboardLedger()), self::createStub(StalledBlockers::class), self::createStub(AdvisoryAlerts::class))->stillRunningOldestFirst());
    }

    public function testAnUnreadableNoticeStoreLogsAWarning(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'intakt-waiting-count-');
        self::assertNotFalse($file);
        $records = new LogRecords($file);
        $notices = self::createStub(OwnerNotices::class);
        $notices->method('stillRunningOldestFirst')->willThrowException(new RuntimeException('no such table'));

        try {
            new WaitingCount($notices, new RecordingLogger($records), $this->handOvers(new DashboardLedger()), self::createStub(StalledBlockers::class), self::createStub(AdvisoryAlerts::class))->now();

            self::assertSame([['level' => 'warning', 'message' => 'The You item shows no count, because the owner notices could not be read.', 'traced' => true]], $records->all());
        } finally {
            $records->discard();
        }
    }

    public function testItCountsAHandedOverTaskBesideTheNotices(): void
    {
        $ledger = new DashboardLedger();
        $ledger->handOverTask('alpha', 7, 'review_cycles');

        self::assertSame(1, new WaitingCount(self::createStub(OwnerNotices::class), new NullLogger(), $this->handOvers($ledger), self::createStub(StalledBlockers::class), self::createStub(AdvisoryAlerts::class))->now());
    }

    public function testAnUnreadableLedgerCountsNoHandOverAndLogsAWarning(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'intakt-waiting-count-');
        self::assertNotFalse($file);
        $records = new LogRecords($file);
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKind')->willThrowException(new RuntimeException('no such table'));

        try {
            self::assertSame([], new WaitingCount(self::createStub(OwnerNotices::class), new RecordingLogger($records), $this->handOvers($ledger), self::createStub(StalledBlockers::class), self::createStub(AdvisoryAlerts::class))->handedOver());
            self::assertSame([['level' => 'warning', 'message' => 'The You item counts no hand-over, because the ledger could not be read.', 'traced' => true]], $records->all());
        } finally {
            $records->discard();
        }
    }

    public function testTheBadgeCountsAStalledBlocker(): void
    {
        $moment = new DateTimeImmutable('2026-12-11T10:10:00+00:00');
        $stalls = self::createStub(StalledBlockers::class);
        $stalls->method('standingOldestFirst')->willReturn([new StalledBlocker('alpha', 'https://github.com/acme/widget/pull/4871', 'a', StallHold::ofFinding('P2: Fix the guard.', 'F1'), $moment, $moment)]);

        self::assertSame(1, new WaitingCount(self::createStub(OwnerNotices::class), new NullLogger(), $this->handOvers(new DashboardLedger()), $stalls, self::createStub(AdvisoryAlerts::class))->now());
    }

    public function testAnUnreadableLedgerCountsNoStalledBlockerAndLogsAWarning(): void
    {
        $log = new BufferingLogger();
        $stalls = self::createStub(StalledBlockers::class);
        $stalls->method('standingOldestFirst')->willThrowException(new RuntimeException('no such table'));

        self::assertSame([], new WaitingCount(self::createStub(OwnerNotices::class), $log, $this->handOvers(new DashboardLedger()), $stalls, self::createStub(AdvisoryAlerts::class))->stalledBlockers());
        self::assertSame([['warning', 'The You item counts no stalled blocker, because the ledger could not be read.']], array_map(static fn (mixed $line): array => is_array($line) ? [$line[0] ?? null, $line[1] ?? null] : [], $log->cleanLogs()));
    }

    public function testTheBadgeCountsAFiledAdvisoryBlocker(): void
    {
        $alerts = self::createStub(AdvisoryAlerts::class);
        $alerts->method('standingOldestFirst')->willReturn([new AdvisoryAlert('alpha', 5, 'https://github.com/acme/widget/issues/5', new DateTimeImmutable('2026-12-11T10:10:00+00:00'))]);

        self::assertSame(1, new WaitingCount(self::createStub(OwnerNotices::class), new NullLogger(), $this->handOvers(new DashboardLedger()), self::createStub(StalledBlockers::class), $alerts)->now());
    }

    public function testAnUnreadableLedgerCountsNoAdvisoryBlockerAndLogsAWarning(): void
    {
        $log = new BufferingLogger();
        $alerts = self::createStub(AdvisoryAlerts::class);
        $alerts->method('standingOldestFirst')->willThrowException(new RuntimeException('no such table'));

        self::assertSame(0, new WaitingCount(self::createStub(OwnerNotices::class), $log, $this->handOvers(new DashboardLedger()), self::createStub(StalledBlockers::class), $alerts)->now());
        self::assertSame([['warning', 'The You item counts no advisory blocker, because the ledger could not be read.']], array_map(static fn (mixed $line): array => is_array($line) ? [$line[0] ?? null, $line[1] ?? null] : [], $log->cleanLogs()));
    }

    private function handOvers(Ledger $ledger): LedgerHandedOverTasks
    {
        return new LedgerHandedOverTasks($ledger);
    }
}
