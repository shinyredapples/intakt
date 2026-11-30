<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(CallRecords::class)]
#[UsesClass(RecordedProcess::class)]
#[UsesClass(ScriptDirectory::class)]
#[UsesClass(ScriptedCall::class)]
#[UsesClass(ProcParents::class)]
#[UsesClass(ProcessEntry::class)]
final class CallRecordsTest extends TestCase
{
    private string $directory = '';

    public function testACallRecordedThroughTheScriptDirectoryIsReadBackAsOneCompletedCall(): void
    {
        $script = new ScriptDirectory($this->directory, new MockClock('@1000'));
        $script->arm(0.0, [['content_type' => 'text/plain', 'body' => 'ok']]);
        $script->callEnded($script->callStarted());

        $calls = CallRecords::in($this->directory);

        self::assertSame([1, 1], [$calls->started(), $calls->ended()]);
        self::assertEquals([RecordedProcess::current()], $calls->workers());
    }

    public function testTwoCallsThatRanAtTheSameMomentOverlap(): void
    {
        $this->record('1.start', ['pid' => 100, 'at' => 1.0]);
        $this->record('1.end', ['pid' => 100, 'at' => 3.0]);
        $this->record('2.start', ['pid' => 101, 'at' => 2.0]);
        $this->record('2.end', ['pid' => 101, 'at' => 4.0]);

        $calls = CallRecords::in($this->directory);

        self::assertSame([2, 2, 2], [$calls->started(), $calls->ended(), $calls->mostAtOnce()]);
        self::assertSame([100, 101], $calls->processes());
    }

    public function testACallThatBeganAsAnotherEndedDoesNotOverlapIt(): void
    {
        $this->record('1.start', ['pid' => 100, 'at' => 1.0]);
        $this->record('1.end', ['pid' => 100, 'at' => 2.0]);
        $this->record('2.start', ['pid' => 100, 'at' => 2.0]);
        $this->record('2.end', ['pid' => 100, 'at' => 3.0]);

        self::assertSame(1, CallRecords::in($this->directory)->mostAtOnce());
    }

    public function testACallWithoutAnEndCountsAsRunningToTheEnd(): void
    {
        $this->record('1.start', ['pid' => 100, 'at' => 1.0]);
        $this->record('2.start', ['pid' => 101, 'at' => 5.0]);
        $this->record('2.end', ['pid' => 101, 'at' => 6.0]);

        $calls = CallRecords::in($this->directory);

        self::assertSame([2, 1, 2], [$calls->started(), $calls->ended(), $calls->mostAtOnce()]);
    }

    public function testADirectoryWithoutCallsHoldsNothing(): void
    {
        $calls = CallRecords::in($this->directory);

        self::assertSame([0, 0, 0], [$calls->started(), $calls->ended(), $calls->mostAtOnce()]);
    }

    public function testEachWorkerIsNamedOnceByItsNumberAndStart(): void
    {
        $this->record('1.start', ['pid' => 100, 'at' => 1.0, 'start' => 7]);
        $this->record('2.start', ['pid' => 100, 'at' => 2.0, 'start' => 7]);
        $this->record('3.start', ['pid' => 100, 'at' => 3.0, 'start' => 9]);

        self::assertEquals([new RecordedProcess(100, 7), new RecordedProcess(100, 9)], CallRecords::in($this->directory)->workers());
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-calls-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    // Written in the format ScriptDirectory publishes, so a call can come from any PID and moment.
    /**
     * @param array{pid: int, at: float, start?: int} $fields
     */
    private function record(string $name, array $fields): void
    {
        file_put_contents($this->directory.'/'.$name, json_encode(['call' => (int) $name, 'start' => 1, ...$fields], JSON_THROW_ON_ERROR));
    }
}
