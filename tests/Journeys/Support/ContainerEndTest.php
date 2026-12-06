<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Tests\Journeys\Support\Fixtures\ProcessTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Process\Process;

#[CoversClass(ContainerEnd::class)]
#[UsesClass(ConsumerProcess::class)]
#[UsesClass(ProcessEntry::class)]
#[UsesClass(RecordedProcess::class)]
final class ContainerEndTest extends TestCase
{
    private const int CONSUMER = 100;

    private const int START = 5_000;

    // Stopped first and never resumed, because a consumer that ran on after its workers were killed would settle their messages, which a container's end never lets it do.
    public function testTheConsumerStaysStoppedWhileItsWorkerIsKilledAndIsKilledLast(): void
    {
        $table = $this->table();

        self::assertTrue($this->ending($table)->killedWithItsWorkers([new RecordedProcess(200, self::START)]));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [200, SIGSTOP], [200, SIGKILL], [150, SIGKILL], [self::CONSUMER, SIGKILL]], $table->signals());
    }

    public function testEachRecordedWorkerIsKilledBeforeTheConsumer(): void
    {
        $table = $this->table();
        $table->add(300, new ProcessEntry(self::CONSUMER, self::START, 'S'));

        self::assertTrue($this->ending($table)->killedWithItsWorkers([new RecordedProcess(200, self::START), new RecordedProcess(300, self::START)]));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [200, SIGSTOP], [200, SIGKILL], [150, SIGKILL], [300, SIGSTOP], [300, SIGKILL], [self::CONSUMER, SIGKILL]], $table->signals());
    }

    public function testAConsumerThatCannotBeStoppedIsNotKilledNorAreItsWorkers(): void
    {
        $table = $this->table(failsFor: [self::CONSUMER => SIGSTOP]);
        $end = $this->ending($table);

        self::assertFalse($end->killedWithItsWorkers([new RecordedProcess(200, self::START)]));
        self::assertSame([[self::CONSUMER, SIGSTOP], [self::CONSUMER, SIGCONT]], $table->signals());
        self::assertSame('SIGSTOP not sent to the consumer', $end->refusal());
    }

    public function testAConsumerThatNeverReadsAsStoppedIsResumedAfterAboutASecondAndNothingIsKilled(): void
    {
        $table = $this->table(stopsAfter: 1000.0);
        $end = $this->ending($table);

        self::assertFalse($end->killedWithItsWorkers([new RecordedProcess(200, self::START)]));
        self::assertSame([[self::CONSUMER, SIGSTOP], [self::CONSUMER, SIGCONT]], $table->signals());
        self::assertEqualsWithDelta(1.0, (float) $table->clock->now()->format('U.u') - 1000.0, 0.1);
        self::assertSame('the consumer did not read as stopped within a second', $end->refusal());
    }

    // Resumed, so that the end of the test can still stop it with a signal instead of leaving a stopped process behind.
    public function testAConsumerWhoseWorkerCannotBeKilledIsResumedAndNotKilled(): void
    {
        $table = $this->table(failsFor: [200 => SIGKILL]);
        $end = $this->ending($table);

        self::assertFalse($end->killedWithItsWorkers([new RecordedProcess(200, self::START)]));
        self::assertSame([[self::CONSUMER, SIGSTOP], [150, SIGSTOP], [200, SIGSTOP], [200, SIGKILL], [200, SIGCONT], [150, SIGCONT], [self::CONSUMER, SIGCONT]], $table->signals());
        self::assertStringStartsWith('SIGKILL not sent', $end->refusal());
    }

    public function testARecordedProcessThatIsNoWorkerOfTheConsumerEndsTheKillWithTheConsumerResumed(): void
    {
        $table = $this->table();
        $table->add(300, new ProcessEntry(1, self::START, 'S'));

        self::assertFalse($this->ending($table)->killedWithItsWorkers([new RecordedProcess(300, self::START)]));
        self::assertSame([[self::CONSUMER, SIGSTOP], [self::CONSUMER, SIGCONT]], $table->signals());
    }

    public function testAConsumerWhoseKillCannotBeSentIsResumed(): void
    {
        $table = $this->table(failsFor: [self::CONSUMER => SIGKILL]);
        $end = $this->ending($table);

        self::assertFalse($end->killedWithItsWorkers([]));
        self::assertSame([[self::CONSUMER, SIGSTOP], [self::CONSUMER, SIGKILL], [self::CONSUMER, SIGCONT]], $table->signals());
        self::assertSame('SIGKILL not sent to the consumer', $end->refusal());
    }

    public function testAConsumerThatHasEndedIsNeitherStoppedNorKilled(): void
    {
        $table = $this->table();
        $end = new ContainerEnd(new ConsumerProcess(self::createStub(Process::class), $table->clock, $table->entryOf(...), $table->send(...)), $table->clock, $table->entryOf(...), $table->send(...));

        self::assertFalse($end->killedWithItsWorkers([new RecordedProcess(200, self::START)]));
        self::assertSame([], $table->signals());
        self::assertSame('the consumer has ended', $end->refusal());
    }

    // The worker check asks Process, which reaps a consumer that was killed from outside while stopped; its PID may then belong to another process, which must not be resumed.
    public function testAConsumerReapedDuringTheWorkerCheckIsNotResumedUnderAPidAnotherProcessNowHolds(): void
    {
        $clock = new MockClock('@1000');
        $entry = new ProcessEntry(1, self::START, 'S');
        $signals = [];
        $entryOf = static function (int $pid) use (&$entry): ?ProcessEntry {
            return self::CONSUMER === $pid ? $entry : null;
        };
        $send = static function (int $pid, int $signal) use (&$entry, &$signals): bool {
            $signals[] = [$pid, $signal];

            if (SIGSTOP === $signal) {
                $entry = new ProcessEntry(1, self::START, 'T');
            }

            return true;
        };
        $process = self::createStub(Process::class);
        $process->method('getPid')->willReturnCallback(static function () use (&$entry): ?int {
            if ('T' !== $entry->state) {
                return self::CONSUMER;
            }

            $entry = new ProcessEntry(1, 9_000, 'S');

            return null;
        });
        $end = new ContainerEnd(new ConsumerProcess($process, $clock, $entryOf, $send), $clock, $entryOf, $send);

        self::assertFalse($end->killedWithItsWorkers([new RecordedProcess(200, self::START + 1)]));
        self::assertSame([[self::CONSUMER, SIGSTOP]], $signals);
    }

    public function testAConsumerPidThatReadsWithAnotherStartTimeBeforeTheLastKillIsNeitherKilledNorResumed(): void
    {
        $clock = new MockClock('@1000');
        $reads = 0;
        $signals = [];
        // Another start time from the third read on, because the first read records the consumer, the second sees it stopped and the third is the one before the kill.
        $entryOf = static function (int $pid) use (&$reads): ProcessEntry {
            return match (++$reads) {
                1 => new ProcessEntry(1, self::START, 'S'),
                2 => new ProcessEntry(1, self::START, 'T'),
                default => new ProcessEntry(1, 9_000, 'S'),
            };
        };
        $send = static function (int $pid, int $signal) use (&$signals): bool {
            $signals[] = [$pid, $signal];

            return true;
        };
        $process = self::createStub(Process::class);
        $process->method('getPid')->willReturn(self::CONSUMER);
        $end = new ContainerEnd(new ConsumerProcess($process, $clock, $entryOf, $send), $clock, $entryOf, $send);

        self::assertFalse($end->killedWithItsWorkers([]));
        self::assertSame([[self::CONSUMER, SIGSTOP]], $signals);
        self::assertSame('the consumer PID reads with another start time', $end->refusal());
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

    private function ending(ProcessTable $table): ContainerEnd
    {
        $process = self::createStub(Process::class);
        $process->method('isRunning')->willReturn(true);
        $process->method('getPid')->willReturn(self::CONSUMER);

        return new ContainerEnd(new ConsumerProcess($process, $table->clock, $table->entryOf(...), $table->send(...)), $table->clock, $table->entryOf(...), $table->send(...));
    }
}
