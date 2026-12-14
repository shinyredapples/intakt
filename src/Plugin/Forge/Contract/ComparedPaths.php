<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use Intakt\Core\Git\Contract\Paths;
use NoDiscard;

// Apart from the pull request reads, because blocker detection asks what a head changes against main's failing head, which need not be the pull request's base (docs/design/05-architecture/08-merge.md#blockers).
interface ComparedPaths
{
    // Since the merge base of the two, so what main added after the head branched off does not count as the head's change.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('a comparison nobody reads decides nothing')]
    public function changedSince(string $project, CommitId $base, CommitId $head): Paths;

    // Those of the paths whose content differs on the two commits themselves, because a change since the merge base that the base also made leaves the two alike; a path one commit lacks differs from one the other holds.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('a comparison nobody reads decides nothing')]
    public function differingBetween(string $project, CommitId $base, CommitId $head, Paths $paths): Paths;
}
