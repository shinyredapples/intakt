<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// The cause a head_pending line carries when the head waits for something other than CI, so the views name the wait the watcher recorded.
enum HeadPendingCause: string
{
    // The clone could not fetch the head yet (#4724).
    case HeadNotFetched = 'head_not_fetched';
}
