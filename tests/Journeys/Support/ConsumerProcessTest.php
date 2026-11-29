<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Process\Process;

#[CoversClass(ConsumerProcess::class)]
#[UsesClass(ProcParents::class)]
#[UsesClass(ProcessEntry::class)]
final class ConsumerProcessTest extends TestCase
{
    private const int CONSUMER = 100;

    private const int START = 5_000;

    public function testTheConsumerIsStartedWithTheConcurrencyOptionAsTheEntrypointStartsIt(): void
    {
        self::assertSame(
            ['php', 'bin/console', 'messenger:consume', 'async', '--concurrency=3', '--memory-limit=256M', '--time-limit=3600', '--quiet'],
            ConsumerProcess::command(3),
        );
    }

    public function testAStartedConsumerEndsOnSigterm(): void
    {
        $consumer = ConsumerProcess::startedIn(dirname(__DIR__, 3), 1, ['APP_ENV' => 'test']);
        $consumer->signal(SIGTERM);

        self::assertNotNull($consumer->endedWithin(30.0));
    }

    public function testAnExitWithinTheLimitReturnsTheMeasuredSeconds(): void
    {
        $clock = new MockClock('@1000');
        $consumer = new ConsumerProcess($this->runningUntil($clock, 1000.5), $clock, $this->entries([]), $this->stopped());
        $consumer->signal(SIGTERM);

        self::assertEqualsWithDelta(0.5, $consumer->endedWithin(1.0), 0.001);
    }

    public function testAnExitObservedAfterTheDeadlineCountsAsLate(): void
    {
        $clock = new MockClock('@1000');
        $consumer = new ConsumerProcess($this->exitsBetweenTheLastPollAndTheCheck($clock, 1001.0), $clock, $this->entries([]), $this->stopped());
        $consumer->signal(SIGTERM);

        self::assertNull($consumer->endedWithin(1.0));
    }

    public function testAConsumerStillRunningAtTheDeadlineCountsAsLate(): void
    {
        $clock = new MockClock('@1000');
        $consumer = new ConsumerProcess($this->runningUntil($clock, 2000.0), $clock, $this->entries([]), $this->stopped());
        $consumer->signal(SIGTERM);

        self::assertNull($consumer->endedWithin(1.0));
    }

    public function testAnExitRightAtTheLimitIsInTime(): void
    {
        $clock = new MockClock('@1000');
        $consumer = new ConsumerProcess($this->runningUntil($clock, 1001.0), $clock, $this->entries([]), $this->stopped());
        $consumer->signal(SIGTERM);

        self::assertEqualsWithDelta(1.0, $consumer->endedWithin(1.0), 0.001);
    }

    public function testAChildOfTheConsumerIsItsWorker(): void
    {
        $consumer = $this->running($this->entries([200 => new ProcessEntry(self::CONSUMER, self::START)]));

        self::assertTrue($consumer->isWorker(200, self::START));
    }

    public function testAProcessStartedThroughAShellOfTheConsumerIsItsWorker(): void
    {
        $consumer = $this->running($this->entries([200 => new ProcessEntry(150, self::START), 150 => new ProcessEntry(self::CONSUMER, self::START)]));

        self::assertTrue($consumer->isWorker(200, self::START));
    }

    public function testARecordedPidReusedByAnotherProcessIsNoWorker(): void
    {
        $consumer = $this->running($this->entries([200 => new ProcessEntry(1, self::START)]));

        self::assertFalse($consumer->isWorker(200, self::START));
    }

    public function testAPidThatIsGoneIsNoWorker(): void
    {
        $consumer = $this->running($this->entries([]));

        self::assertFalse($consumer->isWorker(200, self::START));
    }

    public function testTheConsumerItselfIsNoWorker(): void
    {
        $consumer = $this->running($this->entries([self::CONSUMER => new ProcessEntry(1, self::START)]));

        self::assertFalse($consumer->isWorker(self::CONSUMER, self::START));
    }

    public function testNoProcessIsAWorkerOfAConsumerThatHasEnded(): void
    {
        $consumer = new ConsumerProcess($this->runningUntil(new MockClock('@1000'), 0.0), new MockClock(), $this->entries([200 => new ProcessEntry(self::CONSUMER, self::START)]), $this->stopped());

        self::assertFalse($consumer->isWorker(200, self::START));
    }

    public function testAChildOfThisProcessIsFoundAsAWorkerThroughTheSystemsProcessTable(): void
    {
        $child = new Process(['sleep', '5']);
        $child->start();

        try {
            $proc = new ProcParents();
            $consumer = new ConsumerProcess($this->runningAs((int) getmypid()), new MockClock(), $proc->entryOf(...), $proc->stateOf(...));
            $pid = (int) $child->getPid();

            self::assertTrue($consumer->isWorker($pid, (int) $proc->startOf($pid)));
        } finally {
            $child->stop(0);
        }
    }

    public function testAReplacementWorkerOfTheSameConsumerThatGotTheRecordedPidIsNoWorker(): void
    {
        $consumer = $this->running($this->entries([200 => new ProcessEntry(self::CONSUMER, self::START + 1)]));

        self::assertFalse($consumer->isWorker(200, self::START));
    }

    public function testAPidTakenByAReplacementWorkerRightAfterItsFirstReadIsNoWorker(): void
    {
        $reads = 0;
        // Moved away from the consumer at the first read and replaced by a new worker of the consumer at every later one, because that is the order of a PID reused between two reads.
        $entryOf = static function (int $pid) use (&$reads): ?ProcessEntry {
            return 200 !== $pid ? null : (0 === $reads++ ? new ProcessEntry(1, self::START) : new ProcessEntry(self::CONSUMER, self::START + 1));
        };

        self::assertFalse($this->running($entryOf)->isWorker(200, self::START));
    }

    public function testAWorkerWhoseShellPidWasTakenByALaterChildOfTheConsumerIsNoWorker(): void
    {
        $consumer = $this->running($this->entries([200 => new ProcessEntry(150, self::START), 150 => new ProcessEntry(self::CONSUMER, self::START + 1)]));

        self::assertFalse($consumer->isWorker(200, self::START));
    }

    public function testFurtherOptionsFollowTheEntrypointsOptions(): void
    {
        self::assertSame(
            ['php', 'bin/console', 'messenger:consume', 'async', '--concurrency=2', '--memory-limit=256M', '--time-limit=3600', '--quiet', '--limit=1', '--fetch-size=1'],
            ConsumerProcess::command(2, ['--limit=1', '--fetch-size=1']),
        );
    }

    public function testAWorkerIsKilledWhileTheConsumerIsStoppedAndTheConsumerGoesOnAfterwards(): void
    {
        $signals = [];
        $consumer = $this->runningWith($this->entries([200 => new ProcessEntry(self::CONSUMER, self::START)]), $signals);

        self::assertTrue($consumer->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [200, SIGKILL], [self::CONSUMER, SIGCONT]], $signals);
    }

    public function testAWorkerStartedThroughAShellIsKilledWhileTheConsumerAndTheShellAreStopped(): void
    {
        $signals = [];
        $consumer = $this->runningWith($this->entries([200 => new ProcessEntry(150, self::START), 150 => new ProcessEntry(self::CONSUMER, self::START)]), $signals);

        self::assertTrue($consumer->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [200, SIGKILL], [150, SIGCONT], [self::CONSUMER, SIGCONT]], $signals);
    }

    public function testARecordedPidTakenByAReplacementWorkerIsNotKilled(): void
    {
        $signals = [];
        $consumer = $this->runningWith($this->entries([200 => new ProcessEntry(self::CONSUMER, self::START + 1)]), $signals);

        self::assertFalse($consumer->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [self::CONSUMER, SIGCONT]], $signals);
    }

    public function testAProcessOutsideTheConsumerIsNeitherStoppedNorKilled(): void
    {
        $signals = [];
        $consumer = $this->runningWith($this->entries([200 => new ProcessEntry(1, self::START)]), $signals);

        self::assertFalse($consumer->killWorker(200, self::START));
        self::assertSame([], $signals);
    }

    public function testAShellThatLeftTheConsumerBeforeItWasStoppedIsNotStoppedAndNothingIsKilled(): void
    {
        $signals = [];
        $reads = 0;
        // The shell is the consumer's child when the line is read and another process's once the consumer is stopped, because that is the order of a shell PID reused before the stop.
        $entryOf = static function (int $pid) use (&$reads): ?ProcessEntry {
            return match ($pid) {
                200 => new ProcessEntry(150, self::START),
                150 => 0 === $reads++ ? new ProcessEntry(self::CONSUMER, self::START) : new ProcessEntry(1, self::START),
                default => null,
            };
        };

        self::assertFalse($this->runningWith($entryOf, $signals)->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [self::CONSUMER, SIGCONT]], $signals);
    }

    public function testAWorkerThatMovedToAnotherParentBeforeTheCheckIsNotKilled(): void
    {
        $signals = [];
        $reads = 0;
        // The worker's PID is the consumer's child when the line is read and another process's at the check, because that is the order of a PID reused before the consumer was stopped.
        $entryOf = static function (int $pid) use (&$reads): ?ProcessEntry {
            return 200 === $pid ? (0 === $reads++ ? new ProcessEntry(self::CONSUMER, self::START) : new ProcessEntry(1, self::START)) : null;
        };

        self::assertFalse($this->runningWith($entryOf, $signals)->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [self::CONSUMER, SIGCONT]], $signals);
    }

    public function testNoWorkerOfAConsumerThatHasEndedIsKilled(): void
    {
        $signals = [];
        $send = static function (int $pid, int $signal) use (&$signals): bool {
            $signals[] = [$pid, $signal];

            return true;
        };
        $consumer = new ConsumerProcess($this->runningUntil(new MockClock('@1000'), 0.0), new MockClock(), $this->entries([200 => new ProcessEntry(self::CONSUMER, self::START)]), $this->stopped(), $send);

        self::assertFalse($consumer->killWorker(200, self::START));
        self::assertSame([], $signals);
    }

    public function testARealWorkerOfARealConsumerIsKilledAndTheConsumerEndsAfterIt(): void
    {
        // A shell that starts one child and waits for it, because the parallel worker's shell does so; it prints the child's PID for the test.
        $shell = new Process(['sh', '-c', 'sleep 30 & echo $!; wait']);
        $shell->start();
        $shell->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
        $proc = new ProcParents();
        $pid = (int) trim($shell->getOutput());
        $consumer = new ConsumerProcess($shell, new MonotonicClock(), $proc->entryOf(...), $proc->stateOf(...));

        try {
            self::assertTrue($consumer->killWorker($pid, (int) $proc->startOf($pid)));
            self::assertNotNull($consumer->endedWithin(5.0));
        } finally {
            $shell->stop(0);
        }
    }

    public function testAStopThatCannotBeSentEndsTheKillWithoutAnotherSignal(): void
    {
        $signals = [];
        $consumer = $this->refusingStopsOf([self::CONSUMER], $this->entries([200 => new ProcessEntry(self::CONSUMER, self::START)]), $signals);

        self::assertFalse($consumer->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP]], $signals);
    }

    public function testOnlyTheProcessesThatWereStoppedAreContinuedWhenAStopBelowThemFails(): void
    {
        $signals = [];
        $consumer = $this->refusingStopsOf([150], $this->entries([200 => new ProcessEntry(150, self::START), 150 => new ProcessEntry(self::CONSUMER, self::START)]), $signals);

        self::assertFalse($consumer->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [self::CONSUMER, SIGCONT]], $signals);
    }

    public function testAProcessThatNeverReadsAsStoppedEndsTheKillAfterASecond(): void
    {
        $signals = [];
        $clock = new MockClock('@1000');
        $consumer = new ConsumerProcess($this->runningUntil($clock, 2000.0), $clock, $this->entries([200 => new ProcessEntry(self::CONSUMER, self::START)]), static fn (int $pid): string => 'S', $this->recording($signals));

        self::assertFalse($consumer->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [self::CONSUMER, SIGCONT]], $signals);
        self::assertEqualsWithDelta(1001.0, (float) $clock->now()->format('U.u'), 0.1);
    }

    public function testTheKillWaitsUntilAStoppedProcessReadsAsStopped(): void
    {
        $signals = [];
        $reads = 0;
        $clock = new MockClock('@1000');
        // Running at the first two reads and stopped from the third, because a SIGSTOP takes hold some time after the send.
        $stateOf = static function (int $pid) use (&$reads): string {
            return 2 > $reads++ ? 'R' : 'T';
        };
        $consumer = new ConsumerProcess($this->runningUntil($clock, 2000.0), $clock, $this->entries([200 => new ProcessEntry(self::CONSUMER, self::START)]), $stateOf, $this->recording($signals));

        self::assertTrue($consumer->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [200, SIGKILL], [self::CONSUMER, SIGCONT]], $signals);
        self::assertSame(3, $reads);
    }

    public function testAConsumerReapedByTheLastCheckIsNotContinued(): void
    {
        $signals = [];
        $reads = 0;
        $process = self::createStub(Process::class);
        $process->method('getPid')->willReturn(self::CONSUMER);
        // Running at the line's read only, because the stopped consumer dies and the check's status poll reaps it, which frees its PID.
        $process->method('isRunning')->willReturnCallback(static function () use (&$reads): bool {
            return 0 === $reads++;
        });
        $consumer = new ConsumerProcess($process, new MockClock(), $this->entries([200 => new ProcessEntry(self::CONSUMER, self::START)]), $this->stopped(), $this->recording($signals));

        self::assertFalse($consumer->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP]], $signals);
    }

    public function testAShellWhosePidChangedHandsWhileItWasStoppedIsNotContinued(): void
    {
        $signals = [];
        $reads = 0;
        // The shell reads as the consumer's child until the check, then as a later process with its PID, because that is the order of a shell that died while stopped and whose PID was reused.
        $entryOf = static function (int $pid) use (&$reads): ?ProcessEntry {
            return match ($pid) {
                200 => new ProcessEntry(150, self::START),
                150 => 2 > $reads++ ? new ProcessEntry(self::CONSUMER, self::START) : new ProcessEntry(1, self::START + 5),
                default => null,
            };
        };

        self::assertFalse($this->runningWith($entryOf, $signals)->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [self::CONSUMER, SIGCONT]], $signals);
    }

    public function testAStoppedShellReparentedAfterTheConsumerDiedIsStillContinued(): void
    {
        /** @var list<array{int, int}> $signals */
        $signals = [];
        $reads = 0;
        $process = self::createStub(Process::class);
        $process->method('getPid')->willReturn(self::CONSUMER);
        // Running at the line's read only, because the consumer dies once its shell is stopped, and the shell then reads as a child of init with its own start time.
        $process->method('isRunning')->willReturnCallback(static function () use (&$reads): bool {
            return 0 === $reads++;
        });
        $entryOf = static function (int $pid) use (&$signals): ?ProcessEntry {
            return match ($pid) {
                200 => new ProcessEntry(150, self::START),
                150 => new ProcessEntry(in_array([150, SIGSTOP], $signals, true) ? 1 : self::CONSUMER, self::START),
                default => null,
            };
        };
        $consumer = new ConsumerProcess($process, new MockClock(), $entryOf, $this->stopped(), $this->recording($signals));

        self::assertFalse($consumer->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [150, SIGCONT]], $signals);
    }

    private function running(Closure $entryOf): ConsumerProcess
    {
        return new ConsumerProcess($this->runningUntil(new MockClock('@1000'), 2000.0), new MockClock(), $entryOf, $this->stopped());
    }

    /**
     * @param list<array{int, int}> $signals
     */
    private function runningWith(Closure $entryOf, array &$signals): ConsumerProcess
    {
        return $this->refusingStopsOf([], $entryOf, $signals);
    }

    // A stop sent to one of $refused fails, because posix_kill() fails so for a process the sender may not signal.
    /**
     * @param list<int>             $refused
     * @param list<array{int, int}> $signals
     */
    private function refusingStopsOf(array $refused, Closure $entryOf, array &$signals): ConsumerProcess
    {
        $send = static function (int $pid, int $signal) use ($refused, &$signals): bool {
            $signals[] = [$pid, $signal];

            return SIGSTOP !== $signal || !in_array($pid, $refused, true);
        };

        return new ConsumerProcess($this->runningUntil(new MockClock('@1000'), 2000.0), new MockClock(), $entryOf, $this->stopped(), $send);
    }

    private function runningUntil(MockClock $clock, float $end): Process
    {
        $process = self::createStub(Process::class);
        $process->method('isRunning')->willReturnCallback(static fn (): bool => (float) $clock->now()->format('U.u') < $end);
        $process->method('getPid')->willReturn(self::CONSUMER);

        return $process;
    }

    // Seen running at the poll that finds the deadline passed and ended at the check right after it, without the clock moving, because that is the order of an exit between the last poll and the check.
    private function exitsBetweenTheLastPollAndTheCheck(MockClock $clock, float $deadline): Process
    {
        $lateCalls = 0;
        $process = self::createStub(Process::class);
        $process->method('isRunning')->willReturnCallback(static function () use ($clock, $deadline, &$lateCalls): bool {
            return (float) $clock->now()->format('U.u') <= $deadline || 0 === $lateCalls++;
        });

        return $process;
    }

    private function runningAs(int $pid): Process
    {
        $process = self::createStub(Process::class);
        $process->method('isRunning')->willReturn(true);
        $process->method('getPid')->willReturn($pid);

        return $process;
    }

    /**
     * @param array<int, ProcessEntry> $entries
     *
     * @return Closure(int): ?ProcessEntry
     */
    private function entries(array $entries): Closure
    {
        return static fn (int $pid): ?ProcessEntry => $entries[$pid] ?? null;
    }

    /**
     * @return Closure(int): string
     */
    private function stopped(): Closure
    {
        return static fn (int $pid): string => 'T';
    }

    /**
     * @param list<array{int, int}> $signals
     *
     * @return Closure(int, int): bool
     */
    private function recording(array &$signals): Closure
    {
        return static function (int $pid, int $signal) use (&$signals): bool {
            $signals[] = [$pid, $signal];

            return true;
        };
    }
}
