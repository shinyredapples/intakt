<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use DateTimeZone;
use Intakt\Tests\Journeys\Support\Fixtures\ProcessTable;
use Intakt\Tests\Support\Log\LogRecords;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Process\InputStream;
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

    public function testAConsumerWithAMessageLimitIsStartedWithThatLimitBesideTheEntrypointsOptions(): void
    {
        self::assertSame(
            ['php', 'bin/console', 'messenger:consume', 'async', '--concurrency=2', '--memory-limit=256M', '--time-limit=3600', '--quiet', '--limit=1'],
            ConsumerProcess::commandWithMessageLimit(2, 1),
        );
    }

    public function testAStartedConsumerEndsOnSigterm(): void
    {
        $consumer = ConsumerProcess::startedIn(dirname(__DIR__, 3), ConsumerProcess::command(1), ['APP_ENV' => 'test']);
        $consumer->signal(SIGTERM);

        self::assertNotNull($consumer->endedWithin(30.0));
        self::assertFalse($consumer->isRunning());
    }

    public function testAnEndedProcessNamesItsExitCodeAndItsErrorOutput(): void
    {
        $consumer = ConsumerProcess::startedIn(dirname(__DIR__, 3), ['php', '-r', 'fwrite(STDERR, "stopped on its limit"); exit(3);'], []);

        self::assertNotNull($consumer->endedWithin(30.0));
        self::assertSame(3, $consumer->exitCode());
        self::assertSame('stopped on its limit', $consumer->errorOutput());
    }

    // The run's records file named in this process's environment as the run's extension names it, so the test does not depend on the configuration it runs under.
    public function testAConsumerStartedWhileTheTestRunRecordsItsLogWritesItsLogToItsOwnErrorOutput(): void
    {
        $previous = getenv(LogRecords::FILE_VARIABLE);
        $this->nameTheRecordsFile('records-of-this-run');

        try {
            $consumer = ConsumerProcess::startedIn(dirname(__DIR__, 3), ['php', '-r', 'require "vendor/autoload.php"; fwrite(STDERR, null === Intakt\Tests\Support\Log\LogRecords::ofThisRun() ? "its own error output" : "the run\'s records");'], []);
        } finally {
            $this->nameTheRecordsFile($previous);
        }

        self::assertNotNull($consumer->endedWithin(30.0));
        self::assertSame('its own error output', $consumer->errorOutput());
    }

    public function testARunningProcessHasNoExitCodeYet(): void
    {
        $consumer = ConsumerProcess::startedIn(dirname(__DIR__, 3), ['php', '-r', 'sleep(30);'], []);

        try {
            self::assertNull($consumer->exitCode());
        } finally {
            $consumer->signal(SIGKILL);
            $consumer->endedWithin(30.0);
        }
    }

    public function testAConsumerSaysThatItRunsThenWithWhichCodeItExited(): void
    {
        $consumer = ConsumerProcess::startedIn(dirname(__DIR__, 3), ['php', '-r', 'sleep(30);'], []);

        try {
            $whileRunning = $consumer->state();
        } finally {
            $consumer->signal(SIGKILL);
            $consumer->endedWithin(30.0);
        }

        self::assertSame(['is still running', 'exited with code 137'], [$whileRunning, $consumer->state()]);
    }

    public function testAConsumerStillRunsBeforeItEnds(): void
    {
        $clock = new MockClock('@1000');

        self::assertTrue(new ConsumerProcess($this->runningUntil($clock, 1001.0), $clock, $this->entries([]))->isRunning());
    }

    public function testARunningConsumerNamesItsPid(): void
    {
        self::assertSame(self::CONSUMER, $this->running($this->entries([]))->pid());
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
        $consumer = $this->running($this->entries([200 => new ProcessEntry(self::CONSUMER, self::START, 'S')]));

        self::assertTrue($consumer->isWorker(200, self::START));
    }

    public function testAProcessStartedThroughAShellOfTheConsumerIsItsWorker(): void
    {
        $consumer = $this->running($this->entries([200 => new ProcessEntry(150, self::START, 'S'), 150 => new ProcessEntry(self::CONSUMER, self::START, 'S')]));

        self::assertTrue($consumer->isWorker(200, self::START));
    }

    public function testARecordedPidReusedByAnotherProcessIsNoWorker(): void
    {
        $consumer = $this->running($this->entries([200 => new ProcessEntry(1, self::START, 'S')]));

        self::assertFalse($consumer->isWorker(200, self::START));
    }

    public function testAPidThatIsGoneIsNoWorker(): void
    {
        $consumer = $this->running($this->entries([]));

        self::assertFalse($consumer->isWorker(200, self::START));
    }

    public function testTheConsumerItselfIsNoWorker(): void
    {
        $consumer = $this->running($this->entries([self::CONSUMER => new ProcessEntry(1, self::START, 'S')]));

        self::assertFalse($consumer->isWorker(self::CONSUMER, self::START));
    }

    public function testNoProcessIsAWorkerOfAConsumerThatHasEnded(): void
    {
        $consumer = new ConsumerProcess($this->runningUntil(new MockClock('@1000'), 0.0), new MockClock(), $this->entries([200 => new ProcessEntry(self::CONSUMER, self::START, 'S')]));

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
        $consumer = $this->running($this->entries([200 => new ProcessEntry(self::CONSUMER, self::START + 1, 'S')]));

        self::assertFalse($consumer->isWorker(200, self::START));
    }

    public function testAPidTakenByAReplacementWorkerRightAfterItsFirstReadIsNoWorker(): void
    {
        $reads = 0;
        // Moved away from the consumer at the first read and replaced by a new worker of the consumer at every later one, because that is the order of a PID reused between two reads.
        $entryOf = static function (int $pid) use (&$reads): ?ProcessEntry {
            return 200 !== $pid ? null : (0 === $reads++ ? new ProcessEntry(1, self::START, 'S') : new ProcessEntry(self::CONSUMER, self::START + 1, 'S'));
        };

        self::assertFalse($this->running($entryOf)->isWorker(200, self::START));
    }

    public function testAWorkerWhoseShellPidWasTakenByALaterChildOfTheConsumerIsNoWorker(): void
    {
        $consumer = $this->running($this->entries([200 => new ProcessEntry(150, self::START, 'S'), 150 => new ProcessEntry(self::CONSUMER, self::START + 1, 'S')]));

        self::assertFalse($consumer->isWorker(200, self::START));
    }

    // From before the first stop until after the last kill, because a killed process keeps its PID only while its parent cannot reap it.
    public function testTheConsumerStaysStoppedWhileItsWorkerAndShellAreKilled(): void
    {
        $table = $this->table();

        self::assertTrue($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [200, SIGSTOP], [200, SIGKILL], [150, SIGKILL], [self::CONSUMER, SIGCONT]], $table->signals());
    }

    public function testASigstopWhoseSendFailsEndsTheKillWithoutAnySigkill(): void
    {
        $table = $this->table(failsFor: [200 => SIGSTOP]);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [200, SIGSTOP], [150, SIGCONT], [self::CONSUMER, SIGCONT]], $table->signals());
    }

    public function testAfterAFailedFirstSigstopNoProcessGetsSigcont(): void
    {
        $table = $this->table(failsFor: [self::CONSUMER => SIGSTOP]);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP]], $table->signals());
    }

    public function testAProcessThatNeverReadsAsStoppedEndsTheKillWithinAboutASecondAndSendsNoSigkill(): void
    {
        $table = $this->table(stopsAfter: 1000.0);
        $clock = $table->clock;

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [self::CONSUMER, SIGCONT]], $table->signals());
        self::assertEqualsWithDelta(1.0, (float) $clock->now()->format('U.u') - 1000.0, 0.1);
    }

    public function testNoLevelIsStoppedUntilTheOneAboveReadsAsStopped(): void
    {
        $table = $this->table(stopsAfter: 0.3);

        self::assertTrue($this->killing($table)->killWorker(200, self::START));
        // Just under the delay, because the mock clock adds the polls up in floating point.
        self::assertGreaterThanOrEqual(0.299, $table->sentAt(150, SIGSTOP) - $table->sentAt(self::CONSUMER, SIGSTOP));
        self::assertGreaterThanOrEqual(0.299, $table->sentAt(200, SIGSTOP) - $table->sentAt(150, SIGSTOP));
        self::assertGreaterThanOrEqual(0.299, $table->sentAt(200, SIGKILL) - $table->sentAt(200, SIGSTOP));
    }

    public function testAWorkerWhosePidWentToAnotherProcessWhileItsShellStoppedIsNeverSignalled(): void
    {
        $table = $this->table();
        // Reused as the shell's stop is sent, because a worker can end and be reaped by its shell until the shell reads as stopped.
        $table->reuseAfter(150, SIGSTOP, 200);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [150, SIGCONT], [self::CONSUMER, SIGCONT]], $table->signals());
    }

    public function testAShellWhosePidWentToAnotherProcessWhileTheConsumerStoppedIsNeverSignalled(): void
    {
        $table = $this->table();
        $table->reuseAfter(self::CONSUMER, SIGSTOP, 150);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [self::CONSUMER, SIGCONT]], $table->signals());
    }

    public function testAShellStoppedBeforeTheKillIsNeitherStoppedNorResumedByIt(): void
    {
        $table = $this->table(failsFor: [200 => SIGSTOP]);
        $table->add(150, new ProcessEntry(self::CONSUMER, self::START, 'T'));

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [200, SIGSTOP], [self::CONSUMER, SIGCONT]], $table->signals());
    }

    public function testAConsumerStoppedBeforeTheKillStaysStoppedAfterIt(): void
    {
        $table = $this->table();
        $table->add(self::CONSUMER, new ProcessEntry(1, self::START, 'T'));

        self::assertTrue($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[150, SIGSTOP], [200, SIGSTOP], [200, SIGKILL], [150, SIGKILL]], $table->signals());
    }

    public function testAKillThatCannotBeSentResumesTheProcessesNotYetKilled(): void
    {
        $table = $this->table(failsFor: [200 => SIGKILL]);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [200, SIGSTOP], [200, SIGKILL], [200, SIGCONT], [150, SIGCONT], [self::CONSUMER, SIGCONT]], $table->signals());
    }

    public function testAKilledWorkerIsNotResumedWhenItsShellCannotBeKilled(): void
    {
        $table = $this->table(failsFor: [150 => SIGKILL]);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [200, SIGSTOP], [200, SIGKILL], [150, SIGKILL], [150, SIGCONT], [self::CONSUMER, SIGCONT]], $table->signals());
    }

    public function testAWorkerAdoptedAndReapedAfterAnOutsideKillOfItsStoppedShellIsNeverKilled(): void
    {
        $table = $this->table();
        $kill = $this->killing($table, $this->onceStopped($table, 200, static function (ProcessTable $table): void {
            $table->add(150, new ProcessEntry(self::CONSUMER, self::START, 'Z'));
            $table->add(200, new ProcessEntry(1, self::START + 1, 'S'));
        }));

        self::assertFalse($kill->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [200, SIGSTOP], [150, SIGCONT], [self::CONSUMER, SIGCONT]], $table->signals());
    }

    public function testAWorkerWhoseStoppedShellWasKilledFromOutsideIsNotKilled(): void
    {
        $table = $this->table();
        $kill = $this->killing($table, $this->onceStopped($table, 200, static function (ProcessTable $table): void {
            $table->add(150, new ProcessEntry(self::CONSUMER, self::START, 'Z'));
        }));

        self::assertFalse($kill->killWorker(200, self::START));
        self::assertNotContains([200, SIGKILL], $table->signals());
    }

    public function testAWorkerAdoptedAndReapedAfterAnOutsideKillOfItsStoppedShellIsNeverStopped(): void
    {
        $table = $this->table();
        $kill = $this->killing($table, $this->onceWorkerReadUnderStoppedShell($table, static function (ProcessTable $table): void {
            $table->add(150, new ProcessEntry(self::CONSUMER, self::START, 'Z'));
            $table->add(200, new ProcessEntry(1, self::START + 1, 'S'));
        }));

        self::assertFalse($kill->killWorker(200, self::START));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [150, SIGCONT], [self::CONSUMER, SIGCONT]], $table->signals());
    }

    public function testAProcessOutsideTheConsumersTreeIsNeverSignalled(): void
    {
        $table = $this->table();
        $table->reparent(150, 1);

        self::assertFalse($this->killing($table)->killWorker(200, self::START));
        self::assertSame([], $table->signals());
    }

    // Read once more after the deadline, because this process can be descheduled for longer than the wait while the stop lands.
    public function testAWorkerThatStoppedWhileThisProcessSleptPastTheDeadlineIsKilled(): void
    {
        $table = $this->table(stopsAfter: 0.3);
        $oversleeping = new readonly class($table->clock) implements ClockInterface {
            public function __construct(private MockClock $clock)
            {
            }

            public function now(): DatePoint
            {
                return $this->clock->now();
            }

            public function sleep(float|int $seconds): void
            {
                $this->clock->sleep(5);
            }

            public function withTimeZone(DateTimeZone|string $timezone): static
            {
                return $this;
            }
        };
        $consumer = new ConsumerProcess($this->runningUntil(new MockClock('@1000'), 2000.0), $oversleeping, $table->entryOf(...), $table->send(...));

        self::assertTrue($consumer->killWorker(200, self::START), $consumer->killRefusal());
    }

    public function testAKillOfAWorkerThatIsGoneNamesThat(): void
    {
        self::assertSame('no worker of the consumer: PID 201 is gone', $this->refusalOf($this->table(), 201));
    }

    public function testAKillOfAWorkerWhosePidWasTakenNamesThat(): void
    {
        $table = $this->table();
        $table->add(200, new ProcessEntry(150, self::START + 1, 'S'));

        self::assertSame('no worker of the consumer: PID 200 belongs to another process', $this->refusalOf($table));
    }

    public function testAKillOfAWorkerReplacedWhileItsShellStoppedNamesThat(): void
    {
        $table = $this->table();
        $table->reuseAfter(150, SIGSTOP, 200);

        self::assertSame('not the recorded child of a stopped parent: PID 200 belongs to another process', $this->refusalOf($table));
    }

    public function testAKillOfAWorkerThatIsAZombieNamesThat(): void
    {
        $table = $this->table();
        $table->add(200, new ProcessEntry(150, self::START, 'Z'));

        self::assertSame('not stopped in time: PID 200 has the state Z and the parent 150', $this->refusalOf($table));
    }

    public function testAKillOfAProcessOutsideTheConsumersTreeNamesThat(): void
    {
        $table = $this->table();
        $table->reparent(150, 1);

        self::assertSame('no worker of the consumer: PID 200 has the state S and the parent 150', $this->refusalOf($table));
    }

    public function testAKillWhoseParentWasKilledFromOutsideNamesThat(): void
    {
        $table = $this->table();
        $entryOf = $this->onceStopped($table, 200, static function (ProcessTable $table): void {
            $table->add(150, new ProcessEntry(self::CONSUMER, self::START, 'Z'));
        });

        self::assertSame('the parent is not stopped: PID 150 has the state Z and the parent 100', $this->refusalOf($table, 200, $entryOf));
    }

    public function testAKillUnderAConsumerThatHasEndedNamesThat(): void
    {
        $consumer = new ConsumerProcess(self::createStub(Process::class), new MockClock(), $this->table()->entryOf(...));
        $consumer->killWorker(200, self::START);

        self::assertSame('the consumer has ended', $consumer->killRefusal());
    }

    public function testAKillWhoseSignalCannotBeSentNamesTheSignal(): void
    {
        self::assertSame('SIGSTOP not sent: PID 150 has the state S and the parent 100', $this->refusalOf($this->table(failsFor: [150 => SIGSTOP])));
        self::assertSame('SIGKILL not sent: PID 200 has the state T and the parent 150', $this->refusalOf($this->table(failsFor: [200 => SIGKILL])));
    }

    public function testAWorkerCheckKeepsTheRefusalOfTheLastKill(): void
    {
        $consumer = $this->killing($this->table(failsFor: [200 => SIGKILL]));
        $consumer->killWorker(200, self::START);

        self::assertTrue($consumer->isWorker(200, self::START));
        self::assertFalse($consumer->isWorker(201, self::START));
        self::assertSame('SIGKILL not sent: PID 200 has the state T and the parent 150', $consumer->killRefusal());
    }

    public function testAKillThatSucceedsAfterARefusedOneNamesNoState(): void
    {
        $consumer = $this->killing($this->table());

        self::assertFalse($consumer->killWorker(201, self::START));
        self::assertTrue($consumer->killWorker(200, self::START));
        self::assertSame('', $consumer->killRefusal());
    }

    public function testAWorkerOfARealConsumerIsKilledThroughTheSystemsProcessTableAndTheConsumerGoesOn(): void
    {
        $shell = $this->startedShell();

        try {
            $proc = new ProcParents();
            $worker = $this->workerOf($shell);
            $consumer = new ConsumerProcess($shell, new MonotonicClock(), $proc->entryOf(...));

            self::assertTrue($consumer->killWorker($worker, (int) $proc->startOf($worker)), $consumer->killRefusal());

            $shell->wait();

            self::assertStringContainsString('worker ended 137', $shell->getOutput());
        } finally {
            $shell->stop(0);
        }
    }

    // Read once before the wait, because Process::start() itself reads the pipes at its end, and what it reads there reaches no later waitUntil() callback.
    public function testTheWorkerOfAShellIsKnownAlsoWhenItsOutputWasReadBeforeTheWait(): void
    {
        $shell = $this->startedShell();

        try {
            $first = $this->workerOf($shell);

            self::assertSame($first, $this->workerOf($shell));
            self::assertNotNull(new ProcParents()->startOf($first));
        } finally {
            $shell->stop(0);
        }
    }

    public function testTheWorkerOfAShellEndsWithTheShell(): void
    {
        $shell = $this->startedShell();

        try {
            $worker = $this->workerOf($shell);
        } finally {
            $shell->stop(0);
        }

        $clock = new MonotonicClock();
        $until = $clock->now()->modify('+10 seconds');

        // A zombie has ended too, because a container may have no process that reaps it.
        while (!in_array(new ProcParents()->entryOf($worker)?->state, [null, 'Z'], true) && $clock->now() < $until) {
            $clock->sleep(0.01);
        }

        self::assertContains(new ProcParents()->entryOf($worker)?->state, [null, 'Z']);
    }

    private function running(Closure $entryOf): ConsumerProcess
    {
        return new ConsumerProcess($this->runningUntil(new MockClock('@1000'), 2000.0), new MockClock(), $entryOf);
    }

    // A worker (200) started through a shell (150) of the consumer, because a chain of two levels below the consumer shows the stop and kill order.
    /**
     * @param array<int, int> $failsFor
     */
    private function table(array $failsFor = [], float $stopsAfter = 0.0): ProcessTable
    {
        $table = new ProcessTable(new MockClock('@1000'), $failsFor, $stopsAfter);
        $table->add(self::CONSUMER, new ProcessEntry(1, self::START, 'S'));
        $table->add(200, new ProcessEntry(150, self::START, 'S'));
        $table->add(150, new ProcessEntry(self::CONSUMER, self::START, 'S'));

        return $table;
    }

    /**
     * @param ?Closure(int): ?ProcessEntry $entryOf
     */
    private function killing(ProcessTable $table, ?Closure $entryOf = null): ConsumerProcess
    {
        return new ConsumerProcess($this->runningUntil(new MockClock('@1000'), 2000.0), $table->clock, $entryOf ?? $table->entryOf(...), $table->send(...));
    }

    // The change happens right after the first read that shows the PID stopped, because that is the earliest moment the kill believes its chain is held.
    /**
     * @param Closure(ProcessTable): void $change
     *
     * @return Closure(int): ?ProcessEntry
     */
    private function onceStopped(ProcessTable $table, int $pid, Closure $change): Closure
    {
        $changed = false;

        return static function (int $read) use ($table, $pid, $change, &$changed): ?ProcessEntry {
            $entry = $table->entryOf($read);

            if (!$changed && $read === $pid && 'T' === $entry?->state) {
                $changed = true;
                $change($table);
            }

            return $entry;
        };
    }

    // The change happens right after the first read of the worker (200) while its shell (150) reads as stopped, because that read is the one the worker's stop relies on.
    /**
     * @param Closure(ProcessTable): void $change
     *
     * @return Closure(int): ?ProcessEntry
     */
    private function onceWorkerReadUnderStoppedShell(ProcessTable $table, Closure $change): Closure
    {
        $changed = false;

        return static function (int $read) use ($table, $change, &$changed): ?ProcessEntry {
            $entry = $table->entryOf($read);

            if (!$changed && 200 === $read && 'T' === $table->entryOf(150)?->state) {
                $changed = true;
                $change($table);
            }

            return $entry;
        };
    }

    /**
     * @param ?Closure(int): ?ProcessEntry $entryOf
     */
    private function refusalOf(ProcessTable $table, int $pid = 200, ?Closure $entryOf = null): string
    {
        $consumer = $this->killing($table, $entryOf);

        self::assertFalse($consumer->killWorker($pid, self::START));

        return $consumer->killRefusal();
    }

    // A shell as the consumer, because stopping this test's own process would stop the test. Its worker reads the input this test holds open, so that it ends with the shell's Process on every way out.
    private function startedShell(): Process
    {
        $shell = new Process(['sh', '-c', 'exec 3<&0; cat <&3 & echo $!; wait $!; echo "worker ended $?"'], null, null, new InputStream());
        $shell->start();

        return $shell;
    }

    // Read from all the output so far, because waitUntil() passes its callback only what it reads itself: a line that start() had read already left it waiting until the worker ended.
    private function workerOf(Process $shell): int
    {
        $clock = new MonotonicClock();
        $until = $clock->now()->modify('+10 seconds');

        while (!str_contains($shell->getOutput(), "\n") && $clock->now() < $until) {
            $clock->sleep(0.01);
        }

        self::assertMatchesRegularExpression('/^[1-9]\d*\n$/', $shell->getOutput(), 'The shell printed no worker within 10 seconds.');

        return (int) $shell->getOutput();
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

    // In all three places LogRecords::startRun() sets it, because Symfony's Process builds a child's environment from them; false removes it again.
    private function nameTheRecordsFile(string|false $file): void
    {
        putenv(false === $file ? LogRecords::FILE_VARIABLE : LogRecords::FILE_VARIABLE.'='.$file);

        if (false === $file) {
            unset($_ENV[LogRecords::FILE_VARIABLE], $_SERVER[LogRecords::FILE_VARIABLE]);

            return;
        }

        $_ENV[LogRecords::FILE_VARIABLE] = $file;
        $_SERVER[LogRecords::FILE_VARIABLE] = $file;
    }
}
