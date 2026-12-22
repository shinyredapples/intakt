<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Where a held head goes once its blocker merged, because only a head this install pushed may take a merge of main (docs/design/05-architecture/08-merge.md#blockers).
enum BlockerMergeRoute: string
{
    case MergeMain = 'merge_main';
    // For any other head, because Intakt never reworks it and only its author can merge main.
    case Notice = 'notice';
}
