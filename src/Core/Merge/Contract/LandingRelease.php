<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

// Shared reasons keep the board and ledger consistent with #344 decision 4.
enum LandingRelease: string
{
    case Merged = 'merged';
    case MergedHeadCiFailed = 'merged_head_ci_failed';
    case NoLongerReady = 'no_longer_ready';
    case WaitCeiling = 'wait_ceiling';
    case JobDied = 'job_died';
}
