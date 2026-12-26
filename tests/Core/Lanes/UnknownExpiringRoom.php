<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes;

use Intakt\Core\Lanes\Contract\ExpiringRoom;
use Override;

// For fills that must not depend on readings: an unknown room never lifts the in-flight limit.
final readonly class UnknownExpiringRoom implements ExpiringRoom
{
    #[Override]
    public function typicalBuilds(): ?float
    {
        return null;
    }
}
