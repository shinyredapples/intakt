<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Kept with the send-back, because a run that was cancelled and never replaced is not a failed test: the builder looks for a timeout or a stopped run instead.
enum RedCiCause: string
{
    case CiFailed = 'ci_failed';
    case CiCancelled = 'ci_cancelled';
}
