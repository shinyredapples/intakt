<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Outage\Contract\Connectivity;
use Intakt\Core\Outage\Contract\OutageEnded;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Outage\Contract\StepResumed;
use Intakt\Core\Outage\Domain\OutageState;
use Intakt\Core\Review\Contract\InterruptedStep;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedStepsHandler;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherEventNotRecorded;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\ScriptedConnectivity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ResumeInterruptedStepsHandler::class)]
#[CoversClass(WatcherLedger::class)]
#[CoversClass(OutageEnded::class)]
#[CoversClass(StepResumed::class)]
#[UsesClass(OutageState::class)]
#[UsesClass(InterruptedStep::class)]
#[UsesClass(WatcherEventNotRecorded::class)]
final class ResumeInterruptedStepsHandlerTest extends TestCase
{
    private const string NOW = '2026-12-06T10:00:00+00:00';

    private InMemoryLedger $ledger;
    private RecordedInterruptedSteps $steps;
    private ScriptedConnectivity $connectivity;
    private LockFactory $locks;

    public function testWithNoOpenOutageAndNoWaitingStepTheCheckIsNeverAsked(): void
    {
        $this->poll();

        self::assertSame(0, $this->connectivity->asked);
        self::assertSame(0, $this->ledger->count());
    }

    public function testAfterTheOutageEndedAPollWithoutAWaitingStepAsksNoCheck(): void
    {
        $this->outageBegan();
        $this->poll();

        $this->poll();

        self::assertSame(1, $this->connectivity->asked);
    }

    public function testAnEndedRowNamingAnOlderOutageLeavesTheNewestOneOpen(): void
    {
        $this->outageBegan();
        $older = new WatcherLedger($this->ledger)->openOutage();
        $this->outageBegan();
        self::assertNotNull($older);

        new WatcherLedger($this->ledger)->outageEnded($older, OutageEnded::online(new DateTimeImmutable('2026-12-06T10:00:00+00:00')));

        self::assertNotNull(new WatcherLedger($this->ledger)->openOutage());
    }

    public function testAnOutageCommittedBetweenThePollsLastReadAndItsWriteStaysOpen(): void
    {
        $this->outageBegan();
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturnCallback(function (): DateTimeImmutable {
            $this->outageBegan();

            return new DateTimeImmutable('2026-12-06T10:00:00+00:00');
        });

        $this->poll(clock: $clock);

        self::assertSame([LedgerEventKind::OutageBegan, LedgerEventKind::OutageBegan, LedgerEventKind::OutageEnded], $this->ledger->kinds());
        self::assertNotNull(new WatcherLedger($this->ledger)->openOutage());
    }

    public function testWhileTheCheckFailsNothingIsWrittenOrResumedAndNothingCounts(): void
    {
        $this->outageBegan();
        $this->steps->waiting = [new InterruptedStep('reviewer-1', 'session-1', 1)];
        $this->connectivity->answer = Reachability::Offline;

        $this->poll();
        $this->poll();

        self::assertSame(2, $this->connectivity->asked);
        self::assertSame([LedgerEventKind::OutageBegan], $this->ledger->kinds());
        self::assertSame([], $this->steps->resumed);
    }

    public function testTheFirstPassingCheckEndsTheOutageOnlineSinceNow(): void
    {
        $this->outageBegan();

        $this->poll();

        self::assertSame([LedgerEventKind::OutageBegan, LedgerEventKind::OutageEnded], $this->ledger->kinds());
        self::assertSame(['outage' => Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_OID), '0')->toRfc4122(), 'reachability' => 'online', 'since' => self::NOW], $this->ledger->payloads()[1]);
    }

    public function testTheFirstPassingCheckResumesEveryWaitingStepOnceEachWithAStepResumedRow(): void
    {
        $this->outageBegan();
        $this->steps->waiting = [new InterruptedStep('reviewer-1', 'session-1', 1), new InterruptedStep('reviewer-2', null, 2)];

        $this->poll();

        self::assertSame(['reviewer-1', 'reviewer-2'], array_map(static fn (InterruptedStep $step): string => $step->step, $this->steps->resumed));
        self::assertSame([LedgerEventKind::OutageBegan, LedgerEventKind::OutageEnded, LedgerEventKind::StepResumed, LedgerEventKind::StepResumed], $this->ledger->kinds());
        self::assertSame([null, 'reviewer-1', 'reviewer-2'], array_slice($this->ledger->subjects(), 1));
        self::assertSame(['step' => 'reviewer-2', 'session' => null, 'interruption' => 2], $this->ledger->payloads()[3]);
    }

    public function testAStepResumedForThisInterruptionIsNotResumedAgainOnTheNextPoll(): void
    {
        $this->outageBegan();
        $this->steps->waiting = [new InterruptedStep('reviewer-1', 'session-1', 1)];

        $this->poll();
        $this->poll();

        self::assertCount(1, $this->steps->resumed);
        self::assertSame(1, $this->connectivity->asked);
    }

    public function testAStepInterruptedAgainAfterItsResumeIsResumedAgain(): void
    {
        $this->outageBegan();
        $this->steps->waiting = [new InterruptedStep('reviewer-1', 'session-1', 1)];
        $this->poll();
        $this->outageBegan();
        $this->steps->waiting = [new InterruptedStep('reviewer-1', 'session-1', 2)];

        $this->poll();

        self::assertSame([1, 2], array_map(static fn (InterruptedStep $step): int => $step->interruption, $this->steps->resumed));
    }

    public function testAWaitingStepWithoutAnOpenOutageIsResumedWithoutEndingAnOutage(): void
    {
        $this->steps->waiting = [new InterruptedStep('reviewer-1', 'session-1', 1)];

        $this->poll();

        self::assertCount(1, $this->steps->resumed);
        self::assertSame([LedgerEventKind::StepResumed], $this->ledger->kinds());
    }

    public function testAPollWhileAnotherPollHoldsTheLockDoesNothing(): void
    {
        $this->outageBegan();
        $held = $this->locks->createLock(ResumeInterruptedStepsHandler::LOCK);
        self::assertTrue($held->acquire());

        $this->poll();

        self::assertSame(0, $this->connectivity->asked);
        self::assertSame([LedgerEventKind::OutageBegan], $this->ledger->kinds());
    }

    public function testAnOutageRecordedDuringThePassingCheckStaysOpenAndNothingIsResumed(): void
    {
        $this->outageBegan();
        $this->steps->waiting = [new InterruptedStep('reviewer-1', 'session-1', 1)];

        $this->poll(new OutageDuringTheCheck($this->ledger));

        self::assertSame([LedgerEventKind::OutageBegan, LedgerEventKind::OutageBegan], $this->ledger->kinds());
        self::assertSame([], $this->steps->resumed);
    }

    public function testALedgerThatRefusesTheWriteFailsThePollAndGivesTheLockBack(): void
    {
        $this->ledger = new InMemoryLedger(1);
        $this->outageBegan();

        $failed = null;

        try {
            $this->poll();
        } catch (WatcherEventNotRecorded $refused) {
            $failed = $refused;
        }

        self::assertInstanceOf(WatcherEventNotRecorded::class, $failed);
        self::assertTrue($this->locks->createLock(ResumeInterruptedStepsHandler::LOCK)->acquire());
    }

    protected function setUp(): void
    {
        $this->ledger = new InMemoryLedger();
        $this->steps = new RecordedInterruptedSteps();
        $this->connectivity = new ScriptedConnectivity();
        $this->locks = new LockFactory(new InMemoryStore());
    }

    private function outageBegan(): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::OutageBegan, '{}', 'round-1'))->succeeded());
    }

    private function poll(?Connectivity $connectivity = null, ?ClockInterface $clock = null): void
    {
        $handler = new ResumeInterruptedStepsHandler(
            new WatcherLedger($this->ledger),
            $this->steps,
            $connectivity ?? $this->connectivity,
            $this->locks,
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            $clock ?? new MockClock(new DateTimeImmutable('2026-12-06T10:00:00+00:00')),
        );

        $handler();
    }
}
