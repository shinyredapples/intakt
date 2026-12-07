<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Contract\ExpiringRoom;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

// The pool's expiring room is not measured yet (issue #4539), and an unknown room keeps the in-flight limit, so this answers that it cannot tell.
#[AsAlias(ExpiringRoom::class)]
final readonly class UnmeasuredExpiringRoom implements ExpiringRoom
{
    public function typicalBuilds(): ?float
    {
        return null;
    }
}
