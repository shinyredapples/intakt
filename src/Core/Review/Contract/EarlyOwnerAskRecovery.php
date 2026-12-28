<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\OpenChange;

interface EarlyOwnerAskRecovery
{
    // Asks about the decisions the open head shows that no question covers yet, whatever its CI, its reviews and main say: docs/design/05-architecture/08-merge.md
    public function recoverFor(string $project, OpenChange $change): void;
}
