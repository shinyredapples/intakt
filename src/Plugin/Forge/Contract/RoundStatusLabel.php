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

    // A pull request waiting on its builder, CI or the merge keeps in review, because only a decision the owner has to make now may say waiting on you.
    public static function of(ReviewStatus $status): self
    {
        return match ($status) {
            ReviewStatus::InReview, ReviewStatus::WithBuilder, ReviewStatus::Approved => self::InReview,
            ReviewStatus::WaitingOnYou => self::WaitingOnYou,
        };
    }
}
