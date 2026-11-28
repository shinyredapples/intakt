<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Domain\LaneProject;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotsCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[CoversClass(FillBuildSlotsCommand::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(LaneProject::class)]
final class FillBuildSlotsCommandTest extends TestCase
{
    /** @var list<object> */
    private array $queued = [];

    public function testOneFillIsQueuedForEachConfiguredSlotWithTheProjectsRemoteAndImage(): void
    {
        $tester = $this->tester(2, ['project' => 'alpha', '--remote' => 'https://example.test/alpha.git', '--image' => 'intakt-job/alpha:build']);

        $lane = new LaneProject('alpha', 'https://example.test/alpha.git', 'intakt-job/alpha:build');
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertEquals([new FillBuildSlot(1, $lane), new FillBuildSlot(2, $lane)], $this->queued);
        self::assertSame("queued a fill of build slot 1\nqueued a fill of build slot 2\n", $tester->getDisplay());
    }

    public function testASingleSlotQueuesOneFill(): void
    {
        (void) $this->tester(1, ['project' => 'alpha', '--remote' => 'https://example.test/alpha.git', '--image' => 'intakt-job/alpha:build']);

        self::assertCount(1, $this->queued);
    }

    public function testAFillWithoutARemoteIsRefusedAndQueuesNothing(): void
    {
        $tester = $this->tester(2, ['project' => 'alpha', '--image' => 'intakt-job/alpha:build']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The --remote option is required.', $tester->getDisplay());
        self::assertSame([], $this->queued);
    }

    public function testAFillWithABlankImageIsRefusedAndQueuesNothing(): void
    {
        $tester = $this->tester(2, ['project' => 'alpha', '--remote' => 'https://example.test/alpha.git', '--image' => ' ']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The --image option is required.', $tester->getDisplay());
        self::assertSame([], $this->queued);
    }

    public function testASlotCountBelowOneIsRefusedAndQueuesNothing(): void
    {
        $tester = $this->tester(0, ['project' => 'alpha', '--remote' => 'https://example.test/alpha.git', '--image' => 'intakt-job/alpha:build']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The parameter intakt.build.slots is 0; it must be a whole number of at least 1.', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame([], $this->queued);
    }

    /**
     * @param array<string, string> $input
     */
    private function tester(int $slots, array $input): CommandTester
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->queued[] = $message;

            return new Envelope($message);
        });
        $application = new Application();
        $application->addCommand(new FillBuildSlotsCommand($bus, $slots));
        $tester = new CommandTester($application->find('intakt:lanes:fill'));
        $tester->execute($input);

        return $tester;
    }
}
