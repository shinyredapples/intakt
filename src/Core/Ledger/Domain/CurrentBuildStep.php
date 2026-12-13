<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Domain;

use Doctrine\ORM\Mapping as ORM;

// Derived from the ledger and kept in the transaction that stores a build step, so a row of the ledger is never rewritten; position names the step that shows the task. Mapped for the schema only: Infrastructure/CurrentBuildSteps writes it through DBAL.
#[ORM\Entity]
#[ORM\Table(name: 'ledger_current_build_step')]
final readonly class CurrentBuildStep
{
    // No task's key is empty, so this row can hold the newest step taken into account and be the row every append of a step locks.
    public const string MARK = '';

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 64)]
        public string $taskKey,
        #[ORM\Column(nullable: true)]
        public ?int $position,
    ) {
    }

    // Length-prefixed, so no project or task name can make two keys meet.
    public static function keyOf(string $project, string $task): string
    {
        return hash('sha256', strlen($project).':'.$project.strlen($task).':'.$task);
    }
}
