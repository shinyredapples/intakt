<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Build\Contract\TaskBuildEnd;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\PassedOverTask;
use Intakt\Core\Lanes\Domain\PushedTask;
use Intakt\Core\Lanes\Domain\SlotPlace;
use Intakt\Core\Lanes\Domain\SlotTask;
use Intakt\Core\Lanes\Domain\SlotTransition;
use LogicException;
use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;

// Every move of a slot goes through the state machine and is stored at once, so its row always says where the slot's task stands.
final readonly class BuildSlots
{
    public function __construct(
        private ManagerRegistry $doctrine,
        #[Target(LanesServices::BUILD_SLOT_MACHINE)]
        private WorkflowInterface $machine,
    ) {
    }

    // Read again from the database, because other workers write the rows and a worker keeps its manager between messages.
    public function numbered(int $number): BuildSlot
    {
        $manager = $this->manager();
        $slot = $manager->find(BuildSlot::class, $number);

        if ($slot instanceof BuildSlot) {
            $manager->refresh($slot);

            return $slot;
        }

        $slot = new BuildSlot($number);
        $manager->persist($slot);
        $manager->flush();

        return $slot;
    }

    /**
     * @return list<int>
     */
    public function tasksHeldIn(string $project): array
    {
        $tasks = $this->manager()->createQueryBuilder()
            ->select('slot.task')
            ->from(BuildSlot::class, 'slot')
            ->where('slot.project = :project')
            ->andWhere('slot.task IS NOT NULL')
            ->setParameter('project', $project)
            ->getQuery()
            ->getSingleColumnResult();

        return array_values(array_map(static fn (mixed $task): int => is_numeric($task) ? (int) $task : throw new LogicException('A build slot holds a task that is no number.'), $tasks));
    }

    // False when the database refused the claim because another slot holds the task's branch, or when the task is settled. The settled tasks are read after the claim's write and inside its transaction: the branch's unique key lets the write through only once the slot that held the task has committed the flush that frees it, and that flush stores the task's record, so the read cannot miss a record written while this slot was reading the intake. A refused claim is rolled back and the manager reset, so the slot must be read again.
    #[NoDiscard('a refused claim leaves the slot free and must be read again')]
    public function take(BuildSlot $slot, SlotTask $task): bool
    {
        $slot->hold($task);
        $this->machine->apply($slot, SlotTransition::Take->value);
        $connection = $this->manager()->getConnection();
        $connection->beginTransaction();

        try {
            $this->manager()->flush();
            $refused = in_array($task->number, $this->settledIn($task->lane->project), true);
        } catch (UniqueConstraintViolationException) {
            $refused = true;
        }

        if ($refused) {
            $connection->rollBack();
            $this->doctrine->resetManager();

            return false;
        }

        $connection->commit();

        return true;
    }

    // In the flush that frees the slot, so a worker killed in between never leaves the task free to be built again without its record.
    public function finish(BuildSlot $slot, SlotTask $task, TaskBuildEnd $end): void
    {
        $record = null === $end->unpushedBecause ? new PushedTask($task->lane->project, $task->number) : new PassedOverTask($task->lane->project, $task->number, $end->unpushedBecause);

        if (null === $this->manager()->find($record::class, ['project' => $record->project, 'task' => $record->task])) {
            $this->manager()->persist($record);
        }

        $this->move($slot, SlotTransition::Finish);
    }

    // One list for the fill's pass-over and the claim's check, because both must agree on the tasks no slot may take: those whose build ended without a push, until the lane is filled anew, and those a slot pushed.
    /**
     * @return list<int>
     */
    public function settledIn(string $project): array
    {
        return [...$this->passedOverIn($project), ...$this->pushedIn($project)];
    }

    /**
     * @return list<int>
     */
    public function passedOverIn(string $project): array
    {
        return array_map(static fn (PassedOverTask $passed): int => $passed->task, $this->manager()->getRepository(PassedOverTask::class)->findBy(['project' => $project]));
    }

    /**
     * @return list<int>
     */
    public function pushedIn(string $project): array
    {
        return array_map(static fn (PushedTask $pushed): int => $pushed->task, $this->manager()->getRepository(PushedTask::class)->findBy(['project' => $project]));
    }

    public function forgetPassedOverIn(string $project): int
    {
        $forgotten = $this->manager()->createQueryBuilder()
            ->delete(PassedOverTask::class, 'passed')
            ->where('passed.project = :project')
            ->setParameter('project', $project)
            ->getQuery()
            ->execute();

        return is_int($forgotten) ? $forgotten : 0;
    }

    public function move(BuildSlot $slot, SlotTransition $transition): void
    {
        $this->machine->apply($slot, $transition->value);

        if (SlotPlace::Free === $slot->place) {
            $slot->empty();
        }

        $this->manager()->flush();
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->doctrine->getManagerForClass(BuildSlot::class);

        return $manager instanceof EntityManagerInterface ? $manager : throw new LogicException('Build slots are kept by the Doctrine ORM.');
    }
}
