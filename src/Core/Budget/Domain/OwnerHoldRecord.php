<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Budget\Contract\SharedHold;

// Kept after it ends, so the history of the owner's controls stays readable.
#[ORM\Entity]
#[ORM\Table(name: 'budget_owner_hold')]
final class OwnerHoldRecord
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public private(set) int $position;

    #[ORM\Column(type: 'utc_datetime_immutable', nullable: true)]
    public private(set) ?DateTimeImmutable $endedAt = null;

    public function __construct(
        #[ORM\Column(length: 16, enumType: SharedHold::class)]
        public readonly SharedHold $hold,
        #[ORM\Column(type: 'utc_datetime_immutable')]
        public readonly DateTimeImmutable $placedAt,
        #[ORM\Column(type: 'utc_datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $until = null,
        #[ORM\Column(name: 'placed_by', length: 16, enumType: PlacedBy::class)]
        public readonly PlacedBy $placedBy = PlacedBy::Owner,
    ) {
    }

    public function end(DateTimeImmutable $at): void
    {
        $this->endedAt = $at;
    }

    public function standsAt(DateTimeImmutable $moment): bool
    {
        return !$this->endedAt instanceof DateTimeImmutable && (!$this->until instanceof DateTimeImmutable || $this->until > $moment);
    }
}
