<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Domain;

use Doctrine\ORM\Mapping as ORM;

// Derived from the ledger and kept in the transaction that stores a build step, so a row of the ledger is never rewritten; position names the step that shows the task, and seen the newest row of the task that was taken into account.
#[ORM\Entity]
#[ORM\Table(name: 'ledger_current_build_step')]
final class CurrentBuildStep
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 64)]
        public readonly string $taskKey,
        #[ORM\Column(nullable: true)]
        public private(set) ?int $position,
        #[ORM\Column]
        public private(set) int $seen,
    ) {
    }

    // Length-prefixed, so no project or task name can make two keys meet.
    public static function keyOf(string $project, string $task): string
    {
        return hash('sha256', strlen($project).':'.$project.strlen($task).':'.$task);
    }

    public function moveTo(?int $position, int $seen): void
    {
        $this->position = $position;
        $this->seen = $seen;
    }
}
