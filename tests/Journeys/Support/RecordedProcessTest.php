<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[CoversClass(RecordedProcess::class)]
#[UsesClass(ProcParents::class)]
#[UsesClass(ProcessEntry::class)]
final class RecordedProcessTest extends TestCase
{
    public function testTheRecordedProcessStillRunsWhileItRuns(): void
    {
        self::assertTrue($this->current()->stillRuns());
    }

    public function testTheCurrentProcessIsRecordedWithItsNumberAndStartTime(): void
    {
        self::assertEquals(new RecordedProcess((int) getmypid(), (int) new ProcParents()->startOf((int) getmypid())), RecordedProcess::current());
    }

    // The number of a worker whose call ended long ago, given since to another process that started later.
    public function testAProcessThatGotTheRecordedNumberLaterIsNotTheRecordedProcess(): void
    {
        $now = $this->current();

        self::assertFalse(new RecordedProcess($now->pid, $now->started - 1)->stillRuns());
    }

    public function testOnlyTheRecordedProcessInStateTIsStopped(): void
    {
        $recorded = new RecordedProcess(200, 5);

        self::assertTrue($recorded->isStoppedIn(new ProcessEntry(1, 5, 'T')));
        self::assertFalse($recorded->isStoppedIn(new ProcessEntry(1, 5, 'Z')));
        self::assertFalse($recorded->isStoppedIn(new ProcessEntry(1, 6, 'T')));
        self::assertFalse($recorded->isStoppedIn(null));
    }

    public function testARecordedProcessNamesWhatItsEntryReadAs(): void
    {
        $recorded = new RecordedProcess(200, 5);

        self::assertSame('PID 200 is gone', $recorded->readAs(null));
        self::assertSame('PID 200 belongs to another process', $recorded->readAs(new ProcessEntry(1, 6, 'S')));
        self::assertSame('PID 200 has the state S and the parent 1', $recorded->readAs(new ProcessEntry(1, 5, 'S')));
    }

    public function testAProcessThatEndedNoLongerRuns(): void
    {
        $process = new Process(['sleep', '30']);
        $process->start();
        $pid = (int) $process->getPid();
        // Read while the child lives, so the check after its end asks about the same process.
        $recorded = new RecordedProcess($pid, (int) new ProcParents()->startOf($pid));
        $process->stop(0);

        self::assertFalse($recorded->stillRuns());
    }

    private function current(): RecordedProcess
    {
        $current = RecordedProcess::current();
        self::assertNotNull($current);

        return $current;
    }
}
