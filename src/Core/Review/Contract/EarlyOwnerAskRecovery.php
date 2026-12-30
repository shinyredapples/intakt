<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\OpenChange;

interface EarlyOwnerAskRecovery
{
    // Whatever CI, the reviews and main say, because the owner must not be asked only after them: docs/design/05-architecture/08-merge.md
    public function recoverFor(string $project, OpenChange $change): void;
}
