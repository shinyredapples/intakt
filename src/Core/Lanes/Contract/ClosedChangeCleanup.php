<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Doctrine\DBAL\Exception;
use Intakt\Plugin\Forge\Contract\ChangeId;

interface ClosedChangeCleanup
{
    // Called inside the transaction that records the listing, so a failed removal brings the listing's record back and the next tick removes the entries again.
    /**
     * @param list<ChangeId> $open every open pull request of the project, not only the changed ones
     *
     * @throws Exception
     */
    public function forgetClosed(string $project, array $open): void;
}
