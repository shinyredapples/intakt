<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Domain\ProjectAdmission;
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
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

#[CoversClass(FillBuildSlotsCommand::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(ProjectAdmission::class)]
final class FillBuildSlotsCommandTest extends TestCase
{
    /** @var list<object> */
    private array $dispatched = [];

    private BufferedOutput $output;

    public function testOneMessageIsQueuedPerConfiguredSlot(): void
    {
        $exit = $this->queueSlots(2, ['alpha' => 20]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertEquals([new FillBuildSlot(1, 'alpha'), new FillBuildSlot(2, 'alpha')], $this->dispatched);
        self::assertStringContainsString('Queued 2 build slot(s)', $this->output->fetch());
    }

    public function testAFillOfTheSoleProjectThatBuildsNamesItSoThePreviousReleaseCanFillTheSlotAfterARollback(): void
    {
        $this->queueSlots(1, ['alpha' => 20]);

        $queued = new PhpSerializer()->decode(new PhpSerializer()->encode(new Envelope($this->dispatched[0])))->getMessage();

        self::assertInstanceOf(FillBuildSlot::class, $queued);
        self::assertSame('alpha', $queued->project);
    }

    public function testEachSlotIsQueuedOnceForEveryProjectThatBuildsSoThePreviousReleaseCanFillItFromTheSecondProjectAfterARollback(): void
    {
        $this->queueSlots(1, ['alpha' => 20, 'beta' => 20]);

        $serializer = new PhpSerializer();
        $queued = array_map(
            static fn (object $message): object => $serializer->decode($serializer->encode(new Envelope($message)))->getMessage(),
            $this->dispatched,
        );

        self::assertEquals([new FillBuildSlot(1, 'alpha'), new FillBuildSlot(1, 'beta')], $queued);
    }

    public function testTheFillsOfEachSlotStartAtTheNextProjectInTurnAndSkipAProjectAtShareZero(): void
    {
        $this->queueSlots(3, ['idle' => 0, 'alpha' => 60, 'beta' => 20]);

        self::assertEquals([
            new FillBuildSlot(1, 'alpha'), new FillBuildSlot(1, 'beta'),
            new FillBuildSlot(2, 'beta'), new FillBuildSlot(2, 'alpha'),
            new FillBuildSlot(3, 'alpha'), new FillBuildSlot(3, 'beta'),
        ], $this->dispatched);
    }

    public function testTheFillsNameNoProjectWhenNoProjectBuilds(): void
    {
        $this->queueSlots(1, ['idle' => 0]);

        self::assertEquals([new FillBuildSlot(1)], $this->dispatched);
    }

    /**
     * @param array<string, int> $weeklyShares
     */
    private function queueSlots(int $slots, array $weeklyShares): int
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatched[] = $message;

            return new Envelope($message);
        });
        $this->output = new BufferedOutput();
        $command = new FillBuildSlotsCommand($bus, $slots, $weeklyShares);

        return $command(new SymfonyStyle(new ArrayInput([]), $this->output));
    }
}
