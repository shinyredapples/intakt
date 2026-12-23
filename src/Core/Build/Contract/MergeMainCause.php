<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Why a rework merges main first, because the builder is told another reason for each and only red CI may come from the merge itself.
enum MergeMainCause: string
{
    // Main moved, or a blocker merged, while the head waited for it.
    case HeadHeld = 'head_held';
    case RedCiBehindMain = 'red_ci_behind_main';
}
