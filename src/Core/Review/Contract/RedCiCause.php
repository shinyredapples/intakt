<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Kept with the send-back, because an unreplaced cancelled run is not a failed test: the builder looks for a timeout or a stopped run.
enum RedCiCause: string
{
    case CiFailed = 'ci_failed';
    case CiCancelled = 'ci_cancelled';
}
