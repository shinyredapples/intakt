<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

interface PushedHeadSizing
{
    // Measures the whole change of this exact commit against the project's size contract once, and records an oversize head as a split request to the Maintainer; the same commit asked again gets the recorded answer without another forge read.
    public function screen(string $project, ChangeId $change, CommitId $head): PushedHeadScreening;
}
