<?php

declare(strict_types=1);

namespace Intakt\Core\Memory\Contract;

// Apart from MemoryIndex, because a note needs no embedding model and only its own task may read it.
interface HandOffNotes
{
    // In place of the task's earlier note, because only the newest one says where the task stands; the note of a run that started later stays, because two runs of a task can overlap.
    public function keep(HandOffNote $note): void;

    public function of(string $project, int $task): ?HandOffNote;

    // Nor the note of a run that started later, because the older run's build does not finish that work.
    public function drop(string $project, int $task, int $runNumber): void;
}
