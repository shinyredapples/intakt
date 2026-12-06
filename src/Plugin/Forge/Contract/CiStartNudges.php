<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

interface CiStartNudges
{
    // For a head whose push started no run, because a forge can miss a push; the forge's own way of starting a run again, such as closing and reopening the pull request.
    /**
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function nudge(ChangeId $change): void;
}
