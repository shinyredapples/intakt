<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Asked of the forge, because a local copy of main can be older than the main a head already holds, and main's own changes would then pass for the head's.
interface HeadBases
{
    // The newest commit of main the head holds. Only for the exact head of an open pull request, because a comparison with another head would vouch for a main this one lacks.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     */
    public function newestMainIn(string $project, ChangeId $change, CommitId $head): CommitId;
}
