<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\ChildStderr;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[CoversClass(ChildStderr::class)]
final class ChildStderrTest extends TestCase
{
    public function testEachLineNamesItsGateAndTheLastOneEndsInANewlineToo(): void
    {
        self::assertSame("[audit] first\n[audit] \n[audit] last\n", $this->written('audit', "first\n\nlast"));
    }

    public function testAChildWithoutStderrWritesNothing(): void
    {
        self::assertSame('', $this->written('cs', ''));
    }

    public function testAQueuedLineIsNotWrittenBeforeEveryChildHasEnded(): void
    {
        [$writer, $reader] = $this->pair();
        $stderr = new ChildStderr($writer);
        $stderr->queue('cs', 'warned');
        fclose($writer);

        self::assertSame('', stream_get_contents($reader));
    }

    public function testTheLinesOfTwoGatesGoOutInTheOrderTheirChildrenEnded(): void
    {
        [$writer, $reader] = $this->pair();
        $stderr = new ChildStderr($writer);
        $stderr->queue('secrets', 'first');
        $stderr->queue('cs', 'second');
        $stderr->writeAll();
        fclose($writer);

        self::assertSame("[secrets] first\n[cs] second\n", stream_get_contents($reader));
    }

    public function testSeveralMegabytesOfStderrUnderALowMemoryLimitComeOutWholeTaggedAndInOrder(): void
    {
        $queue = 'use '.ChildStderr::class.'; require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';'
            .' $stderr = new ChildStderr(STDOUT);'
            .' for ($batch = 0; $batch < 6; ++$batch) { $errors = ""; for ($n = 0; $n < 100000; ++$n) { $errors .= "diagnostic $batch-$n\n"; } $stderr->queue("comments", $errors); }'
            .' $stderr->writeAll();';
        $child = new Process([PHP_BINARY, '-d', 'memory_limit=16M', '-r', $queue]);
        $child->run();

        $expected = '';

        for ($batch = 0; $batch < 6; ++$batch) {
            for ($n = 0; $n < 100_000; ++$n) {
                $expected .= '[comments] diagnostic '.$batch.'-'.$n."\n";
            }
        }

        self::assertSame('', $child->getErrorOutput());
        self::assertSame(0, $child->getExitCode());
        self::assertGreaterThan(8 * 1024 * 1024, strlen($expected));
        self::assertTrue($expected === $child->getOutput(), 'The child wrote other stderr than every queued line, tagged and in order.');
    }

    public function testLeadingAndInnerEmptyLinesAreTaggedAndALineLongerThanOneReadStaysOneLine(): void
    {
        $long = str_repeat('x', 200_000);

        self::assertSame("[cs] \n[cs] \n[cs] ".$long."\n[cs] \n[cs] \n[cs] end\n", $this->written('cs', "\n\n".$long."\n\n\nend\n\n"));
    }

    public function testEmptyLinesThatSpanMoreThanOneReadAreEachTagged(): void
    {
        self::assertSame('[cs] a'.str_repeat("\n[cs] ", 140_000)."b\n", $this->written('cs', 'a'.str_repeat("\n", 140_000)."b\n"));
    }

    public function testOneLineOfManyMegabytesUnderALowMemoryLimitComesOutWholeAndTaggedOnce(): void
    {
        $queue = 'use '.ChildStderr::class.'; require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';'
            .' $stderr = new ChildStderr(STDOUT);'
            .' $stderr->queue("comments", str_repeat("y", 12 * 1024 * 1024)."\n");'
            .' $stderr->writeAll();';
        $child = new Process([PHP_BINARY, '-d', 'memory_limit=32M', '-r', $queue]);
        $child->run();

        self::assertSame('', $child->getErrorOutput());
        self::assertSame(0, $child->getExitCode());
        self::assertTrue('[comments] '.str_repeat('y', 12 * 1024 * 1024)."\n" === $child->getOutput(), 'The child wrote other stderr than the one long line, tagged once.');
    }

    public function testQueueingStderrThatTheTemporaryFileCannotHoldFailsInsteadOfKeepingACutRecord(): void
    {
        $child = $this->underAFileSizeLimit(' $stderr->queue("cs", str_repeat("x", 2000000));');

        self::assertSame(255, $child->getExitCode());
        self::assertStringContainsString('Cannot keep the stderr of a gate in the temporary stream.', $child->getErrorOutput());
        self::assertSame('', $child->getOutput());
    }

    public function testACutRecordInTheTemporaryFileFailsTheWriteInsteadOfWaitingForBytesThatNeverCome(): void
    {
        $child = $this->underAFileSizeLimit(' try { $stderr->queue("cs", str_repeat("x", 2000000)); } catch (RuntimeException) {} $stderr->writeAll();');

        self::assertSame(255, $child->getExitCode());
        self::assertStringContainsString('The temporary stream of the gates\' stderr is cut.', $child->getErrorOutput());
    }

    public function testATempDirectoryInsideTheCheckedTreeGetsNoSpillFile(): void
    {
        $tree = Sandbox::empty();

        try {
            self::assertSame([], $this->tempEntriesWhileMegabytesAreQueued($tree->root, $tree->root));
        } finally {
            $tree->remove();
        }
    }

    public function testWithTheTempDirectoryInsideTheCheckedTreeMegabytesOfStderrUnderALowMemoryLimitComeOutWholeAndInOrder(): void
    {
        $tree = Sandbox::empty();

        try {
            $queue = 'use '.ChildStderr::class.'; require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';'
                .' $stderr = ChildStderr::keptOutside('.var_export($tree->root, true).', STDOUT);'
                .' for ($batch = 0; $batch < 8; ++$batch) { $errors = ""; for ($n = 0; $n < 100000; ++$n) { $errors .= "diagnostic $batch-$n\n"; } $stderr->queue("cs", $errors); }'
                .' $stderr->writeAll();';
            $child = new Process([PHP_BINARY, '-d', 'memory_limit=16M', '-d', 'sys_temp_dir='.$tree->root, '-d', 'display_errors=stderr', '-r', $queue], timeout: 30);
            $child->run();
        } finally {
            $tree->remove();
        }

        $expected = '';

        for ($batch = 0; $batch < 8; ++$batch) {
            for ($n = 0; $n < 100_000; ++$n) {
                $expected .= '[cs] diagnostic '.$batch.'-'.$n."\n";
            }
        }

        self::assertSame('', $child->getErrorOutput());
        self::assertSame(0, $child->getExitCode());
        self::assertGreaterThan(16 * 1024 * 1024, strlen($expected));
        self::assertTrue($expected === $child->getOutput(), 'The child wrote other stderr than every queued line, tagged and in order.');
    }

    public function testATempDirectoryOutsideTheCheckedTreeTakesTheSpillFile(): void
    {
        $tree = Sandbox::empty();
        $temp = Sandbox::empty();

        try {
            self::assertCount(1, $this->tempEntriesWhileMegabytesAreQueued($tree->root, $temp->root));
        } finally {
            $tree->remove();
            $temp->remove();
        }
    }

    /**
     * @return list<string>
     */
    private function tempEntriesWhileMegabytesAreQueued(string $tree, string $temp): array
    {
        $run = 'use '.ChildStderr::class.'; require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';'
            .' $stderr = ChildStderr::keptOutside('.var_export($tree, true).', fopen("/dev/null", "w"));'
            .' $stderr->queue("cs", str_repeat("diagnostic\n", 200000));'
            .' echo json_encode(array_values(array_diff((array) scandir(sys_get_temp_dir()), [".", ".."])));'
            .' $stderr->writeAll();';
        $child = new Process([PHP_BINARY, '-d', 'sys_temp_dir='.$temp, '-d', 'display_errors=stderr', '-r', $run]);
        $child->mustRun();
        $entries = json_decode($child->getOutput(), true);
        self::assertIsArray($entries);

        return array_values(array_filter($entries, is_string(...)));
    }

    private function underAFileSizeLimit(string $code): Process
    {
        $run = 'use '.ChildStderr::class.'; require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';'
            .' pcntl_signal(SIGXFSZ, SIG_IGN); posix_setrlimit(POSIX_RLIMIT_FSIZE, 1200000, 1200000) || exit(3);'
            .' $stderr = new ChildStderr(STDOUT);'.$code;
        $child = new Process([PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'display_errors=stderr', '-r', $run]);
        $child->setTimeout(10);
        $child->run();

        return $child;
    }

    private function written(string $gate, string $errors): string
    {
        $written = fopen('php://memory', 'w+');
        self::assertIsResource($written);
        $stderr = new ChildStderr($written);
        $stderr->queue($gate, $errors);
        $stderr->writeAll();
        rewind($written);

        return (string) stream_get_contents($written);
    }

    /**
     * @return array{resource, resource}
     */
    private function pair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);

        return [$pair[0], $pair[1]];
    }
}
