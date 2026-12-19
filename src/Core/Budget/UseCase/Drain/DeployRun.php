<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

// The group's id and the marker are kept with the end, so what the deploy started can still be found after its leader has exited; the group is null only when the launcher ended before it was told to start the command.
final readonly class DeployRun
{
    public function __construct(
        public DeployEnd $end,
        public ?int $group,
        public string $marker,
    ) {
    }
}
