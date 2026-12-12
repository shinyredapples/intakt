<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Doctrine\DBAL\Exception;
use Intakt\Plugin\Forge\Contract\ChangeId;

interface ClosedChangeCleanup
{
    // Every open pull request of the project, not only the changed ones, and the changes the caller knows closed (the pending heads it forgot in the same transaction), whose entries go even when they were committed after the transaction's snapshot. Called inside the transaction that records the listing, so a failed removal brings the listing's record back and the next tick removes the entries again.
    /**
     * @param list<ChangeId> $open
     * @param list<ChangeId> $knownClosed
     *
     * @throws Exception
     */
    public function forgetClosed(string $project, array $open, array $knownClosed): void;
}
