<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\UseCase\Drain\DeployProcessStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(DeployProcessStatus::class)]
final class DeployProcessStatusTest extends TestCase
{
    public function testTheGroupIsReadPastACommandNameWithSpacesAndParentheses(): void
    {
        $status = DeployProcessStatus::ofStatLine($this->statLine('a ) (b', 'S', 1));

        self::assertSame(77, $status?->group);
    }

    public function testTheSessionAndTheStartTimeAreReadPastACommandNameWithSpacesAndParentheses(): void
    {
        $status = DeployProcessStatus::ofStatLine($this->statLine('a ) (b', 'S', 1));

        self::assertSame([78, 4711], [$status?->session, $status?->start]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linesWithoutAStartTime(): iterable
    {
        yield 'a line that ends at the thread count' => ["4242 (php) S 1 77 78 0 -1 0 0 0 0 0 0 0 0 0 20 0 1\n"];
        yield 'a line that ends before the start time' => ["4242 (php) S 1 77 78 0 -1 0 0 0 0 0 0 0 0 0 20 0 1 0\n"];
        yield 'a start time that is no number' => ["4242 (php) S 1 77 78 0 -1 0 0 0 0 0 0 0 0 0 20 0 1 0 soon 0\n"];
    }

    #[DataProvider('linesWithoutAStartTime')]
    public function testALineWithoutAReadableStartTimeGivesNoStartTime(string $line): void
    {
        $status = DeployProcessStatus::ofStatLine($line);

        self::assertSame([77, 78], [$status?->group, $status?->session]);
        self::assertNull($status?->start);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function zombies(): iterable
    {
        yield 'state Z with one thread' => ['Z', 1];
        yield 'state X with one thread' => ['X', 1];
    }

    #[DataProvider('zombies')]
    public function testAProcessInStateZOrXWithOneThreadIsAZombie(string $state, int $threads): void
    {
        self::assertTrue(DeployProcessStatus::ofStatLine($this->statLine('php', $state, $threads))?->isZombie());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function processesThatMayRun(): iterable
    {
        yield 'state Z with two threads' => ['Z', 2];
        yield 'state X with two threads' => ['X', 2];
        yield 'state S with one thread' => ['S', 1];
        yield 'state R with one thread' => ['R', 1];
    }

    #[DataProvider('processesThatMayRun')]
    public function testAProcessThatMayStillRunIsNoZombie(string $state, int $threads): void
    {
        self::assertFalse(DeployProcessStatus::ofStatLine($this->statLine('php', $state, $threads))?->isZombie());
    }

    public function testTheLastFieldOfALineIsReadAsTheThreadCount(): void
    {
        $line = substr($this->statLine('php', 'Z', 2), 0, -strlen(" 0 4711 0\n"));

        self::assertFalse(DeployProcessStatus::ofStatLine($line)?->isZombie());
    }

    public function testALineThatEndsBeforeTheThreadCountIsNotRead(): void
    {
        self::assertNull(DeployProcessStatus::ofStatLine("4242 (php) Z 1 77 77 0 -1 0 0 0 0 0 0 0 0 0 20 0\n"));
    }

    public function testALineWithAThreadCountThatIsNoNumberIsNotRead(): void
    {
        self::assertNull(DeployProcessStatus::ofStatLine("4242 (php) Z 1 77 77 0 -1 0 0 0 0 0 0 0 0 0 20 0 two 0\n"));
    }

    public function testALineWithSessionMinusOneIsOfAProcessBeingReaped(): void
    {
        self::assertTrue(DeployProcessStatus::ofStatLine("4242 (php) X 0 -1 -1 0 -1 0 0 0 0 0 0 0 0 0 20 0 0 0 4711 0\n")?->isBeingReaped());
        self::assertFalse(DeployProcessStatus::ofStatLine($this->statLine('php', 'Z', 1))?->isBeingReaped());
    }

    public function testAProcessInTheSameSessionWithTheSameStartTimeIsTheSameProcessAlsoInAnotherGroup(): void
    {
        $found = DeployProcessStatus::ofStatLine("4242 (php) S 1 77 78 0 -1 0 0 0 0 0 0 0 0 0 20 0 1 0 4711 0\n");
        $now = DeployProcessStatus::ofStatLine("4242 (php) S 1 79 78 0 -1 0 0 0 0 0 0 0 0 0 20 0 1 0 4711 0\n");
        self::assertInstanceOf(DeployProcessStatus::class, $found);
        self::assertInstanceOf(DeployProcessStatus::class, $now);

        self::assertTrue($now->isTheSameProcessAs($found));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherProcesses(): iterable
    {
        yield 'the same start time in another session' => ["4242 (php) S 1 4242 4242 0 -1 0 0 0 0 0 0 0 0 0 20 0 1 0 4711 0\n"];
        yield 'another start time in the same session' => ["4242 (php) S 1 77 78 0 -1 0 0 0 0 0 0 0 0 0 20 0 1 0 4712 0\n"];
        yield 'no start time in the same session' => ["4242 (php) S 1 77 78 0 -1 0 0 0 0 0 0 0 0 0 20 0 1\n"];
    }

    #[DataProvider('otherProcesses')]
    public function testAProcessWithAnotherSessionOrStartTimeIsAnotherProcess(string $line): void
    {
        $found = DeployProcessStatus::ofStatLine($this->statLine('php', 'S', 1));
        $now = DeployProcessStatus::ofStatLine($line);
        self::assertInstanceOf(DeployProcessStatus::class, $found);
        self::assertInstanceOf(DeployProcessStatus::class, $now);

        self::assertFalse($now->isTheSameProcessAs($found));
    }

    private function statLine(string $command, string $state, int $threads): string
    {
        return sprintf("4242 (%s) %s 1 77 78 0 -1 0 0 0 0 0 0 0 0 0 20 0 %d 0 4711 0\n", $command, $state, $threads);
    }
}
