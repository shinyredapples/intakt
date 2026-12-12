<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// One status for the label and the board column, so the two cannot disagree: Waiting on you only when the owner has to decide something now (issue #4919).
enum ReviewStatus: string
{
    case InReview = 'in-review';
    // The published verdict asks for changes, or CI went red after it, so the builder acts next.
    case WithBuilder = 'with-builder';
    // The published verdict approves the head, so only CI and the merge are left.
    case Approved = 'approved';
    case WaitingOnYou = 'waiting-on-you';
}
