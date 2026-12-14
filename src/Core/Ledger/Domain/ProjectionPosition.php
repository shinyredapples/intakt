<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Domain;

use Doctrine\ORM\Mapping as ORM;

// The ledger position a projection has applied up to. Written with statements on the connection, because it moves inside the flush that stores a ledger row, where the entity manager takes no new work.
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
final readonly class ProjectionPosition
{
    public const string TABLE = 'ledger_projection';

    public function __construct(
        // The projection's class, because a renamed class starts from position 0, which forgets its state and applies every row again.
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        private string $name,
        #[ORM\Column(type: 'bigint')]
        private int $position,
    ) {
    }

    /**
     * @return array{name: string, position: int}
     */
    public function row(): array
    {
        return ['name' => $this->name, 'position' => $this->position];
    }
}
