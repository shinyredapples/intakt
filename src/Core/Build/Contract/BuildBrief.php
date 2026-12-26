<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

final readonly class BuildBrief
{
    public function __construct(
        public string $task,
        public Decisions $decisions,
        public ?Rework $rework,
        public TaskKind $kind = TaskKind::Task,
        // Only for a build that goes on where a vendor limit stopped an earlier session, because no other one has work to continue.
        public ?HandOff $handOff = null,
    ) {
    }

    public function continuing(?HandOff $handOff): self
    {
        return clone($this, ['handOff' => $handOff]);
    }
}
