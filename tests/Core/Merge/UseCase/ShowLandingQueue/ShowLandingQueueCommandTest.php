<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\ShowLandingQueue;

use DateTimeImmutable;
use Intakt\Core\Merge\Contract\LandingBoard;
use Intakt\Core\Merge\Contract\LandingBoards;
use Intakt\Core\Merge\Contract\LandingHead;
use Intakt\Core\Merge\UseCase\ShowLandingQueue\ShowLandingQueueCommand;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

#[CoversClass(ShowLandingQueueCommand::class)]
#[UsesClass(LandingBoard::class)]
#[UsesClass(LandingHead::class)]
final class ShowLandingQueueCommandTest extends TestCase
{
    private BufferedOutput $output;

    public function testTheHolderAndTheWaitingHeadsArePrintedOldestFirst(): void
    {
        $board = new LandingBoard(
            new LandingHead(new ChangeId('7'), new CommitId(str_repeat('a', 40)), new DateTimeImmutable('2026-12-19 10:00:00'), new DateTimeImmutable('2026-12-19 10:01:00')),
            [new LandingHead(new ChangeId('8'), new CommitId(str_repeat('b', 40)), new DateTimeImmutable('2026-12-19 10:00:30'))],
        );

        self::assertSame(Command::SUCCESS, $this->show($board, 'alpha'));
        self::assertSame("Landing: #7 at aaaaaaaaaaaa, ready 2026-12-19 10:00:00 UTC, since 2026-12-19 10:01:00 UTC\nWaiting to land: #8 at bbbbbbbbbbbb, ready 2026-12-19 10:00:30 UTC\n", $this->output->fetch());
    }

    public function testAFreeSlotWithNothingWaitingSaysSo(): void
    {
        self::assertSame(Command::SUCCESS, $this->show(LandingBoard::empty(), 'alpha'));
        self::assertSame("Landing: nothing\nWaiting to land: none\n", $this->output->fetch());
    }

    public function testAnUnknownProjectIsRefused(): void
    {
        self::assertSame(Command::FAILURE, $this->show(LandingBoard::empty(), 'unknown'));
        self::assertStringContainsString('No project named "unknown" is configured.', $this->output->fetch());
    }

    private function show(LandingBoard $board, string $project): int
    {
        $boards = self::createStub(LandingBoards::class);
        $boards->method('of')->willReturn($board);
        $this->output = new BufferedOutput();

        return new ShowLandingQueueCommand($boards, ['alpha' => ['repository' => 'repos/alpha']])(new SymfonyStyle(new ArrayInput([]), $this->output), $project);
    }
}
