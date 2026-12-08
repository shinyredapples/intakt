<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Budget\Contract\SharedHold;

// One row per kind, because the owner moves or lifts a hold of their own instead of appending a new one; `OwnerHolds` writes it with plain statements.
#[ORM\Entity]
#[ORM\Table(name: 'budget_owner_hold')]
final class OwnerHoldRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 16, enumType: SharedHold::class)]
        public readonly SharedHold $hold,
        #[ORM\Column(type: 'utc_datetime_immutable')]
        public readonly DateTimeImmutable $until,
        #[ORM\Column(type: 'utc_datetime_immutable')]
        public readonly DateTimeImmutable $placedAt,
    ) {
    }
}
