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
