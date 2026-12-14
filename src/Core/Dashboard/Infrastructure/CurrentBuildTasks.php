<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Doctrine\DBAL\Connection;
use Intakt\Core\Dashboard\Domain\BuildTask;
use Intakt\Core\Dashboard\Domain\CurrentBuildTask;
use Intakt\Core\Ledger\Contract\LedgerProjections;

// The board's build input read from the state kept beside the ledger, one row per task, so a request does not read every build step the ledger holds.
final readonly class CurrentBuildTasks
{
    public function __construct(
        private Connection $connection,
        private LedgerProjections $projections,
        private CurrentBuildState $state,
    ) {
    }

    // Caught up first, because rows stored before the state existed, or by a release that did not keep it, are applied by the first read that finds them.
    /**
     * @return list<BuildTask>
     */
    public function all(): array
    {
        $this->projections->catchUp($this->state);
        $rows = $this->connection->fetchAllAssociative('SELECT project, task, in_flight, shown_first, shown_last FROM '.CurrentBuildTask::TABLE.' WHERE shown_last IS NOT NULL');

        return array_map(
            static fn (array $row): BuildTask => new BuildTask((string) $row['project'], (string) $row['task'], (bool) $row['in_flight']),
            $this->inBoardOrder($rows),
        );
    }

    // Each project where its first shown step stands in the ledger, its tasks newest first, as LedgerBuildSteps::in() orders them, because Working now lists the tasks in this order.
    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function inBoardOrder(array $rows): array
    {
        $projectFirst = [];

        foreach ($rows as $row) {
            $project = (string) $row['project'];
            $projectFirst[$project] = min($projectFirst[$project] ?? PHP_INT_MAX, (int) $row['shown_first']);
        }

        usort($rows, static fn (array $one, array $other): int => [$projectFirst[(string) $one['project']], (int) $other['shown_last']] <=> [$projectFirst[(string) $other['project']], (int) $one['shown_last']]);

        return $rows;
    }
}
