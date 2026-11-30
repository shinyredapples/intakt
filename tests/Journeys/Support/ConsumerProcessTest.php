<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use Intakt\Tests\Journeys\Support\Fixtures\ProcessTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Process\Process;

#[CoversClass(ConsumerProcess::class)]
#[UsesClass(ProcParents::class)]
#[UsesClass(ProcessEntry::class)]
#[UsesClass(RecordedProcess::class)]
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
        $consumer = new ConsumerProcess($this->runningUntil($clock, 1000.5), $clock, $this->entries([]));
        $consumer->signal(SIGTERM);

        self::assertEqualsWithDelta(0.5, $consumer->endedWithin(1.0), 0.001);
    }

    public function testAnExitObservedAfterTheDeadlineCountsAsLate(): void
    {
        $clock = new MockClock('@1000');
        $consumer = new ConsumerProcess($this->exitsBetweenTheLastPollAndTheCheck($clock, 1001.0), $clock, $this->entries([]));
        $consumer->signal(SIGTERM);

        self::assertNull($consumer->endedWithin(1.0));
    }

    public function testAConsumerStillRunningAtTheDeadlineCountsAsLate(): void
    {
        $clock = new MockClock('@1000');
        $consumer = new ConsumerProcess($this->runningUntil($clock, 2000.0), $clock, $this->entries([]));
        $consumer->signal(SIGTERM);

        self::assertNull($consumer->endedWithin(1.0));
    }

    public function testAnExitRightAtTheLimitIsInTime(): void
    {
        $clock = new MockClock('@1000');
        $consumer = new ConsumerProcess($this->runningUntil($clock, 1001.0), $clock, $this->entries([]));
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
        $consumer = new ConsumerProcess($this->runningUntil(new MockClock('@1000'), 0.0), new MockClock(), $this->entries([200 => new ProcessEntry(self::CONSUMER, self::START)]));

        self::assertFalse($consumer->isWorker(200, self::START));
    }

    public function testAChildOfThisProcessIsFoundAsAWorkerThroughTheSystemsProcessTable(): void
    {
        $child = new Process(['sleep', '5']);
        $child->start();

        try {
            $proc = new ProcParents();
            $consumer = new ConsumerProcess($this->runningAs((int) getmypid()), new MockClock(), $proc->entryOf(...));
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

    public function testAWorkerAndItsShellAreKilledOnlyOnceBothReadAsStopped(): void
    {
        $table = $this->table();

        self::assertTrue($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[150, SIGSTOP], [200, SIGSTOP], [200, SIGKILL], [150, SIGKILL]], $table->signals());
    }

    public function testASigstopWhoseSendFailsEndsTheKillWithoutAnySigkill(): void
    {
        $table = $this->table(failsFor: [200 => SIGSTOP]);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[150, SIGSTOP], [200, SIGSTOP], [150, SIGCONT]], $table->signals());
    }

    public function testAfterAFailedFirstSigstopNoProcessGetsSigcont(): void
    {
        $table = $this->table(failsFor: [150 => SIGSTOP]);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[150, SIGSTOP]], $table->signals());
    }

    public function testAProcessThatNeverReadsAsStoppedEndsTheKillWithinAboutASecondAndSendsNoSigkill(): void
    {
        $table = $this->table(stopsAfter: 1000.0);
        $clock = $table->clock;

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[150, SIGSTOP], [150, SIGCONT]], $table->signals());
        self::assertEqualsWithDelta(1.0, (float) $clock->now()->format('U.u') - 1000.0, 0.1);
    }

    public function testTheWorkerIsNotStoppedUntilItsShellReadsAsStopped(): void
    {
        $table = $this->table(stopsAfter: 0.3);

        self::assertTrue($this->killing($table)->killWorker(200, self::START));
        // Just under the delay, because the mock clock adds the polls up in floating point.
        self::assertGreaterThanOrEqual(0.299, $table->sentAt(200, SIGSTOP) - $table->sentAt(150, SIGSTOP));
        self::assertGreaterThanOrEqual(0.299, $table->sentAt(200, SIGKILL) - $table->sentAt(200, SIGSTOP));
    }

    public function testAWorkerWhosePidWentToAnotherProcessBeforeTheStopLandedIsNeverKilled(): void
    {
        $table = $this->table();
        // Reused right as the stop is sent, because a worker that ended and was reaped after the walk frees its PID before the stop lands.
        $table->reuseAfter(200, SIGSTOP, 200);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[150, SIGSTOP], [200, SIGSTOP], [150, SIGCONT], [200, SIGCONT]], $table->signals());
    }

    public function testAShellWhosePidWentToAnotherProcessBeforeItsKillIsNeitherKilledNorResumed(): void
    {
        $table = $this->table();
        // Reused once the worker is killed, because a stopped shell killed from outside and reaped frees its PID between two kills.
        $table->reuseAfter(200, SIGKILL, 150);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[150, SIGSTOP], [200, SIGSTOP], [200, SIGKILL]], $table->signals());
    }

    public function testAKillThatCannotBeSentResumesTheProcessesNotYetKilled(): void
    {
        $table = $this->table(failsFor: [200 => SIGKILL]);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[150, SIGSTOP], [200, SIGSTOP], [200, SIGKILL], [150, SIGCONT], [200, SIGCONT]], $table->signals());
    }

    public function testAProcessOutsideTheConsumersTreeIsNeverSignalled(): void
    {
        $table = $this->table();
        $table->reparent(150, 1);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([], $table->signals());
    }

    public function testAChildOfThisProcessIsKilledThroughTheSystemsProcessTable(): void
    {
        $child = new Process(['sleep', '30']);
        $child->start();

        try {
            $proc = new ProcParents();
            $pid = (int) $child->getPid();
            $consumer = new ConsumerProcess($this->runningAs((int) getmypid()), new MonotonicClock(), $proc->entryOf(...));

            self::assertTrue($consumer->killWorker($pid, (int) $proc->startOf($pid)));

            for ($tries = 0; $tries < 100 && $child->isRunning(); ++$tries) {
                new MonotonicClock()->sleep(0.01);
            }

            self::assertSame(SIGKILL, $child->getTermSignal());
        } finally {
            $child->stop(0);
        }
    }

    private function running(Closure $entryOf): ConsumerProcess
    {
        return new ConsumerProcess($this->runningUntil(new MockClock('@1000'), 2000.0), new MockClock(), $entryOf);
    }

    // A worker (200) started through a shell (150) of the consumer, because a chain of two levels shows the stop and kill order.
    /**
     * @param array<int, int> $failsFor
     */
    private function table(array $failsFor = [], float $stopsAfter = 0.0): ProcessTable
    {
        $table = new ProcessTable(new MockClock('@1000'), $failsFor, $stopsAfter);
        $table->add(200, new ProcessEntry(150, self::START, 'S'));
        $table->add(150, new ProcessEntry(self::CONSUMER, self::START, 'S'));

        return $table;
    }

    private function killing(ProcessTable $table): ConsumerProcess
    {
        return new ConsumerProcess($this->runningUntil(new MockClock('@1000'), 2000.0), $table->clock, $table->entryOf(...), $table->send(...));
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
}
