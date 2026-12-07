<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

interface ExpiringRoom
{
    // In typical builds, summed over the pool's accounts the build role may use; null when it cannot be told, because a room taken as zero or as plenty would decide the in-flight limit on a guess.
    public function typicalBuilds(): ?float;
}
