<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Infrastructure;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final readonly class QueuedReviewWeeks
{
    private const string TABLE = 'maintainer_review_week';

    public function __construct(private Connection $connection)
    {
    }

    // The mark and the queue write commit together on the shared connection, so a queue write that fails leaves the week unmarked and the next check queues it again; the primary key decides a race between two checks that both read no mark.
    /**
     * @param Closure(): mixed $queue
     */
    public function queueOnce(string $project, string $week, Closure $queue): bool
    {
        try {
            return $this->connection->transactional(function () use ($project, $week, $queue): bool {
                if (false !== $this->connection->fetchOne('SELECT 1 FROM '.self::TABLE.' WHERE project = ? AND week = ?', [$project, $week])) {
                    return false;
                }

                $this->connection->insert(self::TABLE, ['project' => $project, 'week' => $week]);
                $queue();

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }
}
