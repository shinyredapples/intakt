<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\ChildStderr;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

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

    public function testALineLongerThanAPipeTakesWholeIsSplitIntoLinesThatEachFitAndNameTheGate(): void
    {
        $lines = explode("\n", rtrim($this->written('cs', str_repeat('x', 5000)), "\n"));

        self::assertCount(2, $lines);
        self::assertSame(4095, strlen($lines[0]));
        self::assertStringStartsWith('[cs] x', $lines[1]);
        self::assertSame(5000, substr_count(implode('', $lines), 'x'));
    }

    public function testWhatFitsNowIsWrittenWithoutWaitingForTheRest(): void
    {
        [$writer, $reader] = $this->pair();
        $stderr = new ChildStderr($writer);
        $stderr->queue('cs', 'warned');

        $stderr->writeWhatFitsNow();
        fclose($writer);

        self::assertSame("[cs] warned\n", stream_get_contents($reader));
    }

    private function written(string $gate, string $errors): string
    {
        [$writer, $reader] = $this->pair();
        $stderr = new ChildStderr($writer);
        $stderr->queue($gate, $errors);
        $stderr->writeTheRest();
        fclose($writer);

        return (string) stream_get_contents($reader);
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
