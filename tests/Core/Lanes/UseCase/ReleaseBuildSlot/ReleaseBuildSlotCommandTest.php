<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\ReleaseBuildSlot;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlotCommand;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlotInput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// The slots on a SQLite database in memory, because the command reads which slot holds the task before it queues the release.
#[Group('persistence')]
#[CoversClass(ReleaseBuildSlotCommand::class)]
#[UsesClass(ReleaseBuildSlotInput::class)]
#[UsesClass(ReleaseBuildSlot::class)]
#[UsesClass(BuildSlots::class)]
final class ReleaseBuildSlotCommandTest extends TestCase
{
    /** @var list<object> */
    private array $dispatched = [];

    private BufferedOutput $output;

    private Connection $connection;

    public function testTheReleaseOfTheSlotHoldingTheTaskIsQueuedWithTheReason(): void
    {
        $exit = $this->release('demo', 7, '  The project image does not build. ');

        self::assertSame(Command::SUCCESS, $exit);
        self::assertEquals([new ReleaseBuildSlot('demo', 2, 7, 'The project image does not build.')], $this->dispatched);
        self::assertStringContainsString('Queued the release of build slot 2; a queue worker parks task #7 and fills the slot with the next task of its order. Task #7 waits: The project image does not build.', $this->printed());
    }

    public function testAProjectThatIsNotConfiguredQueuesNothing(): void
    {
        $exit = $this->release('unknown', 7, 'The project image does not build.');

        self::assertSame(Command::FAILURE, $exit);
        self::assertSame([], $this->dispatched);
        self::assertStringContainsString('No project named "unknown" is configured.', $this->output->fetch());
    }

    #[TestWith([''], 'empty')]
    #[TestWith(['   '], 'only spaces')]
    public function testAReleaseWithoutAReasonQueuesNothing(string $reason): void
    {
        $exit = $this->release('demo', 7, $reason);

        self::assertSame(Command::FAILURE, $exit);
        self::assertSame([], $this->dispatched);
        self::assertStringContainsString('Say why task #7 cannot start', $this->output->fetch());
    }

    #[TestWith(['demo', 9], 'a task no slot holds')]
    #[TestWith(['other', 7], 'the same number in another project')]
    public function testATaskThatHoldsNoSlotQueuesNothing(string $project, int $task): void
    {
        $exit = $this->release($project, $task, 'The project image does not build.');

        self::assertSame(Command::FAILURE, $exit);
        self::assertSame([], $this->dispatched);
        self::assertStringContainsString(sprintf('Task #%d of project %s holds no build slot.', $task, $project), $this->output->fetch());
    }

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE lane_task (id CHAR(36) NOT NULL, project VARCHAR(255) NOT NULL, task INTEGER NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE build_slot (number BIGINT NOT NULL, task CHAR(36) DEFAULT NULL)');
        $this->connection->executeStatement("INSERT INTO lane_task (id, project, task) VALUES ('a', 'demo', 7), ('b', 'other', 8)");
        $this->connection->executeStatement("INSERT INTO build_slot (number, task) VALUES (1, 'b'), (2, 'a'), (3, NULL)");
    }

    private function release(string $project, int $task, string $reason): int
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatched[] = $message;

            return new Envelope($message);
        });
        $this->output = new BufferedOutput();
        $input = new ReleaseBuildSlotInput();
        $input->project = $project;
        $input->task = $task;
        $input->reason = $reason;
        $command = new ReleaseBuildSlotCommand($bus, new BuildSlots($this->connection), ['demo' => ['repository' => 'repos/demo'], 'other' => ['repository' => 'repos/other']]);

        return $command(new SymfonyStyle(new ArrayInput([]), $this->output), $input);
    }

    // The box wraps and indents its lines, so they are read as one line of words.
    private function printed(): string
    {
        return trim((string) preg_replace('/\s+/', ' ', str_replace('[OK]', '', $this->output->fetch())));
    }
}
