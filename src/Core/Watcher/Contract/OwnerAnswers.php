<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use NoDiscard;

// For a caller about to act on an answer the watcher recorded, because the owner can take it back or replace it between two passes.
interface OwnerAnswers
{
    // Asks the forge at once, on the head and on every other head that shares a decision with it, and records what is new. False while a publication of the change holds its lock, because an answer read but not recorded must not pass for none.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    #[NoDiscard]
    public function recordNewestFor(string $project, OpenChange $change): bool;
}
