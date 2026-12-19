<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

// Every way a head gives the landing slot back (maintainer decision 4 of #344), so the ledger and the board name why the next head took it.
enum LandingRelease: string
{
    case Merged = 'merged';
    case MergedHeadCiFailed = 'merged_head_ci_failed';
    case NoLongerReady = 'no_longer_ready';
    case WaitCeiling = 'wait_ceiling';
    case JobDied = 'job_died';
}
