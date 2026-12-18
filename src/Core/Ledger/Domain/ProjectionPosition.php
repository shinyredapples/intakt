<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Domain;

use Doctrine\ORM\Mapping as ORM;

// The ledger position a projection has applied up to, and how many rows of its kind it applied. Written with statements on the connection, because it moves inside the flush that stores a ledger row, where the entity manager takes no new work.
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
final readonly class ProjectionPosition
{
    public const string TABLE = 'ledger_projection';

    // The applied rows of a state an append found a late row below, or whose rows a removal deleted, a count no ledger holds, so the next catch-up builds the state again and no reader trusts it until then.
    public const int BEHIND = -1;

    public function __construct(
        // The projection's class, because a renamed class starts from position 0, which forgets its state and applies every row again.
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        private string $name,
        #[ORM\Column(type: 'bigint')]
        private int $position,
        // Beside the position, because a row numbered below it that commits after it was applied leaves the position as it was and only changes the count.
        #[ORM\Column(name: 'applied_rows', type: 'bigint')]
        private int $appliedRows,
    ) {
    }

    /**
     * @return array{name: string, position: int, applied_rows: int}
     */
    public function row(): array
    {
        return ['name' => $this->name, 'position' => $this->position, 'applied_rows' => $this->appliedRows];
    }
}
