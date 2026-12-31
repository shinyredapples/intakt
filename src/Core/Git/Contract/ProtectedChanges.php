<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

final readonly class ProtectedChanges
{
    /**
     * @param list<FloorHit> $floors
     */
    private function __construct(
        public Paths $paths,
        public ?string $unreadable,
        public array $floors = [],
    ) {
    }

    public static function touching(Paths $paths): self
    {
        return new self($paths, null);
    }

    public static function unreadable(string $reason): self
    {
        return new self(new Paths(), $reason);
    }

    public function onFloors(FloorHit ...$hits): self
    {
        return clone($this, ['floors' => array_values($hits)]);
    }

    // A change the check could not read counts as protected, because what it could not see may be exactly the protected part.
    public function touchesProtectedPaths(): bool
    {
        return null !== $this->unreadable || !$this->paths->isEmpty();
    }
}
