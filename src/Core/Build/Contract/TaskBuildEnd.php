<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Whether a build got past its own start; how a started build ended is in the ledger, because the build lane only needs to know whether its slot was used.
final readonly class TaskBuildEnd
{
    private function __construct(public ?string $notStartedBecause)
    {
    }

    public static function started(): self
    {
        return new self(null);
    }

    public static function notStarted(string $because): self
    {
        return new self($because);
    }

    public function hasStarted(): bool
    {
        return null === $this->notStartedBecause;
    }
}
