<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

interface PushedHeadSizing
{
    // Once per commit, because the recorded answer spares another forge read of the whole change; an oversize head is recorded as a split request to the Maintainer.
    public function screen(string $project, ChangeId $change, CommitId $head): PushedHeadScreening;
}
