<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use Intakt\Core\Review\Contract\ReviewStatus;

// Only these two, because the other status values describe a task and a change under review is never one of them.
enum RoundStatusLabel: string
{
    case InReview = 'status:in-review';
    case WaitingOnYou = 'status:waiting-on-you';

    public const string FAMILY_PREFIX = 'status:';

    // Every status but Waiting on you stays in review, because the builder's turn and an approved head waiting for CI or the merge ask the owner nothing (issue #4919, decisions 2 and 3).
    public static function of(ReviewStatus $status): self
    {
        return ReviewStatus::WaitingOnYou === $status ? self::WaitingOnYou : self::InReview;
    }
}
