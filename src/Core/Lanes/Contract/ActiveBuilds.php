<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

interface ActiveBuilds
{
    // Counted over every project, because a deploy waits for the whole install to be idle.
    public function count(): int;
}
