<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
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
        return array_map(intval(...), $this->manager->getConnection()->fetchFirstColumn(
            'SELECT task FROM lane_task WHERE project = ? AND state <> ?',
            [$project, LaneTaskState::Waiting->value],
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
            // Already recorded, by an earlier fill or by another slot just now.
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
}
