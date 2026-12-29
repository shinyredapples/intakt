<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Apart from OpenChanges, because a caller that can wait must not take the one listing a tick has for its heads while the forge's budget is below its reserve.
interface OpenChangesAboveReserve
{
    /**
     * @return list<OpenChange>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function listOpenAboveReserve(string $project): array;
}
