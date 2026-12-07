<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

// Counted in typical builds, because a lane admits builds, not percent of a window; null while it cannot be measured, because no reading is not a free pass.
interface ExpiringRoom
{
    public function inTypicalBuilds(): ?float;
}
