<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotsCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[CoversClass(FillBuildSlotsCommand::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(ProjectsWithAShare::class)]
final class FillBuildSlotsCommandTest extends TestCase
{
    /** @var list<object> */
    private array $dispatched = [];

    private BufferedOutput $output;

    /** @var array<int|string, int> */
    private array $shares = ['demo' => 100];

    public function testOneMessagePerConfiguredSlotIsQueuedForTheProject(): void
    {
        $exit = $this->queueSlots('demo', 2);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertEquals([new FillBuildSlot('demo', 1), new FillBuildSlot('demo', 2)], $this->dispatched);
        self::assertStringContainsString('Queued 2 fill(s) for 2 build slot(s)', $this->output->fetch());
    }

    public function testTheFillCommandQueuesOneFillPerSlotForEveryProjectWithAShareAboveZero(): void
    {
        $this->shares = ['demo' => 60, '7' => 40, 'paused' => 0];

        $exit = $this->queueSlots('demo', 2);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertEquals([new FillBuildSlot('demo', 1), new FillBuildSlot('7', 1), new FillBuildSlot('demo', 2), new FillBuildSlot('7', 2)], $this->dispatched);
        self::assertStringContainsString('Queued 4 fill(s) for 2 build slot(s), one per slot for each of 2', $this->output->fetch());
    }

    public function testAProjectThatIsNotConfiguredQueuesNothing(): void
    {
        $exit = $this->queueSlots('unknown', 2);

        self::assertSame(Command::FAILURE, $exit);
        self::assertSame([], $this->dispatched);
        self::assertStringContainsString('No project named "unknown" is configured.', $this->output->fetch());
    }

    private function queueSlots(string $project, int $slots): int
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatched[] = $message;

            return new Envelope($message);
        });
        $this->output = new BufferedOutput();
        $command = new FillBuildSlotsCommand($bus, $slots, ['demo' => ['repository' => 'repos/demo']], $this->shares);

        return $command(new SymfonyStyle(new ArrayInput([]), $this->output), $project);
    }
}
