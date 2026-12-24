<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\UseCase\AuditMain;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Maintainer\Contract\AdvisoryAlert;
use Intakt\Core\Maintainer\Contract\AdvisoryAlertsChanged;
use Intakt\Core\Maintainer\Infrastructure\LedgerAdvisoryAlerts;
use Intakt\Core\Maintainer\UseCase\AuditMain\AdvisoryAlertsOfMain;
use Intakt\Plugin\Forge\Contract\AdvisoryBlockers;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Infrastructure\LedgerNotices;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Plugin\Notifier\ScriptedNotifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(AdvisoryAlertsOfMain::class)]
#[UsesClass(AdvisoryAlert::class)]
#[UsesClass(AdvisoryAlertsChanged::class)]
#[UsesClass(LedgerAdvisoryAlerts::class)]
#[UsesClass(LedgerNotices::class)]
#[UsesClass(Notice::class)]
#[UsesClass(WatchedRepositories::class)]
final class AdvisoryAlertsOfMainTest extends TestCase
{
    private DashboardLedger $ledger;
    private ScriptedNotifier $phone;
    private BufferingLogger $log;

    /** @var array<int, bool|RuntimeException> */
    private array $closed = [];
    private ?Closure $duringTheRead = null;

    // The issues that stand at each announcement, because a listener reads the ledger again and must find the change there.
    /** @var list<list<int>> */
    private array $standingWhenAnnounced = [];

    public function testAFiledBlockerPushesOneOwnerNoticeWithItsLink(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));

        $this->alerts()->raise('alpha', 5, self::createStub(LockInterface::class));
        $this->alerts()->raise('alpha', 5, self::createStub(LockInterface::class));

        self::assertEquals([new Notice(NoticeKind::Owner, 'alpha', '#5', 'advisory_blocker', 'Main of alpha has security advisories, and no build starts by itself. Blocker #5 waits for a repair: https://github.com/acme/widget/issues/5')], $this->phone->pushed);
    }

    // Only the filed line stands, because that is what a tick leaves when it dies between the record and the push.
    public function testANoticeLostAfterTheFilingWasRecordedIsPushedAtTheNextLook(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->closed = [5 => false];

        $this->alerts()->bringUpToDate('alpha', self::createStub(LockInterface::class));

        self::assertSame(['#5'], array_column($this->phone->pushed, 'item'));
    }

    public function testAClosedIssueEndsItsAlertWithoutANotice(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->closed = [5 => true];

        $this->alerts()->bringUpToDate('alpha', self::createStub(LockInterface::class));

        self::assertSame([[], []], [$this->standing()->standingOldestFirst(), $this->phone->pushed]);
    }

    public function testAnEndedAlertPushesNothingMore(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->ledger->closeAdvisoryBlocker('alpha', 5);

        $this->alerts()->raise('alpha', 5, self::createStub(LockInterface::class));

        self::assertSame([], $this->phone->pushed);
    }

    #[DataProvider('failedReads')]
    public function testAFailedReadKeepsItsAlertPushesNothingAndLeavesTheOthersChecked(RuntimeException $failure): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->ledger->fileAdvisoryBlocker('alpha', 6, new DateTimeImmutable('2026-10-28T11:10:00+00:00'));
        $this->closed = [5 => $failure, 6 => true];

        $this->alerts()->bringUpToDate('alpha', self::createStub(LockInterface::class));

        self::assertSame([5], array_column($this->standing()->standingOldestFirst(), 'issue'));
        self::assertSame([], $this->phone->pushed);
        self::assertSame(['The blocker issue #{issue} of {project} could not be read, so its alert stays until a later look.'], array_column($this->log->cleanLogs(), 1));
    }

    /**
     * @return iterable<string, array{RuntimeException}>
     */
    public static function failedReads(): iterable
    {
        yield 'a read that failed' => [new ForgeReadFailed('GitHub answered 502 to a read.')];
        yield 'a read refused by the rate limit' => [new ForgeRateLimited(new DateTimeImmutable('2026-10-28T12:00:00+00:00'))];
    }

    public function testALookAtOneProjectLeavesTheAlertsOfAnotherAlone(): void
    {
        $this->ledger->fileAdvisoryBlocker('beta', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->closed = [5 => true];

        $this->alerts()->bringUpToDate('alpha', self::createStub(LockInterface::class));

        self::assertCount(1, $this->standing()->standingOldestFirst());
    }

    // Forced at the renewal, because another tick that took the lock may have found the issue open again.
    public function testALostLockEndsNoAlert(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->closed = [5 => true];
        $lost = self::createStub(LockInterface::class);
        $lost->method('refresh')->willThrowException(new LockConflictedException());

        try {
            $this->alerts()->bringUpToDate('alpha', $lost);
            self::fail('A lost lock must stop the look.');
        } catch (LockConflictedException) {
        }

        self::assertNull($this->ledger->newestOfKind(LedgerEventKind::AdvisoryBlockerClosed));
    }

    // Forced during the read, because the tick that took the lock ends the alert while this one still holds the older answer.
    public function testATickThatLostItsLockWhileReadingPushesNothingForAnAlertEndedSince(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->closed = [5 => false];
        $this->duringTheRead = fn () => $this->ledger->closeAdvisoryBlocker('alpha', 5);
        $lost = self::createStub(LockInterface::class);
        $lost->method('refresh')->willThrowException(new LockConflictedException());

        try {
            $this->alerts()->bringUpToDate('alpha', $lost);
            self::fail('A lost lock must stop the look.');
        } catch (LockConflictedException) {
        }

        self::assertSame([], $this->phone->pushed);
    }

    public function testAFilingThatLostItsLockPushesNothing(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $lost = self::createStub(LockInterface::class);
        $lost->method('refresh')->willThrowException(new LockConflictedException());

        try {
            $this->alerts()->raise('alpha', 5, $lost);
            self::fail('A lost lock must stop the filing.');
        } catch (LockConflictedException) {
        }

        self::assertSame([], $this->phone->pushed);
    }

    public function testARaisedAlertIsAnnouncedOnceTheLedgerHoldsIt(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));

        $this->alerts()->raise('alpha', 5, self::createStub(LockInterface::class));

        self::assertSame([[5]], $this->standingWhenAnnounced);
    }

    public function testEachEndedAlertIsAnnouncedOnceTheLedgerHoldsItsEnd(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->ledger->fileAdvisoryBlocker('alpha', 6, new DateTimeImmutable('2026-10-28T11:10:00+00:00'));
        $this->closed = [5 => true, 6 => true];

        $this->alerts()->bringUpToDate('alpha', self::createStub(LockInterface::class));

        self::assertSame([[6], []], $this->standingWhenAnnounced);
    }

    public function testALookThatFindsTheIssueStillOpenAnnouncesNothing(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->closed = [5 => false];

        $this->alerts()->bringUpToDate('alpha', self::createStub(LockInterface::class));

        self::assertSame([], $this->standingWhenAnnounced);
    }

    public function testAnEndTheLedgerRefusesAnnouncesNothing(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $this->closed = [5 => true];
        $this->ledger->failNextAppend();

        $this->alerts()->bringUpToDate('alpha', self::createStub(LockInterface::class));

        self::assertSame([], $this->standingWhenAnnounced);
        self::assertSame(['Could not record that the alert of advisory blocker #{issue} of {project} ended, so the next look tries it again.'], array_column($this->log->cleanLogs(), 1));
    }

    // Forced at the renewal, because a later look at the same failure raises nothing, so an open page would miss the card.
    public function testAFilingThatLostItsLockStillAnnouncesTheRecordedAlert(): void
    {
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:00:00+00:00'));
        $lost = self::createStub(LockInterface::class);
        $lost->method('refresh')->willThrowException(new LockConflictedException());

        try {
            $this->alerts()->raise('alpha', 5, $lost);
            self::fail('A lost lock must stop the filing.');
        } catch (LockConflictedException) {
        }

        self::assertSame([[5]], $this->standingWhenAnnounced);
    }

    protected function setUp(): void
    {
        $this->ledger = new DashboardLedger();
        $this->phone = new ScriptedNotifier();
        $this->log = new BufferingLogger();
    }

    private function alerts(): AdvisoryAlertsOfMain
    {
        $forge = self::createStub(AdvisoryBlockers::class);
        $forge->method('isClosed')->willReturnCallback(function (string $project, int $issue): bool {
            $answer = $this->closed[$issue];
            $this->duringTheRead?->__invoke();

            return $answer instanceof RuntimeException ? throw $answer : $answer;
        });

        $events = new EventDispatcher();
        $events->addListener(AdvisoryAlertsChanged::class, function (): void {
            $this->standingWhenAnnounced[] = array_column($this->standing()->standingOldestFirst(), 'issue');
        });

        return new AdvisoryAlertsOfMain($this->standing(), $forge, new LedgerNotices($this->ledger, $this->phone, new LockFactory(new InMemoryStore()), $this->log), $this->log, $events);
    }

    private function standing(): LedgerAdvisoryAlerts
    {
        return new LedgerAdvisoryAlerts($this->ledger, new WatchedRepositories(['alpha' => ['github' => 'acme/widget'], 'beta' => ['github' => 'acme/gadget']]), $this->log);
    }
}
