<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

interface PushedHeadSizing
{
    // The forge is read once per commit, because the measurement is recorded; the answer is decided on every call from today's limit and the lane's entry. An oversize head is handed over to the Maintainer with a split request.
    public function screen(string $project, ChangeId $change, CommitId $head): PushedHeadScreening;
}
