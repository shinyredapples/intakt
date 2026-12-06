<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Uid\Uuid;

#[Group('persistence')]
#[CoversClass(LaneTask::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskStateMachine::class)]
#[UsesClass(LaneTaskMarkingStore::class)]
final class LaneTaskPersistenceTest extends KernelTestCase
{
    public function testATaskKeepsItsPlaceAfterItIsLoadedAgain(): void
    {
        $id = $this->storedTaskThatIsBuilding();

        self::assertSame('building', $this->reloaded($id)->place());
    }

    public function testAReloadedTaskTakesTheNextTransitionFromItsStoredPlace(): void
    {
        $id = $this->storedTaskThatIsBuilding();
        $task = $this->reloaded($id);

        self::getContainer()->get('state_machine.lane_task')->apply($task, 'push');
        $this->manager()->flush();

        self::assertSame('pushed', $this->reloaded($id)->place());
    }

    // The row is unique per project and issue, so a rework must move the stored row back instead of adding one.
    public function testAPushedTaskSentBackCanBuildAgainAfterAReload(): void
    {
        $id = $this->storedTaskThatIsBuilding();
        $machine = self::getContainer()->get('state_machine.lane_task');
        $machine->apply($this->reloaded($id), 'push');
        $this->manager()->flush();

        $task = $this->reloaded($id);
        $machine->apply($task, 'send_back');
        $machine->apply($task, 'start');
        $this->manager()->flush();

        self::assertSame('building', $this->reloaded($id)->place());
    }

    public function testATaskKeepsTheWaitOfItsHeadInFlightAfterItIsLoadedAgain(): void
    {
        $id = $this->storedTaskThatIsBuilding();
        $task = $this->reloaded($id);

        $task->recordTheHeadWait(HeadWait::ForReviewer);
        $this->manager()->flush();

        self::assertSame(HeadWait::ForReviewer, $this->reloaded($id)->headWait());
    }

    public function testATaskWithoutAHeadInFlightHasNoHeadWait(): void
    {
        self::assertNull($this->reloaded($this->storedTaskThatIsBuilding())->headWait());
    }

    public function testATaskIsStoredOncePerProjectAndIssue(): void
    {
        $this->storedTaskThatIsBuilding();
        $this->manager()->persist(new LaneTask(Uuid::v7(), 'demo', 4166));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->manager()->flush();
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
    }

    private function storedTaskThatIsBuilding(): Uuid
    {
        $task = new LaneTask(Uuid::v7(), 'demo', 4166);
        self::getContainer()->get('state_machine.lane_task')->apply($task, 'start');
        $this->manager()->persist($task);
        $this->manager()->flush();
        $this->manager()->clear();

        return $task->id();
    }

    private function reloaded(Uuid $id): LaneTask
    {
        $this->manager()->clear();

        return $this->manager()->find(LaneTask::class, $id) ?? self::fail('The task was not stored.');
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
