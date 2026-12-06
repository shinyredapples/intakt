<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\CommitId;

interface HeadActList
{
    // From the latest judged round of this exact head, and none when Intakt never reviewed it, because the act list of an older head names work that is no longer there.
    /**
     * @return list<Finding>
     */
    public function of(string $project, string $change, CommitId $head): array;
}
