<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use Doctrine\ORM\Mapping as ORM;

// One row per task the build has recorded a step for, kept from the ledger (on SQLite as each step is stored, on another engine by the next catch-up), so the board reads the current build state without reading the build's history. Written with statements on the connection, because on SQLite the ledger applies it inside the flush that stores the step.
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
// The shown fields and the key in an index of their own, so the board finds the shown tasks without reading past each row's runs, which grow with the task's history (#5085).
#[ORM\Index(name: self::SHOWN_INDEX, columns: ['in_flight', 'shown_first', 'shown_last', 'task_key'])]
final readonly class CurrentBuildTask
{
    public const string TABLE = 'dashboard_build_task';

    public const string SHOWN_INDEX = 'dashboard_build_task_shown';

    public function __construct(
        // A digest of the length-prefixed project and task, because both are free text a forge sends, too long for a key and able to meet in a joined one.
        #[ORM\Id]
        #[ORM\Column(name: 'task_key', length: 64)]
        private string $key,
        #[ORM\Column(type: 'text')]
        private string $project,
        #[ORM\Column(type: 'text')]
        private string $task,
        // The runs read so far and the step shown, as JSON, because only the next step of the same task reads them.
        #[ORM\Column(type: 'text')]
        private string $runs,
        // Null with the positions while the task's latest run shows no step, so the board leaves the task out.
        #[ORM\Column(name: 'in_flight', nullable: true)]
        private ?bool $inFlight,
        #[ORM\Column(name: 'shown_first', type: 'bigint', nullable: true)]
        private ?int $shownFirst,
        #[ORM\Column(name: 'shown_last', type: 'bigint', nullable: true)]
        private ?int $shownLast,
    ) {
    }

    public static function keyOf(string $project, string $task): string
    {
        return hash('sha256', strlen($project).':'.$project.strlen($task).':'.$task);
    }

    /**
     * @return array{task_key: string, project: string, task: string, runs: string, in_flight: ?bool, shown_first: ?int, shown_last: ?int}
     */
    public function row(): array
    {
        return ['task_key' => $this->key, 'project' => $this->project, 'task' => $this->task, 'runs' => $this->runs, 'in_flight' => $this->inFlight, 'shown_first' => $this->shownFirst, 'shown_last' => $this->shownLast];
    }

    /**
     * @return array{in_flight: string}
     */
    public static function rowTypes(): array
    {
        return ['in_flight' => 'boolean'];
    }
}
