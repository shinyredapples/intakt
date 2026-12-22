<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

// A contract, because the watcher's tick is the one caller that also runs in an install that only reviews.
interface MainAudits
{
    // Never throws, because an audit that could not run is recorded or tried again later, and the tick's heads must not wait for it.
    public function auditWhereItsCiFails(string $project): void;
}
