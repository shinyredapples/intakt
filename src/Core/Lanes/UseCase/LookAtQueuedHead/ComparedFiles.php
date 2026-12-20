<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use Intakt\Plugin\Forge\Contract\CommitId;

// The files both sides changed together with the main they were compared against, because main can move during the comparison and a notice must not name the files of a main that is gone.
final readonly class ComparedFiles
{
    /**
     * @param list<string> $paths
     */
    public function __construct(
        public CommitId $main,
        public array $paths,
    ) {
    }
}
