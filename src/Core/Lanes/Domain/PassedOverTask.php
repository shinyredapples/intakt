<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// A task whose build started and ended without a push, kept so that no slot builds it again until an operator fills the lane anew; the work source cannot tell it apart from a task never built, because nothing on the forge changed.
#[ORM\Entity]
#[ORM\Table(name: 'lanes_passed_over_task')]
final class PassedOverTask
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public readonly string $project,
        #[ORM\Id]
        #[ORM\Column]
        public readonly int $task,
        #[ORM\Column(type: Types::TEXT)]
        public readonly string $reason,
    ) {
    }
}
