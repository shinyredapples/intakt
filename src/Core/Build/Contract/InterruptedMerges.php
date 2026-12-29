<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// Asked at each look of the lane, because a killed merge of main after a blocker can hand nothing over itself.
interface InterruptedMerges
{
    // Only once no run is left and no head was pushed; a failure is logged, because the next look tries again.
    public function handOver(string $project, ChangeId $change, CommitId $head): void;
}
