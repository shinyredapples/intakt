<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;

// For a caller about to act on an answer the watcher recorded, because the owner can take it back or replace it between two passes.
interface OwnerAnswers
{
    // Asks the forge at once, on the head and on every other head that shares a decision with it, records what is new and decides from exactly those heads. Null while a publication or a watcher pass holds the change's lock, because what it is about to record could change the answer.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function isDependencyChangeApprovedNow(string $project, OpenChange $change): ?bool;
}
