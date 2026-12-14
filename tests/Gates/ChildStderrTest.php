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

    public function testStderrLargerThanTheMemoryPartOfTheQueueComesOutWhole(): void
    {
        $errors = str_repeat("diagnostic\n", 300_000);

        self::assertSame(str_repeat("[comments] diagnostic\n", 300_000), $this->written('comments', $errors));
    }

    private function written(string $gate, string $errors): string
    {
        [$writer, $reader] = $this->pair();
        $stderr = new ChildStderr($writer);
        $stderr->queue($gate, $errors);
        $stderr->writeAll();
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
