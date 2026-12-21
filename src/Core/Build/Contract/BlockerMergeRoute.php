<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Where a held head goes once its blocker merged, because only a head this install pushed may take a merge of main (docs/design/05-architecture/08-merge.md#blockers).
enum BlockerMergeRoute: string
{
    // A head a build of this install pushed, because only Intakt's own builder may merge main into it.
    case MergeMain = 'merge_main';
    // A head no build of this install pushed, because Intakt never reworks it and only its author can merge main.
    case Notice = 'notice';
}
