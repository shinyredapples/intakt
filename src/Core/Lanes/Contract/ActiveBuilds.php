<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

interface ActiveBuilds
{
    // The build slots that hold a task now, whichever project it belongs to.
    public function count(): int;
}
