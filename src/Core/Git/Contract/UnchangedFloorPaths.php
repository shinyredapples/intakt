<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use NoDiscard;

interface UnchangedFloorPaths
{
    // The floor paths of the revised change whose file entry is the one of the answered commit. It only informs, so a path in doubt is left out, and all of them when either commit cannot be read.
    #[NoDiscard]
    public function of(RevisedCommit $revised, string $answered): Paths;
}
