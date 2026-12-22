<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

enum PushedHeadScreening
{
    // Named apart from Unread, because only a measured head may start a build or a review.
    case Within;
    // Handed over to the Maintainer for a split, because a review of it would cost more than its size contract allows.
    case PastSplitTier;
    // A push or another turn replaced what was screened, so the next tick decides; never treated as within, because only a measured head may start.
    case Unread;

    public function mayProceed(): bool
    {
        return self::Within === $this;
    }
}
