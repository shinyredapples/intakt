<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// The exact commit that boots, because a caller that checked a head must get the boot result of that commit, not of wherever the branch points by then; the image by its id, so the commit boots in the image its caller keyed main's result by, even when its tag was rebuilt meanwhile.
final readonly class BootAt
{
    public function __construct(
        public string $project,
        public ChangeSource $source,
        public CommitId $commit,
        public string $image,
        // The pull request the head belongs to, so the boot can fetch a head the clone does not hold yet; none for main.
        public ?ChangeId $change = null,
    ) {
    }
}
