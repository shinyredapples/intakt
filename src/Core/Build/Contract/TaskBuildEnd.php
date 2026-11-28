<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Whether a build got past its own start and whether it ended pushed; the details are in the ledger, because the build lane only needs to know whether its slot was used and whether the task may be built again.
final readonly class TaskBuildEnd
{
    private function __construct(
        public ?string $notStartedBecause,
        public ?string $unpushedBecause,
    ) {
    }

    public static function pushed(): self
    {
        return new self(null, null);
    }

    public static function unpushed(string $because): self
    {
        return new self(null, $because);
    }

    public static function notStarted(string $because): self
    {
        return new self($because, null);
    }

    public function hasStarted(): bool
    {
        return null === $this->notStartedBecause;
    }

    public function wasPushed(): bool
    {
        return $this->hasStarted() && null === $this->unpushedBecause;
    }
}
