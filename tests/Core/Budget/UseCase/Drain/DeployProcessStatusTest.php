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
        $line = substr($this->statLine('php', 'Z', 2), 0, -strlen(" 0\n"));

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

    private function statLine(string $command, string $state, int $threads): string
    {
        return sprintf("4242 (%s) %s 1 77 77 0 -1 0 0 0 0 0 0 0 0 0 20 0 %d 0\n", $command, $state, $threads);
    }
}
