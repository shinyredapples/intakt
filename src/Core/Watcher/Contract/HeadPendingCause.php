<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// The cause a head_pending line carries when the head waits for something other than CI, so the views name the wait the watcher recorded.
enum HeadPendingCause: string
{
    case HeadNotFetched = 'head_not_fetched';
}
