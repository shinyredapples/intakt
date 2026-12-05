<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(CallRecords::class)]
#[UsesClass(ScriptedCall::class)]
#[UsesClass(ScriptDirectory::class)]
#[UsesClass(RecordedProcess::class)]
#[UsesClass(ProcParents::class)]
#[UsesClass(ProcessEntry::class)]
final class CallRecordsTest extends TestCase
{
    public function testCallsThatOverlapAreCountedAtOnce(): void
    {
        $records = new CallRecords([new ScriptedCall(1, 10, 5, 100.0, 103.0), new ScriptedCall(2, 11, 5, 101.0, 104.0), new ScriptedCall(3, 10, 5, 102.0, 105.0)]);

        self::assertSame(3, $records->mostAtOnce());
    }

    public function testACallThatStartsWhenAnotherEndsDoesNotOverlapIt(): void
    {
        $records = new CallRecords([new ScriptedCall(1, 10, 5, 100.0, 102.0), new ScriptedCall(2, 10, 5, 102.0, 104.0)]);

        self::assertSame(1, $records->mostAtOnce());
    }

    public function testACallThatHasNotEndedKeepsRunningForTheRest(): void
    {
        $records = new CallRecords([new ScriptedCall(1, 10, 5, 100.0, null), new ScriptedCall(2, 11, 5, 500.0, 501.0)]);

        self::assertSame(2, $records->mostAtOnce());
    }

    public function testACallThatEndsAtTheMomentItStartsStillRan(): void
    {
        self::assertSame(1, new CallRecords([new ScriptedCall(1, 10, 5, 100.0, 100.0)])->mostAtOnce());
    }

    public function testACallThatEndsAtTheMomentItStartsOverlapsACallStillRunning(): void
    {
        $records = new CallRecords([new ScriptedCall(1, 10, 5, 99.0, 101.0), new ScriptedCall(2, 11, 5, 100.0, 100.0)]);

        self::assertSame(2, $records->mostAtOnce());
    }

    public function testTheSoleCallOfAScriptDirectoryThatEndedAtOnceRan(): void
    {
        $path = new Filesystem()->tempnam(sys_get_temp_dir(), 'records-');
        new Filesystem()->remove($path);
        new Filesystem()->mkdir($path);
        $scripts = new ScriptDirectory($path, new MockClock('@1000'));
        $scripts->callEnded($scripts->callStarted());

        try {
            self::assertSame(1, CallRecords::in($scripts)->mostAtOnce());
        } finally {
            new Filesystem()->remove($path);
        }
    }

    public function testNoCallsMeansNothingRanAtOnce(): void
    {
        self::assertSame([0, 0, 0], [new CallRecords([])->count(), new CallRecords([])->mostAtOnce(), new CallRecords([])->processes()]);
    }

    public function testProcessesAreToldApartByPidAndStartTime(): void
    {
        $records = new CallRecords([new ScriptedCall(1, 10, 5, 1.0, 2.0), new ScriptedCall(2, 10, 5, 1.0, 2.0), new ScriptedCall(3, 10, 6, 1.0, 2.0), new ScriptedCall(4, 11, 5, 1.0, 2.0)]);

        self::assertSame([4, 3], [$records->count(), $records->processes()]);
    }

    public function testTheRecordsOfAScriptDirectoryAreRead(): void
    {
        $path = new Filesystem()->tempnam(sys_get_temp_dir(), 'records-');
        new Filesystem()->remove($path);
        new Filesystem()->mkdir($path);
        $clock = new MockClock('@1000');
        $scripts = new ScriptDirectory($path, $clock);
        $call = $scripts->callStarted();
        $clock->sleep(2);
        $scripts->callEnded($call);

        try {
            self::assertSame([1, 1, 1], [CallRecords::in($scripts)->count(), CallRecords::in($scripts)->mostAtOnce(), CallRecords::in($scripts)->processes()]);
        } finally {
            new Filesystem()->remove($path);
        }
    }
}
