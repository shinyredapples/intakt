<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Review\Contract\InterruptedStep;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedStepsHandler;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\ScriptedConnectivity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Shared by every interruptible step because the build job will rely on exactly what the poll hands back, so it is pinned here before that job exists.
#[CoversClass(ResumeInterruptedStepsHandler::class)]
#[UsesClass(InterruptedStep::class)]
#[UsesClass(WatcherLedger::class)]
final class InterruptedStepContractTest extends TestCase
{
    private InMemoryLedger $ledger;
    private RecordedInterruptedSteps $steps;
    private ScriptedConnectivity $connectivity;

    public function testAWaitingStepIsResumedWithTheSessionItStoredUnchanged(): void
    {
        $stored = new InterruptedStep('build-1', 'session-0b7e', 1);
        $this->steps->waiting = [$stored];

        $this->poll();

        self::assertSame([$stored], $this->steps->resumed);
        self::assertSame('session-0b7e', $this->steps->resumed[0]->session);
    }

    public function testAStepWithoutAStoredSessionIsResumedWithoutOneAndNeverWithAMadeUpId(): void
    {
        $this->steps->waiting = [new InterruptedStep('build-1', null, 1)];

        $this->poll();

        self::assertNull($this->steps->resumed[0]->session);
    }

    public function testAnOfflineCheckResumesNoStepAndWritesNothing(): void
    {
        $this->steps->waiting = [new InterruptedStep('build-1', 'session-0b7e', 1)];
        $this->connectivity->answer = Reachability::Offline;

        $this->poll();

        self::assertSame([], $this->steps->resumed);
        self::assertSame([], $this->ledger->kinds());
    }

    public function testAStepIsResumedOnceForOneInterruptionHoweverOftenItIsPolled(): void
    {
        $this->steps->waiting = [new InterruptedStep('build-1', 'session-0b7e', 1)];
        $this->poll();
        $this->poll();

        self::assertSame([1], array_map(static fn (InterruptedStep $step): int => $step->interruption, $this->steps->resumed));
        self::assertSame([LedgerEventKind::StepResumed], $this->ledger->kinds());
    }

    public function testAStepIsResumedAgainForANewInterruption(): void
    {
        $this->steps->waiting = [new InterruptedStep('build-1', 'session-0b7e', 1)];
        $this->poll();

        $this->steps->waiting = [new InterruptedStep('build-1', 'session-0b7e', 2)];
        $this->poll();

        self::assertSame([1, 2], array_map(static fn (InterruptedStep $step): int => $step->interruption, $this->steps->resumed));
    }

    public function testTheResumeRowNamesTheStepItsSessionAndItsInterruption(): void
    {
        $this->steps->waiting = [new InterruptedStep('build-1', 'session-0b7e', 3)];

        $this->poll();

        self::assertSame(['build-1'], $this->ledger->subjects());
        self::assertSame(['step' => 'build-1', 'session' => 'session-0b7e', 'interruption' => 3], $this->ledger->payloads()[0]);
    }

    protected function setUp(): void
    {
        $this->ledger = new InMemoryLedger();
        $this->steps = new RecordedInterruptedSteps();
        $this->connectivity = new ScriptedConnectivity();
    }

    private function poll(): void
    {
        new ResumeInterruptedStepsHandler(
            new WatcherLedger($this->ledger),
            $this->steps,
            $this->connectivity,
            new LockFactory(new InMemoryStore()),
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            new MockClock(new DateTimeImmutable('2026-12-06T10:00:00+00:00')),
        )();
    }
}
