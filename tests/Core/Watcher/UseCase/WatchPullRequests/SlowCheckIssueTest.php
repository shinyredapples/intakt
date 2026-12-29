<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\MeasuredHead;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckIssue;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowCheckLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\SlowHeads;
use Intakt\Plugin\Forge\Contract\MainCheckAlert;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(SlowCheckIssue::class)]
#[UsesClass(SlowCheckLedger::class)]
#[UsesClass(SlowHeads::class)]
#[UsesClass(MeasuredHead::class)]
#[UsesClass(MainCheckAlert::class)]
#[UsesClass(MainCheckDuration::class)]
#[UsesClass(MainCiRun::class)]
final class SlowCheckIssueTest extends TestCase
{
    private PublishedMainCheckAlerts $alerts;

    private MockClock $clock;

    private SlowCheckLedger $ledger;

    /** @var list<int> */
    private array $recorded = [];

    public function testThePublicationNamesTheIssueOfTheReportRecordedLast(): void
    {
        $this->ledger->slowMainCheckReported('alpha', new MainCiRun(31, 1), 9);
        $this->clock->sleep(60);
        $this->ledger->slowPullRequestCheckReported('alpha', $this->slowHeads(), 5);

        $this->publishOver(new LockFactory(new InMemoryStore()));

        self::assertSame([5], $this->alerts->recorded);
    }

    public function testReportsOfOneMomentNameTheNewerIssue(): void
    {
        $this->ledger->slowMainCheckReported('alpha', new MainCiRun(31, 1), 9);
        $this->ledger->slowPullRequestCheckReported('alpha', $this->slowHeads(), 5);

        $this->publishOver(new LockFactory(new InMemoryStore()));

        self::assertSame([9], $this->alerts->recorded);
    }

    public function testAnotherProjectsReportIsNotNamed(): void
    {
        $this->ledger->slowPullRequestCheckReported('beta', $this->slowHeads(), 5);

        $this->publishOver(new LockFactory(new InMemoryStore()));

        self::assertSame([null], $this->alerts->recorded);
    }

    public function testABusyLockPublishesAndRecordsNothing(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $held = $locks->createLock('watcher-slow-check-issue-'.hash('sha256', 'alpha'));
        self::assertTrue($held->acquire(false));

        $this->publishOver($locks);

        self::assertSame([[], []], [$this->alerts->published, $this->recorded]);
    }

    public function testALockThatCannotBeGivenBackIsLoggedAndTheReportStaysRecorded(): void
    {
        $logger = $this->publishOver(new LockFactory(new ReleaseFailingStore()));

        self::assertSame([[7], ['The lock of the slow-check issue of {project} could not be given back, so the next publication waits until it runs out.']], [$this->recorded, array_column($logger->logged, 0)]);
    }

    protected function setUp(): void
    {
        $this->alerts = new PublishedMainCheckAlerts();
        $this->clock = new MockClock('2026-11-02 10:00:00 UTC');
        $this->ledger = new SlowCheckLedger(new InMemoryLedger(clock: $this->clock));
    }

    private function slowHeads(): SlowHeads
    {
        $check = new MainCheckDuration(new DateTimeImmutable('2026-11-02T09:30:00+00:00'), 1500);

        return new SlowHeads('7', new MeasuredHead('b', new MainCiRun(62, 1), $check), new MeasuredHead('a', new MainCiRun(61, 1), $check));
    }

    private function publishOver(LockFactory $locks): RecordingLogger
    {
        $logger = new RecordingLogger();
        new SlowCheckIssue($this->alerts, $this->ledger, $locks, $logger)->publish('alpha', new MainCheckAlert('Slow', 'It is slow.'), function (int $issue): void {
            $this->recorded[] = $issue;
        });

        return $logger;
    }
}
