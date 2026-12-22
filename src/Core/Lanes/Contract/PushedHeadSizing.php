<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

interface PushedHeadSizing
{
    // The whole change is read once per commit and merge base, because the measurement is recorded with both; the answer is decided on every call from today's merge base, today's limit and the lane's entry. An oversize head is handed over to the Maintainer with a split request.
    public function screen(string $project, ChangeId $change, CommitId $head): PushedHeadScreening;
}
