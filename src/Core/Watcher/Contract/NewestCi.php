<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// One answer for both states, because a caller that asked for each on its own could read a red head as neither once a rerun's line was written between the two reads.
enum NewestCi
{
    case Pending;
    case Red;
}
