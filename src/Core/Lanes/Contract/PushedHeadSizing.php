<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Throwable;

interface PushedHeadSizing
{
    // The whole change is read once per commit and merge base, because the measurement is recorded with both; the answer is decided on every call from today's merge base, today's limit and the lane's entry. An oversize head is handed over to the Maintainer with a split request. A head that cannot be measured throws the read's own failure and not the bus's wrapper, so the caller can tell a wait from a failure.
    /**
     * @throws Throwable
     */
    public function screen(string $project, ChangeId $change, CommitId $head): PushedHeadScreening;
}
