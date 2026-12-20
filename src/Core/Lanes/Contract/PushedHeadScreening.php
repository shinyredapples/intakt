<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

enum PushedHeadScreening
{
    // Named apart from Unread, because only a measured head may start a build or a review.
    case Within;
    // Handed over to the Maintainer for a split, because a review of it would cost more than its size contract allows.
    case PastSplitTier;
    // Never treated as within, because a failed read must not authorize a review or a rework.
    case Unread;

    public function mayProceed(): bool
    {
        return self::Within === $this;
    }
}
