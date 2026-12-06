<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\Common\Collections\Criteria;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

final readonly class LaneTasks
{
    public function __construct(
        private EntityManagerInterface $manager,
    ) {
    }

    /**
     * @return list<int>
     */
    public function notWaiting(string $project): array
    {
        $notWaiting = Criteria::create()
            ->where(Criteria::expr()->eq('project', $project))
            ->andWhere(Criteria::expr()->neq('state', LaneTaskState::Waiting));

        return array_values(array_map(
            static fn (LaneTask $task): int => $task->task(),
            $this->manager->getRepository(LaneTask::class)->matching($notWaiting)->toArray(),
        ));
    }

    // Inserted first and a duplicate caught, because two slots may add the same unseen task at once and only the unique index on project and task decides between them on every engine; a task the lane has not seen yet starts waiting.
    public function record(string $project, int $number): void
    {
        try {
            $this->manager->getConnection()->insert(
                'lane_task',
                ['id' => Uuid::v7(), 'project' => $project, 'task' => $number, 'state' => LaneTaskState::Waiting->value],
                ['id' => UuidType::NAME, 'project' => Types::STRING, 'task' => Types::INTEGER, 'state' => Types::STRING],
            );
        } catch (UniqueConstraintViolationException) {
            // Nothing to do, because the row the duplicate met is the one this insert was for.
        }
    }

    // Read again under a row lock inside the caller's transaction, because another worker may have moved the task since it was loaded; a loaded copy is detached first, because Doctrine cannot refresh the readonly id.
    public function locked(string $project, int $number): ?LaneTask
    {
        $loaded = $this->manager->getRepository(LaneTask::class)->findOneBy(['project' => $project, 'task' => $number]);
        if ($loaded instanceof LaneTask) {
            $this->manager->detach($loaded);
        }

        $locked = $this->manager->createQuery('SELECT t FROM '.LaneTask::class.' t WHERE t.project = :project AND t.task = :task')
            ->setParameter('project', $project)
            ->setParameter('task', $number)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $locked instanceof LaneTask ? $locked : null;
    }

    // Read from the rows, because the review lane writes the wait on its own connection; a value outside HeadWait fails loudly instead of counting as no head.
    /**
     * @return list<HeadWait>
     */
    public function headsInFlight(): array
    {
        return array_map(
            static fn (mixed $wait): HeadWait => HeadWait::from((string) $wait),
            $this->manager->getConnection()->fetchFirstColumn('SELECT head_wait FROM lane_task WHERE head_wait IS NOT NULL'),
        );
    }

    // Read from the row, never from the entity manager's copy, because the caller checks what a flush stored.
    public function storedPlaceOf(string $project, int $number): ?string
    {
        $place = $this->manager->getConnection()->fetchOne(
            'SELECT state FROM lane_task WHERE project = ? AND task = ?',
            [$project, $number],
            [Types::STRING, Types::INTEGER],
        );

        return is_string($place) ? $place : null;
    }
}
