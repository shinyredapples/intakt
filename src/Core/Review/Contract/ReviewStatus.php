<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Read by the forge label and the board column alike, so the two cannot disagree on what a pull request waits for.
enum ReviewStatus: string
{
    case InReview = 'in-review';
    case WithBuilder = 'with-builder';
    case Approved = 'approved';
    case WaitingOnYou = 'waiting-on-you';
}
