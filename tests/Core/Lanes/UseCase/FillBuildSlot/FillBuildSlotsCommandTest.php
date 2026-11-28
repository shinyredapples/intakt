<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Build\Contract\TaskBuildEnd;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\LaneProject;
use Intakt\Core\Lanes\Domain\PassedOverTask;
use Intakt\Core\Lanes\Domain\PushedTask;
use Intakt\Core\Lanes\Domain\SlotPlace;
use Intakt\Core\Lanes\Domain\SlotTask;
use Intakt\Core\Lanes\Domain\SlotTransition;
use Intakt\Core\Lanes\Infrastructure\BuildSlotStateMachine;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\BuildSlots;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotsCommand;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\WorkflowInterface;

// On the install's database, because the command forgets the passed-over tasks the slots stored there.
#[Group('persistence')]
#[CoversClass(FillBuildSlotsCommand::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(LaneProject::class)]
#[UsesClass(BuildSlots::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(PassedOverTask::class)]
#[UsesClass(PushedTask::class)]
#[UsesClass(SlotPlace::class)]
#[UsesClass(SlotTask::class)]
#[UsesClass(SlotTransition::class)]
#[UsesClass(BuildSlotStateMachine::class)]
#[UsesClass(TaskBuildEnd::class)]
final class FillBuildSlotsCommandTest extends KernelTestCase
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
        $this->tester(1, ['project' => 'alpha', '--remote' => 'https://example.test/alpha.git', '--image' => 'intakt-job/alpha:build']);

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

    #[TestWith(['https://user:placeholder-secret@example.test/alpha.git'])]
    #[TestWith(['https://placeholder-secret@example.test/alpha.git'])]
    #[TestWith(['https://example.test/alpha.git?access=placeholder-secret'])]
    #[TestWith(['https://example.test/alpha.git#placeholder-secret'])]
    #[TestWith(['user:placeholder-secret@example.test:alpha.git'])]
    #[TestWith(['git@example.test:alpha.git'])]
    #[TestWith(['/repos/alpha with space@x.git'])]
    #[TestWith(['https://example.test/alpha.git?access=placeholder-secret%xx'])]
    #[TestWith(['https://example.test/alpha.git#placeholder-secret%xx'])]
    #[TestWith(['https://example.test/alpha.git?access=placeholder secret'])]
    #[TestWith(['https://example.test/al pha.git?access=placeholder-secret'])]
    #[TestWith(['https://example.test/alpha.git?a=[placeholder-secret]'])]
    #[TestWith(['https://example.test/al pha.git'])]
    #[TestWith(['/repos/alpha with space.git?access=placeholder-secret'])]
    #[TestWith(['/repos/alpha with space.git#placeholder-secret'])]
    #[TestWith(['/repos/alpha.git?access=placeholder-secret'])]
    #[TestWith(['/repos/alpha.git#placeholder-secret'])]
    public function testARemoteThatMayCarryCredentialsIsRefusedQueuesNothingAndIsNotShown(string $remote): void
    {
        $tester = $this->tester(2, ['project' => 'alpha', '--remote' => $remote, '--image' => 'intakt-job/alpha:build']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The --remote option must not carry credentials', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertStringNotContainsString('placeholder-secret', $tester->getDisplay());
        self::assertSame([], $this->queued);
    }

    #[TestWith(['https://github.com/acme/alpha.git'])]
    #[TestWith(['file:///repos/alpha.git'])]
    #[TestWith(['/repos/alpha.git'])]
    #[TestWith(['/repos/alpha with space.git'])]
    public function testARemoteWithoutCredentialsIsQueued(string $remote): void
    {
        $tester = $this->tester(1, ['project' => 'alpha', '--remote' => $remote, '--image' => 'intakt-job/alpha:build']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertEquals([new FillBuildSlot(1, new LaneProject('alpha', $remote, 'intakt-job/alpha:build'))], $this->queued);
    }

    public function testAFillForgetsTheProjectsPassedOverTasksSoTheSlotsMayBuildThemAgain(): void
    {
        $this->passOver(new LaneProject('alpha', 'https://example.test/alpha.git', 'intakt-job/alpha:build'), 7);
        $this->passOver(new LaneProject('beta', 'https://example.test/beta.git', 'intakt-job/beta:build'), 8);

        $tester = $this->tester(1, ['project' => 'alpha', '--remote' => 'https://example.test/alpha.git', '--image' => 'intakt-job/alpha:build']);

        self::assertStringStartsWith("forgot 1 passed-over task(s) of project alpha, so the slots may build them again\n", $tester->getDisplay());
        self::assertSame([], $this->slots()->passedOverIn('alpha'));
        self::assertSame([8], $this->slots()->passedOverIn('beta'));
    }

    public function testAFillKeepsTheTasksASlotPushedSoNoSlotBuildsThemAgain(): void
    {
        $lane = new LaneProject('alpha', 'https://example.test/alpha.git', 'intakt-job/alpha:build');
        $slots = $this->slots();
        $slot = $slots->numbered(1);
        self::assertTrue($slots->take($slot, new SlotTask($lane, 7)));
        $slots->move($slot, SlotTransition::Start);
        $slots->finish($slot, new SlotTask($lane, 7), TaskBuildEnd::pushed());

        $tester = $this->tester(1, ['project' => 'alpha', '--remote' => 'https://example.test/alpha.git', '--image' => 'intakt-job/alpha:build']);

        self::assertSame("queued a fill of build slot 1\n", $tester->getDisplay());
        self::assertSame([7], $this->slots()->pushedIn('alpha'));
    }

    public function testARefusedFillForgetsNoPassedOverTask(): void
    {
        $this->passOver(new LaneProject('alpha', 'https://example.test/alpha.git', 'intakt-job/alpha:build'), 7);

        $this->tester(1, ['project' => 'alpha', '--remote' => 'https://example.test/alpha.git', '--image' => '']);

        self::assertSame([7], $this->slots()->passedOverIn('alpha'));
    }

    protected function setUp(): void
    {
        $manager = $this->registry()->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $tool = new SchemaTool($manager);
        $tool->dropDatabase();
        $tool->createSchema($manager->getMetadataFactory()->getAllMetadata());
    }

    private function passOver(LaneProject $lane, int $task): void
    {
        $slots = $this->slots();
        $slot = $slots->numbered($task);
        self::assertTrue($slots->take($slot, new SlotTask($lane, $task)));
        $slots->move($slot, SlotTransition::Start);
        $slots->finish($slot, new SlotTask($lane, $task), TaskBuildEnd::unpushed('its check failed'));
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
        $application->addCommand(new FillBuildSlotsCommand($bus, $this->slots(), $slots));
        $tester = new CommandTester($application->find('intakt:lanes:fill'));
        $tester->execute($input);

        return $tester;
    }

    private function slots(): BuildSlots
    {
        $machine = self::getContainer()->get('state_machine.build_slot');
        self::assertInstanceOf(WorkflowInterface::class, $machine);

        return new BuildSlots($this->registry(), $machine);
    }

    private function registry(): ManagerRegistry
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        return $registry;
    }
}
