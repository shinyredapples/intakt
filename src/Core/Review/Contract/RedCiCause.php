<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Kept with the send-back, because a cancelled run is not a failed test.
enum RedCiCause: string
{
    case CiFailed = 'ci_failed';
    case CiCancelled = 'ci_cancelled';
}
